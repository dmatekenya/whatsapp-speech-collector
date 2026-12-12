"""Signal and ASR features for the clips of a labelled QC dataset.

Writes, next to clips.csv:
  signal_features.csv  clip + src/audio/features.py (default set and the Silero VAD features)
  speaker_features.csv clip + src/audio/speakers.py (with --speakers: pyannote speaker count,
                       dominant speaker share, second speaker time, overlapped speech)
  asr_features.csv     clip + src/qc/checks.asr_features() (word count, words per second,
                       avg log-probability and its missing flag, compression ratio, empty
                       transcript, CER/WER for sentences, is_sentence) + model revision

Neither file holds transcript text. The inputs that do are private (data/labelling/private/,
never shared): the database export (latest whisper_b transcript, active_seconds, prompt text
of sentences) and the JSONL from scripts/labelling/transcribe_clips.py for clips the ASR
batch never transcribed. A clip in both uses the database transcript.

    uv run python -m scripts.labelling.qc_clip_features \
        --dataset data/labelling/dataset/qc-2026-11 \
        --key data/labelling/keys/qc-2026-11-key.csv \
        --db-export data/labelling/private/qc-2026-11-db-asr-prompts.csv \
        --staged-prompts data/labelling/private/qc-2026-11-db-staged-prompts.csv \
        --modal data/labelling/private/qc-2026-11-asr-whisper_b.jsonl
"""

import argparse
import json
import sys
from pathlib import Path

import pandas as pd

from src.audio.features import DEFAULT_FEATURES, VAD_FEATURES, compute_file
from src.qc.checks import asr_features

SIGNAL = [*DEFAULT_FEATURES, *VAD_FEATURES]


# ======
# SIGNAL
# ======
def signal_features(clips: list[str], audio_dir: Path, names: list[str]) -> pd.DataFrame:
    rows = []
    for i, clip in enumerate(clips, 1):
        rows.append({"clip": clip, **compute_file(audio_dir / f"{clip}.wav", names)})
        if i % 100 == 0:
            print(f"  signal features: {i}/{len(clips)}", file=sys.stderr)
    return pd.DataFrame(rows)


# ========
# SPEAKERS
# ========
def speaker_features(clips: list[str], audio_dir: Path) -> pd.DataFrame:
    from src.audio.speakers import speech_features

    rows = []
    for i, clip in enumerate(clips, 1):
        rows.append({"clip": clip, **speech_features(audio_dir / f"{clip}.wav")})
        if i % 50 == 0:
            print(f"  speaker features: {i}/{len(clips)}", file=sys.stderr)
    return pd.DataFrame(rows)


# ===
# ASR
# ===
def transcripts(key: pd.DataFrame, db: pd.DataFrame, staged: pd.DataFrame | None,
                modal_path: Path | None) -> pd.DataFrame:
    """One row per key clip: transcript, avg_logprob, active_seconds, task type, prompt text, revision."""
    db = db.copy()
    # psql CSV writes booleans as t/f; plain object columns accept the Modal values filled in below.
    db["long_form"] = db.long_form.map({"t": True, "f": False, True: True, False: False}).astype(object)
    for column in ["prompt_type", "prompt_text", "transcript", "model_revision"]:
        db[column] = db[column].astype(object)
    if staged is not None:  # calibration clips: task and prompt from calibration_clips
        fill = staged.set_index("recording_id")
        idx = db.recording_id.isin(fill.index)
        db.loc[idx, "prompt_type"] = db.loc[idx, "recording_id"].map(fill.prompt_type)
        db.loc[idx, "prompt_text"] = db.loc[idx, "recording_id"].map(fill.prompt_text)
    # model_revision is set on every ASR transcript; text alone can't tell, as pandas reads an
    # empty transcript as missing.
    db["transcript_source"] = db.model_revision.notna().map({True: "database", False: None})
    if modal_path is not None and modal_path.exists():
        with modal_path.open() as f:
            modal = pd.DataFrame([json.loads(line) for line in f if line.strip()]).set_index("recording_id")
        need = db.transcript_source.isna() & db.recording_id.isin(modal.index)
        rid = db.loc[need, "recording_id"]
        db.loc[need, "transcript"] = rid.map(modal.text).values
        db.loc[need, "avg_logprob"] = rid.map(modal.avg_logprob).values
        db.loc[need, "long_form"] = rid.map(modal.long_form).values
        db.loc[need, "model_revision"] = rid.map(modal.model_revision).values
        db.loc[need, "transcript_source"] = "modal"
    out = key[["clip", "recording_id"]].merge(db, on="recording_id", how="left")
    # An empty transcript comes back from psql CSV as an empty field: keep it as "".
    out["transcript"] = out.transcript.where(out.transcript_source.isna(), out.transcript.fillna(""))
    return out


def asr_table(rows: pd.DataFrame) -> pd.DataFrame:
    records = []
    for r in rows.itertuples():
        if r.transcript_source is None or pd.isna(r.transcript_source):
            records.append({"clip": r.clip, "transcript_source": None})
            continue
        records.append({
            "clip": r.clip,
            **asr_features(
                r.transcript,
                None if pd.isna(r.avg_logprob) else float(r.avg_logprob),
                None if pd.isna(r.active_seconds) else float(r.active_seconds),
                None if pd.isna(r.prompt_type) else r.prompt_type,
                None if pd.isna(r.prompt_text) else r.prompt_text,
            ),
            "long_form": r.long_form,
            "model_revision": (r.model_revision or "")[:12],
            "transcript_source": r.transcript_source,
        })
    return pd.DataFrame(records)


# ===
# RUN
# ===
def main(argv: list[str] | None = None) -> int:
    p = argparse.ArgumentParser(description=__doc__.split("\n")[0])
    p.add_argument("--dataset", type=Path, required=True, help="folder with clips.csv and audio/")
    p.add_argument("--key", type=Path, required=True)
    p.add_argument("--db-export", type=Path, required=True)
    p.add_argument("--staged-prompts", type=Path)
    p.add_argument("--modal", type=Path)
    p.add_argument("--no-vad", action="store_true", help="skip vad_speech_ratio (needs silero-vad)")
    p.add_argument("--skip-signal", action="store_true", help="keep an existing signal_features.csv")
    p.add_argument("--speakers", action="store_true", help="also write speaker_features.csv (pyannote)")
    args = p.parse_args(argv)

    clips = pd.read_csv(args.dataset / "clips.csv", usecols=["clip"])["clip"].tolist()
    if not (args.skip_signal and (args.dataset / "signal_features.csv").exists()):
        names = DEFAULT_FEATURES if args.no_vad else SIGNAL
        signal_features(clips, args.dataset / "audio", names).to_csv(args.dataset / "signal_features.csv", index=False)

    if args.speakers:
        speaker_features(clips, args.dataset / "audio").to_csv(args.dataset / "speaker_features.csv", index=False)

    key = pd.read_csv(args.key)
    key = key[key["clip"].isin(clips)]
    staged = pd.read_csv(args.staged_prompts) if args.staged_prompts else None
    asr = asr_table(transcripts(key, pd.read_csv(args.db_export), staged, args.modal))
    asr.to_csv(args.dataset / "asr_features.csv", index=False)
    missing = asr.transcript_source.isna().sum()
    print(f"signal features: {len(clips)} clips; ASR features: {len(asr) - missing} clips, "
          f"{missing} without a transcript; by source {asr.transcript_source.value_counts().to_dict()}; "
          f"revisions {asr.model_revision.value_counts().to_dict()}")
    return 0


if __name__ == "__main__":
    sys.exit(main())
