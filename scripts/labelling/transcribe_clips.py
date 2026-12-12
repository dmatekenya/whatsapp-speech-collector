"""Transcribe labelled-dataset clips with the deployed ASR app, without touching the database.

For clips the ASR batch never transcribed (the staged QC calibration recordings). Uses the same
deployed Modal app, model and chunking as the ASR batch (src/asr/client.py, src/asr/batch.py,
config/asr_batch.yaml), but sends the dataset's WAV copies and writes the results to a private
JSONL file instead of the transcripts table. The file holds transcript text: keep it under
data/ (git-ignored) and never share it.

    uv run python -m scripts.labelling.transcribe_clips \
        --key data/labelling/keys/qc-2026-11-key.csv \
        --audio-dir data/labelling/dataset/qc-2026-11/audio \
        --source staged \
        --out data/labelling/private/qc-2026-11-asr-whisper_b.jsonl \
        --expect-revision 69e964d44e8d

Clips already in --out are skipped, so an interrupted run can be resumed. A clip over 30 s
whose result does not say long_form: true is not saved (as in the ASR batch). With
--expect-revision, the run stops if the deployed app reports another model commit.
"""

import argparse
import csv
import json
import sys
from pathlib import Path

from src.asr.batch import LONG_FORM_SECONDS, Clip, chunk_clips
from src.asr.client import ModalTranscriber
from src.asr.config import load_asr_config
from src.audio.levels import read_wav


# =========
# SELECTION
# =========
def select(key_path: Path, audio_dir: Path, sources: list[str], done: set[int]) -> tuple[list[Clip], dict[int, str]]:
    """Clips of the given sources not yet in the output, as ASR-batch Clips keyed by recording_id."""
    with open(key_path, newline="") as f:
        rows = [r for r in csv.DictReader(f) if not sources or r["source"] in sources]
    clips, clip_ids = [], {}
    for r in rows:
        recording_id = int(r["recording_id"])
        if recording_id in done:
            continue
        path = audio_dir / f"{r['clip']}.wav"
        clips.append(Clip(recording_id, path, path.stat().st_size, read_wav(path).duration_s))
        clip_ids[recording_id] = r["clip"]
    return clips, clip_ids


def already_done(out: Path) -> set[int]:
    if not out.exists():
        return set()
    with out.open() as f:
        return {json.loads(line)["recording_id"] for line in f if line.strip()}


# ===
# RUN
# ===
def main(argv: list[str] | None = None) -> int:
    p = argparse.ArgumentParser(description=__doc__.split("\n")[0])
    p.add_argument("--key", type=Path, required=True)
    p.add_argument("--audio-dir", type=Path, required=True)
    p.add_argument("--source", action="append", default=[], help="key source(s) to send (repeatable)")
    p.add_argument("--out", type=Path, required=True)
    p.add_argument("--model", help="model key (default: modal.model in config/asr_batch.yaml)")
    p.add_argument("--expect-revision", help="stop if the app reports another model commit (prefix)")
    p.add_argument("--dry-run", action="store_true")
    args = p.parse_args(argv)

    config = load_asr_config()
    model_key = args.model or config.modal.model
    clips, clip_ids = select(args.key, args.audio_dir, args.source, already_done(args.out))
    chunks = chunk_clips(clips, config.modal.chunk_clips, config.modal.chunk_max_bytes)
    print(f"{len(clips)} clips, {sum(c.duration_s for c in clips) / 60:.1f} audio minutes, "
          f"{len(chunks)} chunks, model {model_key}")
    if args.dry_run or not clips:
        return 0

    durations = {c.recording_id: c.duration_s for c in clips}
    payloads = ([(c.recording_id, c.path.read_bytes()) for c in chunk] for chunk in chunks)
    transcriber = ModalTranscriber(config.modal.app_name, config.modal.class_name)
    saved = failed = 0
    args.out.parent.mkdir(parents=True, exist_ok=True)
    with args.out.open("a", encoding="utf-8") as out:
        for result in transcriber.transcribe_chunks(model_key, payloads):
            if isinstance(result, BaseException):
                print(f"chunk failed: {type(result).__name__}: {result}", file=sys.stderr)
                failed += 1
                continue
            model = result.get("model", {})
            revision = model.get("revision") or ""
            if args.expect_revision and not revision.startswith(args.expect_revision):
                print(f"model revision {revision[:12]} is not {args.expect_revision}: stopping", file=sys.stderr)
                return 1
            for row in result["clips"]:
                rid = row["recording_id"]
                if row.get("error"):
                    failed += 1
                    continue
                if durations[rid] > LONG_FORM_SECONDS and row.get("long_form") is not True:
                    failed += 1
                    continue
                out.write(json.dumps({
                    "recording_id": rid, "clip": clip_ids[rid], "model_key": model_key,
                    "model_repo": model.get("repo"), "model_revision": revision,
                    "text": row.get("text") or "", "avg_logprob": row.get("avg_logprob"),
                    "long_form": row.get("long_form"), "audio_seconds": row.get("audio_seconds"),
                }, ensure_ascii=False) + "\n")
                saved += 1
            out.flush()
    print(f"saved {saved}, failed {failed}")
    return 0 if not failed else 1


if __name__ == "__main__":
    sys.exit(main())
