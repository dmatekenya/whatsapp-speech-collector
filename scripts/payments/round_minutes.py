"""Minutes per speaker for one round, with clips flagged for a check before paying (read-only).

Runs in the api container on the server, from data/tmp-qc/ (mounted as /app/data/tmp-qc/), next
to features.py (src/audio/features.py). See README.md in this folder for the commands.

    python /app/data/tmp-qc/round_minutes.py --round cohort-1

Clips are the ones the bot counts toward a participant's minutes (minutes_recorded in
src/tasks/bank.py): the current recording of each recorded or accepted assignment in a session
of the round's main enrollments, stored, not a duplicate and not rejected at arrival. Test
participants are left out.

Flags per clip:
- flag_sentence: a sentence whose latest qc_results CER is above SENTENCE_CER_ABOVE and whose
  prompt has no digits; sentence_reason is stopped_early if the length ratio is below
  STOPPED_EARLY_BELOW, otherwise mismatch.
- flag_no_speech: compression ratio at most NO_SPEECH_COMPRESSION_AT_MOST (rule (b)
  of the no-speech check in config/qc_checks.yaml), or no words in a clip longer than
  EMPTY_CLIP_OVER_S.
- flag_extreme_noise: level SNR below EXTREME_NOISE_SNR_BELOW, computed from the WAV.
- supervisor_reject: recordings.qc_tier3 is reject (the latest supervisor decision).

Speaker table (minutes): each clip counts once, under the first that applies:
supervisor_rejected; a supervisor accept (wrong_sentence_supervisor_accepted if the sentence
flag is set, otherwise nothing: an accept overrides the flags); wrong_sentence; no_speech;
extreme_noise. total_rejected is the sum of supervisor_rejected, wrong_sentence, no_speech and
extreme_noise; accepted = recorded - total_rejected; pay_mwk = accepted x MWK_PER_MINUTE.
Minutes are rounded to 0.01 before the sums, so each row adds up as shown. A speaker is marked
check_before_paying if total_rejected is above CHECK_SHARE_ABOVE of recorded or wrong_sentence
is above CHECK_WRONG_SENTENCE_MIN_ABOVE minutes.

Writes to --out (default: this folder): <round>_clips.csv, <round>_speakers.csv, and, for the
speakers marked check_before_paying, selection.csv (the format scripts/make_review_page.py page reads)
and ids.txt. Participant IDs only: no names, phone numbers, transcripts or audio.
"""

import argparse
import csv
import importlib.util
import math
import random
import sys
from collections import defaultdict
from pathlib import Path

sys.path.insert(0, "/app")

from sqlalchemy import bindparam, text

HERE = Path(__file__).resolve().parent

# ========
# SETTINGS
# ========
STUDY = "main"
# Assignment statuses whose recording counts toward minutes (COUNTED_STATUSES in src/tasks/bank.py).
COUNTED_STATUSES = ("recorded", "accepted")
SENTENCE_CER_ABOVE = 0.40
STOPPED_EARLY_BELOW = 0.6          # length ratio
NO_SPEECH_COMPRESSION_AT_MOST = 0.684
EMPTY_CLIP_OVER_S = 5.0
EXTREME_NOISE_SNR_BELOW = 16.2     # level SNR in dB: the "beyond validated" noise band
CLEAN_ABOVE_DB = 29.5              # level SNR band edges from the round-2 report, for the band column
CHECK_SHARE_ABOVE = 0.15         # check_before_paying: share of recorded minutes rejected
CHECK_WRONG_SENTENCE_MIN_ABOVE = 5.0
MWK_PER_MINUTE = 700
SEED = 20261212                    # shuffles the listening order


# ========
# FEATURES
# ========
def load_features():
    """features.py copied next to this script on the server, else the repository's module."""
    local = HERE / "features.py"
    if not local.exists():
        from src.audio import features
        return features
    spec = importlib.util.spec_from_file_location("qc_features", local)
    module = importlib.util.module_from_spec(spec)
    sys.modules["qc_features"] = module
    spec.loader.exec_module(module)
    return module


# =====
# QUERY
# =====
CLIPS = text("""
SELECT r.id AS recording_id, a.participant_id, a.prompt_type, r.duration_s, r.wav_path,
       r.qc_tier3, r.qc_tier3_reason, (q.id IS NOT NULL) AS qc_scored,
       q.cer, q.length_ratio, q.has_digits, q.word_count, q.compression_ratio
FROM assignments a
JOIN recordings r ON r.id = a.recording_id
JOIN sessions s ON s.id = a.session_id
JOIN enrollments e ON e.id = s.enrollment_id
JOIN participants p ON p.participant_id = a.participant_id
LEFT JOIN LATERAL (
    SELECT id, cer, length_ratio, has_digits, word_count, compression_ratio FROM qc_results
    WHERE recording_id = r.id ORDER BY created_at DESC, id DESC LIMIT 1) q ON true
WHERE e.study = :study AND e.round = :round
  AND NOT p.is_test
  AND a.status IN :statuses
  AND r.status = 'stored'
  AND r.duplicate_of_recording_id IS NULL
  AND r.qc_status <> 'rejected'
ORDER BY a.participant_id, r.id
""").bindparams(bindparam("statuses", expanding=True))


