"""How much of each speaker's recordings supervisors have reviewed, per task type.

    docker compose exec api python -m scripts.review_coverage
    docker compose exec api python -m scripts.review_coverage --batch sr-c01
    docker compose exec api python -m scripts.review_coverage --out data/exports/review-coverage-2026-12-31.csv

Per participant and task type: eligible (clips a supervisor can be given, reviewed or not),
baseline items, reviewed, accepted, rejected (current decisions, whoever chose the clip), open
flags (clips) and whether the speaker was escalated. Then totals per batch. Main-study
recordings that answer an assignment only, without test participants or cancelled items. --out also writes the
per-participant table as CSV. Read-only. Participant IDs only, never names or phone numbers.
"""

import argparse
import csv
from collections import Counter, defaultdict
from pathlib import Path
from typing import Any

from sqlalchemy import select
from sqlalchemy.orm import Session

from src.qc.review_sampling import main_clips, reviewable_clips
from src.storage.db import get_sync_sessionmaker
from src.storage.models import Participant, ReviewItem
from src.tasks.config import get_collection_config

COUNTS = ("eligible", "baseline", "reviewed", "accepted", "rejected", "open_flags")
COLUMNS = ("participant_id", "batch", "task_type", *COUNTS, "escalated")
BATCH_COLUMNS = ("batch", "speakers", *COUNTS, "escalated")


# ======
# REPORT
# ======
def coverage_rows(db: Session, batch: str | None = None) -> list[dict[str, Any]]:
    """One row per task type for every speaker with a recording."""
    speakers = select(Participant.participant_id, Participant.batch).where(Participant.is_test.is_(False))
    if batch is not None:
        speakers = speakers.where(Participant.batch == batch)
    batches = dict(db.execute(speakers).tuples().all())

    counts: dict[tuple[str, str], Counter[str]] = defaultdict(Counter)
    for clip in db.execute(reviewable_clips()):
        counts[clip.participant_id, clip.task_type]["eligible"] += 1
    for clip in db.execute(main_clips()):
        key = (clip.participant_id, clip.task_type)
        counts[key]["recordings"] += 1  # so speakers with only rejected clips are listed too
        if clip.qc_tier3 is not None:
            counts[key]["reviewed"] += 1
            counts[key]["accepted" if clip.qc_tier3 == "accept" else "rejected"] += 1

    escalated: set[str] = set()
    open_flags: dict[tuple[str, str], set[int]] = defaultdict(set)  # a clip flagged by two rules counts once
    for item in db.scalars(select(ReviewItem).where(ReviewItem.status != "cancelled")):
        key = (item.participant_id, item.task_type)
        if item.reason == "baseline":
            counts[key]["baseline"] += 1
        elif item.reason == "escalation":
            escalated.add(item.participant_id)
        elif item.reason == "flag" and item.status == "open":
            open_flags[key].add(item.recording_id)
    for key, clips in open_flags.items():
        counts[key]["open_flags"] = len(clips)

    task_types = list(get_collection_config().task_types)
    return [
        {
            "participant_id": pid,
            "batch": batches[pid],
            "task_type": task_type,
            **{name: counts[pid, task_type][name] for name in COUNTS},
            "escalated": "yes" if pid in escalated else "no",
        }
        for pid in sorted({pid for pid, _ in list(counts)} & set(batches))
        for task_type in task_types
    ]


def batch_rows(rows: list[dict[str, Any]]) -> list[dict[str, Any]]:
    """Totals per batch; escalated is the number of speakers."""
    totals = []
    for batch in sorted({row["batch"] for row in rows}):
        mine = [row for row in rows if row["batch"] == batch]
        totals.append(
            {
                "batch": batch,
                "speakers": len({row["participant_id"] for row in mine}),
                **{name: sum(row[name] for row in mine) for name in COUNTS},
                "escalated": len({row["participant_id"] for row in mine if row["escalated"] == "yes"}),
            }
        )
    return totals


# ======
# OUTPUT
# ======
def _print_table(title: str, columns: tuple[str, ...], rows: list[dict[str, Any]]) -> None:
    print(f"\n{title}")
    if not rows:
        print("  none")
        return
    widths = [max(len(c), *(len(str(row[c])) for row in rows)) for c in columns]
    for cells in (columns, *([str(row[c]) for c in columns] for row in rows)):
        print("  " + "  ".join(cell.ljust(width) for cell, width in zip(cells, widths, strict=True)).rstrip())


def main(argv: list[str] | None = None) -> None:
    parser = argparse.ArgumentParser(description=__doc__.splitlines()[0])
    parser.add_argument("--batch", help="only participants of this batch")
    parser.add_argument("--out", type=Path, metavar="CSV", help="also write the per-participant table here")
    args = parser.parse_args(argv)

    with get_sync_sessionmaker()() as db:
        rows = coverage_rows(db, args.batch)
    _print_table("Review coverage per participant", COLUMNS, rows)
    _print_table("Totals per batch (escalated: speakers)", BATCH_COLUMNS, batch_rows(rows))
    if args.out is not None:
        args.out.parent.mkdir(parents=True, exist_ok=True)
        with args.out.open("w", newline="", encoding="utf-8") as handle:
            writer = csv.DictWriter(handle, fieldnames=COLUMNS)
            writer.writeheader()
            writer.writerows(rows)
        print(f"\nCSV written to {args.out}")


if __name__ == "__main__":
    main()
