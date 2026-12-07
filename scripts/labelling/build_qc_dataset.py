"""Build the QC calibration labelled dataset from Label Studio exports.

Reads the JSON exports of every Pass 1 project (the old shared project and the
per-rater projects), keeps one clean label per rater and clip, and writes:

  labels_long.csv   one row per rater x clip (anonymised rater tags R1, R2, ...)
  clips.csv         one row per clip: majority answers, agreement, issue-tag
                    counts, derived "usable" label, study metadata from the key, and
                    each rater's own answers side by side (R1_speaker, R2_usable, ...)
  metadata.csv      Hugging Face "audiofolder" index (file_name + clips.csv columns)
  audio/<clip>.wav  copies of the bundle audio (with --audio-dir)
  build_report.txt  counts and every exclusion rule that was applied

Cleaning rules
--------------
- Skipped (cancelled) annotations are dropped.
- Annotations last saved by someone other than their author are dropped: they
  were overwritten in the shared project and no longer hold the author's answers.
- If a rater has several clean annotations on one clip (double submit), the
  earliest is kept.
- A rater's label is flagged ``seen_other = 1`` when that rater had earlier
  opened and saved over another rater's label on the same clip.
- Accounts not in the rater map (admin, test accounts) are dropped.

Usage
-----
python build_qc_dataset.py \
    --exports ~/Downloads/project-*.json \
    --key data/labelling/keys/qc-2026-11-key.csv \
    --audio-dir data/labelling/bundles/qc-2026-11 \
    --out data/labelling/dataset/qc-2026-11

Standard library only.
"""

# =======
# IMPORTS
# =======
import argparse
import csv
import json
import shutil
import sys
from collections import Counter, defaultdict
from pathlib import Path

# =========
# CONSTANTS
# =========
QUESTIONS = ["speaker", "transcribability", "language"]

ISSUE_TAGS = {
    "No issues": "no_issues",
    "Background noise (not voices or music)": "background_noise",
    "Wind": "wind",
    "Handling noise": "handling_noise",
    "Background voices (words not understandable)": "background_voices",
    "Competing speech (another person's words understandable)": "competing_speech",
    "Background music": "background_music",
    "Echo": "echo",
    "Far from phone": "far_from_phone",
    "Too quiet": "too_quiet",
    "Muffled": "muffled",
    "Distortion": "distortion",
    "Cut off": "cut_off",
    "Other": "other",
}

# Key columns kept in the shareable dataset. recording_id and wav_path point
# back into the production database and file system, so they are only kept
# with --internal.
KEY_PUBLIC = ["source", "participant_id", "condition", "task", "tier2"]
KEY_INTERNAL = ["recording_id", "wav_path"]

# Staged recording conditions (protocol.md, Table 1). Pilot clips have no
# condition: source tells them apart.
CONDITIONS = {
    "C1": "Good",
    "C2": "Too quiet",
    "C3": "Arm's length",
    "C4": "Background voices",
    "C5": "Background music",
    "C6": "Noisy surroundings",
    "C7": "Echo",
    "C8": "Muffled microphone",
    "C9": "Silence in a quiet room",
    "C10": "Silence with background speech",
}

DEFAULT_RATER_MAP = "2=R1,3=R2,4=R3"


# =============
# DERIVED LABEL
# =============
def is_usable(label, allow_mixed=True):
    """Usable for ASR training, as defined in labelling-methodology.md.

    One main speaker AND transcribability All or Most AND Chichewa (optionally
    mixed) AND neither Competing speech nor Cut off.
    """
    if label["speaker"] is None or label["transcribability"] is None or label["language"] is None:
        return None
    languages = {"Chichewa"}
    if allow_mixed:
        languages.add("Chichewa mixed with another language (whole phrases)")
    return int(
        label["speaker"] == "One main speaker"
        and label["transcribability"].split(":")[0] in ("All", "Most")
        and label["language"] in languages
        and "competing_speech" not in label["issues"]
        and "cut_off" not in label["issues"]
    )


# ===============
# READING EXPORTS
# ===============
def read_exports(paths):
    """Return every annotation as a flat dict."""
    def choice(answers, name):
        value = answers.get(name, {}).get("choices")
        return value[0] if value else None

    rows = []
    for path in paths:
        with open(path) as handle:
            tasks = json.load(handle)
        for task in tasks:
            clip = task["data"]["clip"]
            for ann in task.get("annotations", []):
                answers = {r["from_name"]: r["value"] for r in ann.get("result", [])}

                issues = answers.get("issues", {}).get("choices", []) or []
                note = answers.get("note", {}).get("text")
                rows.append({
                    "project": ann.get("project", task.get("project")),
                    "annotation_id": ann["id"],
                    "clip": clip,
                    "author": ann["completed_by"],
                    "editor": ann.get("updated_by"),
                    "cancelled": bool(ann.get("was_cancelled")),
                    "created_at": ann.get("created_at", ""),
                    "lead_time_s": ann.get("lead_time"),
                    "speaker": choice(answers, "speaker"),
                    "transcribability": choice(answers, "transcribability"),
                    "language": choice(answers, "language"),
                    "issues": [ISSUE_TAGS.get(i, i) for i in issues],
                    "note": " ".join(note) if isinstance(note, list) else (note or ""),
                })
    return rows