def fetch(conn, round_name: str) -> list[dict]:
    """The round's counted clips, in a read-only transaction."""
    conn.execute(text("SET TRANSACTION READ ONLY"))
    rows = conn.execute(CLIPS, {"study": STUDY, "round": round_name, "statuses": list(COUNTED_STATUSES)})
    clips = [dict(r) for r in rows.mappings()]
    conn.rollback()
    return clips


# =====
# FLAGS
# =====
def band(snr: float | None) -> str:
    if snr is None:
        return ""
    if snr > CLEAN_ABOVE_DB:
        return "clean"
    return "noticeable" if snr >= EXTREME_NOISE_SNR_BELOW else "beyond"


def flag(clip: dict, snr: float | None) -> dict:
    """Adds level_snr_db, the four flags and sentence_reason to one clip."""
    c = {**clip, "level_snr_db": snr}
    cer, ratio, words, compression = c["cer"], c["length_ratio"], c["word_count"], c["compression_ratio"]
    c["flag_sentence"] = (c["prompt_type"] == "sentence" and cer is not None and cer > SENTENCE_CER_ABOVE
                          and not c["has_digits"])  # fmt: skip
    c["sentence_reason"] = ""
    if c["flag_sentence"]:
        stopped = ratio is not None and ratio < STOPPED_EARLY_BELOW
        c["sentence_reason"] = "stopped_early" if stopped else "mismatch"
    empty = words == 0 and (c["duration_s"] or 0) > EMPTY_CLIP_OVER_S
    c["flag_no_speech"] = bool(empty or (compression is not None and compression <= NO_SPEECH_COMPRESSION_AT_MOST))
    c["flag_extreme_noise"] = snr is not None and snr < EXTREME_NOISE_SNR_BELOW
    c["supervisor_reject"] = c["qc_tier3"] == "reject"
    return c


def category(c: dict) -> str | None:
    """Where a clip's minutes count in the speaker table: each clip once, the first that applies."""
    if c["supervisor_reject"]:
        return "supervisor_rejected"
    if c["qc_tier3"] == "accept":
        return "wrong_sentence_supervisor_accepted" if c["flag_sentence"] else None
    if c["flag_sentence"]:
        return "wrong_sentence"
    if c["flag_no_speech"]:
        return "no_speech"
    if c["flag_extreme_noise"]:
        return "extreme_noise"
    return None


# Categories deducted from the pay (total_rejected); also what selection.csv lists.
REJECTED = ("supervisor_rejected", "wrong_sentence", "no_speech", "extreme_noise")


def flag_types(c: dict) -> str:
    names = [("supervisor_reject", "supervisor_reject"), ("flag_sentence", "sentence"),
             ("flag_no_speech", "no_speech"), ("flag_extreme_noise", "extreme_noise")]  # fmt: skip
    return "+".join(name for key, name in names if c[key])


# ========
# SPEAKERS
# ========
def speakers(clips: list[dict]) -> list[dict]:
    totals = defaultdict(lambda: defaultdict(float))
    for c in clips:
        minutes = (c["duration_s"] or 0) / 60
        t = totals[c["participant_id"]]
        t["recorded"] += minutes
        if (cat := category(c)) is not None:
            t[cat] += minutes
    rows = []
    for pid, t in sorted(totals.items()):
        m = {k: round(t[k], 2) for k in ("recorded", "wrong_sentence_supervisor_accepted", *REJECTED)}
        rejected = round(sum(m[k] for k in REJECTED), 2)
        accepted = round(m["recorded"] - rejected, 2)
        check = (m["recorded"] > 0 and rejected / m["recorded"] > CHECK_SHARE_ABOVE) \
            or m["wrong_sentence"] > CHECK_WRONG_SENTENCE_MIN_ABOVE
        rows.append({
            "participant_id": pid,
            **{k: m[k] for k in ("recorded", "supervisor_rejected", "wrong_sentence",
                                 "wrong_sentence_supervisor_accepted", "no_speech", "extreme_noise")},
            "total_rejected": rejected,
            "accepted": accepted,
            "pay_mwk": round(accepted * MWK_PER_MINUTE),
            "check_before_paying": check,
        })
    return rows


