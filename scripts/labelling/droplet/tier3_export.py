"""Tier-3 clips: current supervisor verdict with signal and ASR features (read-only).

Runs in the api container on the server, from data/tmp-qc/ (mounted as /app/data/tmp-qc/), next to
features.py, vad.py and checks.py (src/audio/features.py, src/audio/vad.py, src/qc/checks.py).
See README.md in this folder for the commands.

One CSV row per recording with a tier-3 verdict (recordings.qc_tier3 and qc_tier3_reason, which
the database keeps at the latest supervisor decision, so reversals are resolved): recording ID,
task type, source, verdict, reason, number of reviews and whether the decision was reversed,
whether a whisper_b transcript exists, signal features and ASR features. No audio, transcript
text, prompt text, notes or participant IDs are written.

vad_speech_ratio needs Silero VAD (silero-vad and torch). If the container lacks it the column is
left out and a line on stderr says so; nothing is installed.
"""

import csv
import importlib.util
import math
import sys
from pathlib import Path

sys.path.insert(0, "/app")

from sqlalchemy import text

from src.config import get_settings
from src.storage.db import get_sync_engine

HERE = Path(__file__).resolve().parent


def load(name: str, file: str):
    spec = importlib.util.spec_from_file_location(name, HERE / file)
    module = importlib.util.module_from_spec(spec)
    sys.modules[name] = module
    spec.loader.exec_module(module)
    return module


# The VAD module may not be deployed: register the copy where features.py imports it from.
load("src.audio.vad", "vad.py")
F = load("qc_features", "features.py")
C = load("qc_checks", "checks.py")
HAS_SILERO = importlib.util.find_spec("silero_vad") is not None

# =====
# QUERY
# =====
TIER3 = text("""
SELECT r.id AS recording_id, s.task_type, e.study, e.round, r.qc_tier3 AS verdict,
       r.qc_tier3_reason AS reason, r.qc_status, r.active_seconds, r.wav_path,
       a.prompt_text_snapshot AS prompt_text,
       t.text AS transcript, t.avg_logprob, (t.recording_id IS NOT NULL) AS has_whisper_b,
       h.n_reviews, h.n_decisions
FROM recordings r
LEFT JOIN enrollments e ON e.id = r.enrollment_id
LEFT JOIN assignments a ON a.id = r.assignment_id
LEFT JOIN sessions s ON s.id = a.session_id
LEFT JOIN LATERAL (
    SELECT recording_id, text, avg_logprob FROM transcripts
    WHERE recording_id = r.id AND source = 'asr' AND model_key = 'whisper_b'
    ORDER BY created_at DESC, id DESC LIMIT 1) t ON true
LEFT JOIN LATERAL (
    SELECT count(*) AS n_reviews, count(DISTINCT decision) AS n_decisions
    FROM qc_human_reviews WHERE recording_id = r.id) h ON true
WHERE r.qc_tier3 IS NOT NULL
ORDER BY r.id
""")
SIGNAL = [*F.DEFAULT_FEATURES, *(["vad_speech_ratio"] if HAS_SILERO else [])]
ASR = ["word_count", "words_per_second", "avg_logprob", "logprob_missing", "compression_ratio",
       "empty_transcript", "cer", "wer", "is_sentence"]


def clean(v):
    if v is None or (isinstance(v, float) and not math.isfinite(v)):
        return ""
    return round(v, 6) if isinstance(v, float) else v


# ===
# RUN
# ===
def main() -> None:
    print(f"silero_vad available: {HAS_SILERO}"
          + ("" if HAS_SILERO else " (vad_speech_ratio skipped)"), file=sys.stderr)
    with get_sync_engine().connect() as conn:
        conn.execute(text("SET TRANSACTION READ ONLY"))
        rows = conn.execute(TIER3).mappings().all()
        conn.rollback()
    root = get_settings().audio_root
    out = csv.writer(sys.stdout)
    out.writerow(["recording_id", "task_type", "source", "verdict", "reason", "qc_status", "n_reviews",
                  "reversed", "has_whisper_b", "wav_found", *SIGNAL, *ASR])
    for r in rows:
        path = root / r["wav_path"] if r["wav_path"] else None
        found = bool(path and path.exists())
        sig = F.compute_file(path, SIGNAL) if found else {}
        asr = C.asr_features(r["transcript"], r["avg_logprob"], r["active_seconds"], r["task_type"],
                             r["prompt_text"]) if r["has_whisper_b"] else {}
        out.writerow([r["recording_id"], r["task_type"] or "", f"{r['study']}/{r['round']}", r["verdict"],
                      r["reason"] or "", r["qc_status"], r["n_reviews"], int((r["n_decisions"] or 0) > 1),
                      int(bool(r["has_whisper_b"])), int(found),
                      *[clean(sig.get(k)) for k in SIGNAL], *[clean(asr.get(k)) for k in ASR]])
    print(f"{len(rows)} tier-3 recordings written", file=sys.stderr)


if __name__ == "__main__":
    main()