def clean_labels(rows, rater_map, report):
    """Apply the cleaning rules and return {(rater_user_id, clip): row}."""
    report.append(f"annotations read: {len(rows)}")

    cancelled = [r for r in rows if r["cancelled"]]
    overwritten = [r for r in rows if not r["cancelled"]
                   and r["editor"] not in (None, r["author"])]
    report.append(f"dropped skipped (cancelled): {len(cancelled)}")
    report.append(f"dropped overwritten by another rater: {len(overwritten)} "
                  f"{dict(Counter((r['author'], r['editor']) for r in overwritten))}")

    # (editor, clip) pairs: the editor saw someone else's answers on that clip
    seen_other = {(r["editor"], r["clip"]) for r in overwritten}

    kept = [r for r in rows if not r["cancelled"] and r["editor"] in (None, r["author"])]
    unknown = Counter(r["author"] for r in kept if r["author"] not in rater_map)
    if unknown:
        report.append(f"dropped accounts not in rater map: {dict(unknown)}")
    kept = [r for r in kept if r["author"] in rater_map]

    clean, duplicates = {}, 0
    for r in sorted(kept, key=lambda r: r["created_at"]):
        key = (r["author"], r["clip"])
        if key in clean:
            duplicates += 1
            continue
        r["seen_other"] = int(key in seen_other)
        clean[key] = r
    report.append(f"dropped later duplicates of the same rater and clip: {duplicates}")
    report.append(f"clean labels: {len(clean)} "
                  f"{dict(sorted(Counter(rater_map[a] for a, _ in clean).items()))}")
    report.append(f"labels flagged seen_other: {sum(r['seen_other'] for r in clean.values())}")
    return clean


# ===========
# AGGREGATION
# ===========
def majority(values):
    """Most common non-empty value, its share, and whether it is a tie."""
    values = [v for v in values if v is not None]
    if not values:
        return None, None, 0
    counts = Counter(values).most_common()
    top, n = counts[0]
    tie = int(len(counts) > 1 and counts[1][1] == n)
    return (None if tie else top), round(n / len(values), 3), tie


def aggregate(clean, allow_mixed, rater_map):
    by_clip = defaultdict(list)
    for (_, clip), r in clean.items():
        r["usable"] = is_usable(r, allow_mixed)
        by_clip[clip].append(r)

    clips = {}
    for clip, labels in by_clip.items():
        row = {"clip": clip, "n_raters": len(labels),
               "n_seen_other": sum(r["seen_other"] for r in labels)}
        for q in QUESTIONS:
            value, share, tie = majority([r[q] for r in labels])
            row[f"{q}_majority"] = value
            row[f"{q}_agreement"] = share
            row[f"{q}_tie"] = tie
        votes = [r["usable"] for r in labels if r["usable"] is not None]
        row["usable_votes"] = sum(votes)
        row["usable_majority"] = int(sum(votes) * 2 > len(votes)) if votes else None
        row["usable_unanimous"] = int(len(set(votes)) == 1) if votes else None
        for tag in ISSUE_TAGS.values():
            row[f"n_{tag}"] = sum(tag in r["issues"] for r in labels)
        # Each rater's own answers, side by side, for other aggregation rules.
        for r in labels:
            tag = rater_map[r["author"]]
            for q in QUESTIONS:
                row[f"{tag}_{q}"] = r[q]
            row[f"{tag}_issues"] = ";".join(r["issues"])
            row[f"{tag}_usable"] = r["usable"]
            row[f"{tag}_seen_other"] = r["seen_other"]
        clips[clip] = row
    return clips


# =============
# KEY AND AUDIO
# =============
def read_key(path, internal):
    if not path:
        return {}, []
    with open(path, newline="") as f:
        rows = list(csv.DictReader(f))
    columns = [c for c in KEY_PUBLIC + (KEY_INTERNAL if internal else []) if c in rows[0]]
    key = {r["clip"]: {c: r[c] for c in columns} for r in rows}
    if "condition" in columns:
        i = columns.index("condition") + 1
        columns = columns[:i] + ["condition_name"] + columns[i:]
        for meta in key.values():
            meta["condition_name"] = CONDITIONS.get(meta["condition"], "")
    return key, columns