def selection(clips: list[dict], speaker_rows: list[dict], source: str) -> list[dict]:
    """Rejected clips of the speakers marked check_before_paying, in a shuffled listening order."""
    marked = {s["participant_id"] for s in speaker_rows if s["check_before_paying"]}
    chosen = [{
        "recording_id": c["recording_id"],
        "group": flag_types(c),
        "verdict": c["qc_tier3"] or "",
        "reason": c["qc_tier3_reason"] or "",
        "level_snr_db": c["level_snr_db"],
        "band": band(c["level_snr_db"]),
        "task_type": c["prompt_type"],
        "source": source,
    } for c in clips if c["participant_id"] in marked and category(c) in REJECTED]
    random.Random(SEED).shuffle(chosen)
    return [{"listen_no": i, **c} for i, c in enumerate(chosen, 1)]


# ======
# OUTPUT
# ======
CLIP_FIELDS = ["recording_id", "participant_id", "prompt_type", "duration_s", "qc_scored", "cer", "length_ratio",
               "has_digits", "word_count", "compression_ratio", "level_snr_db", "tier3_verdict", "tier3_reason",
               "flag_sentence", "sentence_reason", "flag_no_speech", "flag_extreme_noise", "supervisor_reject"]
SPEAKER_FIELDS = ["participant_id", "recorded", "supervisor_rejected", "wrong_sentence",
                  "wrong_sentence_supervisor_accepted", "no_speech", "extreme_noise", "total_rejected", "accepted",
                  "pay_mwk", "check_before_paying"]
SELECTION_FIELDS = ["listen_no", "recording_id", "group", "verdict", "reason", "level_snr_db", "band",
                    "task_type", "source"]


def cell(v):
    if v is None or (isinstance(v, float) and not math.isfinite(v)):
        return ""
    if isinstance(v, bool):
        return int(v)
    return round(v, 4) if isinstance(v, float) else v


def write(path: Path, fields: list[str], rows: list[dict]) -> None:
    with open(path, "w", newline="") as f:
        w = csv.writer(f)
        w.writerow(fields)
        for r in rows:
            w.writerow([cell(r.get(k)) for k in fields])


# ===
# RUN
# ===
def main(argv: list[str] | None = None) -> None:
    p = argparse.ArgumentParser(description=__doc__.split("\n")[0])
    p.add_argument("--round", required=True, help="enrollment round, e.g. cohort-1")
    p.add_argument("--out", type=Path, default=HERE, help="folder for the CSVs (default: this script's folder)")
    args = p.parse_args(argv)

    from src.config import get_settings
    from src.storage.db import get_sync_engine

    features = load_features()
    with get_sync_engine().connect() as conn:
        rows = fetch(conn, args.round)
    if not rows:
        sys.exit(f"no counted clips for {STUDY}/{args.round}")

    root = get_settings().audio_root
    clips, missing = [], 0
    for r in rows:
        path = root / r["wav_path"] if r["wav_path"] else None
        snr = None
        if path is not None and path.exists():
            snr = features.compute_file(path, ["level_snr_db"])["level_snr_db"]
        else:
            missing += 1
        c = flag(r, snr)
        c["tier3_verdict"], c["tier3_reason"] = c["qc_tier3"], c["qc_tier3_reason"]
        clips.append(c)

    speaker_rows = speakers(clips)
    picked = selection(clips, speaker_rows, f"{STUDY}/{args.round}")
    args.out.mkdir(parents=True, exist_ok=True)
    write(args.out / f"{args.round}_clips.csv", CLIP_FIELDS, clips)
    write(args.out / f"{args.round}_speakers.csv", SPEAKER_FIELDS, speaker_rows)
    write(args.out / "selection.csv", SELECTION_FIELDS, picked)
    (args.out / "ids.txt").write_text("".join(f"{c['recording_id']}\n" for c in picked))

    total = {k: sum(s[k] for s in speaker_rows) for k in ("recorded", "total_rejected", "accepted", "pay_mwk")}
    print(f"{STUDY}/{args.round}: {len(clips)} clips, {len(speaker_rows)} speakers; minutes recorded "
          f"{total['recorded']:.2f}, rejected {total['total_rejected']:.2f}, accepted {total['accepted']:.2f}; "
          f"pay {total['pay_mwk']:,} MWK", file=sys.stderr)
    for cat in (*REJECTED, "wrong_sentence_supervisor_accepted"):
        cs = [c for c in clips if category(c) == cat]
        print(f"  {cat}: {len(cs)} clips, {sum((c['duration_s'] or 0) for c in cs) / 60:.2f} min", file=sys.stderr)
    print(f"  not scored by tier 2 (no CER or word count): {sum(not c['qc_scored'] for c in clips)}; "
          f"WAV missing (no level SNR): {missing}", file=sys.stderr)
    print(f"  speakers to check before paying: {sum(s['check_before_paying'] for s in speaker_rows)}, "
          f"{len(picked)} clips in selection.csv", file=sys.stderr)

if __name__ == "__main__":
    main()
