"""Noise-band counts of the clips tier 2 would score (read-only; prints aggregate counts only).

Runs in the api container on the server, from data/tmp-qc/ (mounted as /app/data/tmp-qc/), next to
features.py (src/audio/features.py), noise_band_edges.json and labelled_recording_ids.txt. See
README.md in this folder for the commands. Eligible clips: real participants (not is_test) with a
stored, assigned recording accepted or needing review at arrival, not a duplicate and not among
the labelled clips. Prints counts per source, task type, band (level SNR and noise floor) and
whether a whisper_b transcript exists.
"""

import csv
import importlib.util
import json
import sys
from collections import Counter
from pathlib import Path

sys.path.insert(0, "/app")

from sqlalchemy import bindparam, text

from src.config import get_settings
from src.storage.db import get_sync_engine

HERE = Path(__file__).resolve().parent


def load(name: str, file: str):
    spec = importlib.util.spec_from_file_location(name, HERE / file)
    module = importlib.util.module_from_spec(spec)
    sys.modules[name] = module
    spec.loader.exec_module(module)
    return module


F = load("qc_features", "features.py")
LABELLED = [int(x) for x in (HERE / "labelled_recording_ids.txt").read_text().split()]
EDGES = json.loads((HERE / "noise_band_edges.json").read_text())

# =====
# QUERY
# =====
ELIGIBLE = text("""
SELECT r.id, r.wav_path, e.study, e.round, s.task_type,
       EXISTS (SELECT 1 FROM transcripts t WHERE t.recording_id = r.id
               AND t.source = 'asr' AND t.model_key = 'whisper_b') AS has_whisper_b
FROM recordings r
JOIN participants p ON p.participant_id = r.participant_id
JOIN enrollments e ON e.id = r.enrollment_id
JOIN assignments a ON a.id = r.assignment_id
JOIN sessions s ON s.id = a.session_id
WHERE NOT p.is_test
  AND r.status = 'stored'
  AND r.qc_status IN ('accepted', 'needs_review')
  AND r.duplicate_of_recording_id IS NULL
  AND r.wav_path IS NOT NULL
  AND r.id NOT IN :labelled
""").bindparams(bindparam("labelled", expanding=True))


# =====
# BANDS
# =====
def band(value, e) -> str:
    if value is None:
        return "unmeasured"
    noisiness = value if e["direction"] == "high" else -value

    def to_noisiness(t):
        return t if e["direction"] == "high" else -t

    if noisiness > to_noisiness(e["beyond_at"]):
        return "beyond_validated"
    if e["noticeable_at"] is not None and noisiness >= to_noisiness(e["noticeable_at"]):
        return "noticeable"
    return "clean"


# ===
# RUN
# ===
def main() -> None:
    with get_sync_engine().connect() as conn:
        conn.execute(text("SET TRANSACTION READ ONLY"))
        rows = conn.execute(ELIGIBLE, {"labelled": LABELLED}).mappings().all()
        conn.rollback()
    root = get_settings().audio_root
    counts, missing = Counter(), Counter()
    for r in rows:
        source = f"{r['study']}/{r['round']}"
        path = root / r["wav_path"]
        if not path.exists():
            missing[source] += 1
            continue
        f = F.compute_file(path, ["noise_floor_dbfs", "level_snr_db"])
        snr = band(f["level_snr_db"], EDGES["level_snr_db"])
        floor = band(f["noise_floor_dbfs"], EDGES["noise_floor_dbfs"])
        counts[(source, r["task_type"], snr, floor, bool(r["has_whisper_b"]))] += 1
    out = csv.writer(sys.stdout)
    out.writerow(["source", "task_type", "band_level_snr", "band_noise_floor", "has_whisper_b", "clips"])
    for key, n in sorted(counts.items()):
        out.writerow([*key, n])
    for source, n in sorted(missing.items()):
        out.writerow([source, "", "wav_missing", "", "", n])


if __name__ == "__main__":
    main()