def copy_audio(clips, audio_dir, out, report):
    audio_out = out / "audio"
    audio_out.mkdir(parents=True, exist_ok=True)
    missing = 0
    for clip in clips:
        src = audio_dir / f"{clip}.wav"
        if not src.exists():
            missing += 1
            continue
        dst = audio_out / src.name
        if not dst.exists() or dst.stat().st_size != src.stat().st_size:
            shutil.copy2(src, dst)
    report.append(f"audio copied: {len(clips) - missing}, missing: {missing}")


# =======
# WRITING
# =======
def write_csv(path, rows, columns):
    with open(path, "w", newline="") as f:
        w = csv.DictWriter(f, fieldnames=columns, extrasaction="ignore")
        w.writeheader()
        w.writerows(rows)


def main():
    p = argparse.ArgumentParser(description=__doc__.split("\n")[0])
    p.add_argument("--exports", nargs="+", required=True, help="Label Studio JSON exports")
    p.add_argument("--key", help="bundle key CSV (clip -> study metadata)")
    p.add_argument("--audio-dir", help="bundle folder with <clip>.wav files")
    p.add_argument("--out", required=True, help="output folder")
    p.add_argument("--rater-map", default=DEFAULT_RATER_MAP,
                   help=f"Label Studio user id to rater tag (default {DEFAULT_RATER_MAP})")
    p.add_argument("--no-mixed", action="store_true",
                   help="count mixed-language clips as not usable")
    p.add_argument("--internal", action="store_true",
                   help="keep recording_id and wav_path (do not share this version)")
    args = p.parse_args()

    rater_map = {int(k): v for k, v in (x.split("=") for x in args.rater_map.split(","))}
    out = Path(args.out).expanduser()
    out.mkdir(parents=True, exist_ok=True)
    report = [f"exports: {', '.join(Path(e).name for e in args.exports)}",
              f"rater map: {rater_map}",
              f"usable rule: mixed language {'NOT ' if args.no_mixed else ''}allowed"]

    clean = clean_labels(read_exports(args.exports), rater_map, report)
    clips = aggregate(clean, allow_mixed=not args.no_mixed, rater_map=rater_map)
    key, key_columns = read_key(args.key, args.internal)
    if key:
        no_key = [c for c in clips if c not in key]
        report.append(f"clips without a key row: {len(no_key)}")
        report.append("clips per source and condition: " + str(dict(sorted(Counter(
            (key.get(c, {}).get("source", "?"), key.get(c, {}).get("condition", "") or "-")
            for c in clips).items()))))
        for clip, row in clips.items():
            row.update(key.get(clip, {}))

    # labels_long.csv
    long_rows = []
    for (author, clip), r in sorted(clean.items(), key=lambda kv: (kv[0][1], rater_map[kv[0][0]])):
        long_rows.append({
            "clip": clip, "rater": rater_map[author],
            "speaker": r["speaker"], "transcribability": r["transcribability"],
            "language": r["language"], "issues": ";".join(r["issues"]),
            "usable": r["usable"], "seen_other": r["seen_other"],
            "lead_time_s": r["lead_time_s"], "created_at": r["created_at"],
            "note": r["note"],
            **{c: key.get(clip, {}).get(c) for c in key_columns},
        })
    write_csv(out / "labels_long.csv", long_rows,
              ["clip", "rater", "speaker", "transcribability", "language", "issues",
               "usable", "seen_other", "lead_time_s", "created_at", "note"] + key_columns)

    # clips.csv and metadata.csv
    clip_columns = (["clip"] + key_columns + ["n_raters", "n_seen_other"]
                    + [f"{q}_{s}" for q in QUESTIONS for s in ("majority", "agreement", "tie")]
                    + ["usable_votes", "usable_majority", "usable_unanimous"]
                    + [f"n_{t}" for t in ISSUE_TAGS.values()]
                    + [f"{tag}_{field}" for tag in sorted(set(rater_map.values()))
                       for field in [*QUESTIONS, "issues", "usable", "seen_other"]])
    clip_rows = sorted(clips.values(), key=lambda r: r["clip"])
    write_csv(out / "clips.csv", clip_rows, clip_columns)

    if args.audio_dir:
        copy_audio(clips, Path(args.audio_dir).expanduser(), out, report)
        for r in clip_rows:
            r["file_name"] = f"audio/{r['clip']}.wav"
        write_csv(out / "metadata.csv", clip_rows, ["file_name"] + clip_columns)

    raters_per_clip = Counter(r["n_raters"] for r in clip_rows)
    usable = Counter(r["usable_majority"] for r in clip_rows)
    report += [f"clips: {len(clip_rows)}",
               f"raters per clip: {dict(sorted(raters_per_clip.items()))}",
               (f"usable (majority): {usable.get(1, 0)}, not usable: {usable.get(0, 0)}, "
                f"undecided: {usable.get(None, 0)}")]
    (out / "build_report.txt").write_text("\n".join(report) + "\n")
    print("\n".join(report))


if __name__ == "__main__":
    sys.exit(main())
