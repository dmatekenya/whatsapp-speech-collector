"""Queue clips for supervisors to review (tier 3) in the table review_items.

On the droplet (inside the api container):

    docker compose exec api python -m scripts.sample_for_review --dry-run
    docker compose exec api python -m scripts.sample_for_review
    docker compose exec api python -m scripts.sample_for_review --participants P0034,P0035
    docker compose exec api python -m scripts.sample_for_review --cancel-rule tier2_level

Runs by itself after every scheduled ASR batch. The rule: a baseline of clips per speaker and
task type from their early clips, clips flagged by tiers 1 and 2, and more clips from speakers
with rejected baseline clips. Settings: config/supervision.yaml.

--dry-run writes nothing. --since DATE (Malawi date) queues only recordings stored on or after
it. --cancel-rule NAME only cancels that rule's open items and stops. Those clips are not
queued again under the same rule; turn a flag rule off first (enabled: false) if new clips
shouldn't be queued either. Prints IDs and counts only.
Exit status: 0 done, 2 config error or unknown rule, 3 another run in progress.
"""

import argparse
import sys
from collections import Counter
from datetime import date

from sqlalchemy import select

from src.logging_config import setup_logging
from src.qc.review_rules import RESERVED_RULES
from src.qc.review_sampling import (
    REASONS,
    ReviewConfigError,
    SamplingLocked,
    SamplingResult,
    cancel_rule,
    load_review_config,
    run_sampling,
)
from src.storage.db import get_sync_sessionmaker
from src.storage.models import Participant, ReviewItem


# =======
# OPTIONS
# =======
def _participants(text: str) -> list[str]:
    return [part.strip().upper() for part in text.split(",") if part.strip()]


def parse_args(argv: list[str] | None) -> argparse.Namespace:
    parser = argparse.ArgumentParser(description=__doc__.splitlines()[0])
    parser.add_argument("--dry-run", action="store_true", help="print what would happen; write nothing")
    parser.add_argument("--participants", type=_participants, default=[], metavar="P0034,P0035")
    parser.add_argument("--since", type=date.fromisoformat, metavar="DATE", help="queue only recordings stored on or after (Malawi date)")
    parser.add_argument("--cancel-rule", metavar="NAME", help="cancel this rule's open items, and do nothing else")
    args = parser.parse_args(argv)
    if args.cancel_rule and (args.participants or args.since):
        parser.error("--cancel-rule cancels all of the rule's open items; it can't be combined with other filters")
    return args


# ======
# OUTPUT
# ======
def render(result: SamplingResult) -> str:
    label = "DRY RUN, nothing written" if result.dry_run else "done"
    lines = [
        f"Review sampling ({label}): run {result.run_id}, seed {result.seed}",
        f"Open items marked reviewed: {result.marked_reviewed}",
        f"New items: {len(result.items)}",
    ]
    counts = Counter((item.reason, item.rule, item.task_type) for item in result.items)
    for (reason, rule, task_type), count in sorted(counts.items(), key=lambda c: (REASONS.index(c[0][0]), c[0])):
        lines.append(f"  {reason:<10}  {rule:<22}  {task_type:<20}  {count}")
    lines.append(f"Speakers escalated: {len(result.escalated)}")
    lines += [f"  {pid}: {rejected} rejected baseline clips" for pid, rejected in sorted(result.escalated.items())]
    lines.append(f"Deferred to the next run by daily_cap: {result.deferred.total()}")
    lines += [f"  {reason:<10}  {result.deferred[reason]}" for reason in REASONS if result.deferred[reason]]
    lines.append(f"Speaker and task type still below baseline: {len(result.shortfalls)}")
    lines += [
        f"  {s.participant_id}  {s.task_type:<20}  has {s.have}; eligible clips not reviewed yet: {s.eligible}"
        for s in result.shortfalls
    ]
    return "\n".join(lines)


# ====
# MAIN
# ====
def main(argv: list[str] | None = None) -> int:
    args = parse_args(argv)
    setup_logging()
    factory = get_sync_sessionmaker()
    try:
        if args.cancel_rule:
            # Not limited to the config: a rule removed from it can still have open items.
            with factory() as db:
                known = set(db.scalars(select(ReviewItem.rule).distinct())) | set(RESERVED_RULES)
            if args.cancel_rule not in known:
                print(f"No items of rule {args.cancel_rule!r}. Rules: {', '.join(sorted(known))}", file=sys.stderr)
                return 2
            count = cancel_rule(factory, args.cancel_rule, args.dry_run)
            print(f"Rule {args.cancel_rule}: {count} open item(s) {'would be ' if args.dry_run else ''}cancelled")
            return 0
        config = load_review_config()
        if args.participants:
            with factory() as db:
                found = set(db.scalars(select(Participant.participant_id).where(Participant.participant_id.in_(args.participants))))
            if unknown := sorted(set(args.participants) - found):
                print(f"Unknown participants: {', '.join(unknown)}", file=sys.stderr)
                return 2
        print(render(run_sampling(factory, config, args.participants, args.since, args.dry_run)))
    except ReviewConfigError as exc:
        print(f"config/supervision.yaml: {exc}", file=sys.stderr)
        return 2
    except SamplingLocked as exc:
        print(f"Not started: {exc}.", file=sys.stderr)
        return 3
    return 0


if __name__ == "__main__":
    sys.exit(main())
