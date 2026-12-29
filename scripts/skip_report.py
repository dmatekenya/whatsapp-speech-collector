"""Skipped prompts per contributor and per prompt, for supervisors to follow up.

    uv run python -m scripts.skip_report --since 2027-01-01
    uv run python -m scripts.skip_report --batch sr-c01 --csv data/reports/skips

--since counts prompts sent from that date (UTC); --batch keeps one batch of
participants; test participants are left out unless --include-test. --csv also
writes contributors.csv, prompts.csv and fix_or_retire.csv to a folder.

fix_or_retire lists every prompt retired now, whatever the options, with the
skips that count toward its retirement: everyone's since it was last
reactivated, but never test participants', even with --include-test. Read-only. Participant IDs only, never names or phone numbers.
Thresholds: skipping.monitoring in config/assignment_settings.yaml.
"""

import argparse
import csv
from collections import Counter, defaultdict
from collections.abc import Iterable
from dataclasses import dataclass, field
from datetime import UTC, datetime
from pathlib import Path
from typing import Any

from sqlalchemy import func, select
from sqlalchemy.orm import Session

from src.storage.db import get_sync_sessionmaker
from src.storage.models import Assignment, Participant, Prompt, PromptRetirement
from src.tasks.bank import CONTRIBUTOR
from src.tasks.config import Skipping, get_collection_config
from src.tasks.retirement import retired_prompt_ids

NO_DOMAIN = "no domain"
CATEGORIES = ("prompt_problem", "sensitive", "personal_fit", "other")


# ============
# CONTRIBUTORS
# ============
@dataclass
class Contributor:
    participant_id: str
    offered: int = 0
    skips_per_session: Counter[int] = field(default_factory=Counter)
    reasons: Counter[str] = field(default_factory=Counter)
    skipped_domains: Counter[str] = field(default_factory=Counter)
    offered_domains: Counter[str] = field(default_factory=Counter)

    @property
    def skipped(self) -> int:
        return self.reasons.total()

    @property
    def rate(self) -> float:
        return self.skipped / self.offered if self.offered else 0.0

    def cap_hits(self, skipping: Skipping) -> int:
        return sum(n >= skipping.max_per_session for n in self.skips_per_session.values())

    def flags(self, skipping: Skipping) -> list[str]:
        rules = skipping.monitoring
        flags = []
        if self.offered >= rules.min_offered and self.rate > rules.flag_rate:
            flags.append("skip rate")
        # Shares are of prompts with a domain only.
        skips = self.skipped_domains.total() - self.skipped_domains[NO_DOMAIN]
        offered = self.offered_domains.total() - self.offered_domains[NO_DOMAIN]
        if skips >= rules.domain_min_skips:
            for domain, count in self.skipped_domains.most_common():
                share = count / skips
                if (
                    domain != NO_DOMAIN
                    and share >= rules.domain_min_share
                    and share >= rules.domain_min_ratio * self.offered_domains[domain] / offered
                ):
                    flags.append(f"domain: {domain}")
        return flags


# =======
# PROMPTS
# =======
@dataclass
class SkippedPrompt:
    prompt_id: str
    prompt_type: str
    domain: str
    offered: int = 0
    categories: Counter[str] = field(default_factory=Counter)

    @property
    def speakers(self) -> int:
        return self.categories.total()  # a speaker gets a prompt only once


@dataclass
class Report:
    contributors: list[Contributor]
    prompts: list[SkippedPrompt]
    retired: set[str]
    fix_or_retire: list[dict[str, Any]]


def build_report(
    db: Session, since: datetime | None = None, batch: str | None = None, include_test: bool = False
) -> Report:
    query = (
        select(
            Assignment.participant_id, Assignment.session_id, Assignment.skip_source, Assignment.skip_reason,
            Assignment.skip_category, Prompt.prompt_id, Prompt.prompt_type, Prompt.domain,
        )
        .join(Prompt, Prompt.prompt_id == Assignment.prompt_id)
        .join(Participant, Participant.participant_id == Assignment.participant_id)
        .where(Assignment.sent_at.is_not(None))
    )
    if since is not None:
        query = query.where(Assignment.sent_at >= since)
    if batch is not None:
        query = query.where(Participant.batch == batch)
    if not include_test:
        query = query.where(Participant.is_test.is_(False))

    contributors: dict[str, Contributor] = {}
    prompts: dict[str, SkippedPrompt] = {}
    for row in db.execute(query):
        domain = row.domain or NO_DOMAIN
        person = contributors.setdefault(row.participant_id, Contributor(row.participant_id))
        prompt = prompts.setdefault(row.prompt_id, SkippedPrompt(row.prompt_id, row.prompt_type, domain))
        person.offered += 1
        person.offered_domains[domain] += 1
        prompt.offered += 1
        if row.skip_source == CONTRIBUTOR:
            person.skips_per_session[row.session_id] += 1
            person.reasons[row.skip_reason] += 1
            person.skipped_domains[domain] += 1
            prompt.categories[row.skip_category] += 1
    return Report(
        contributors=sorted(contributors.values(), key=lambda c: (-c.rate, c.participant_id)),
        prompts=sorted((p for p in prompts.values() if p.speakers), key=lambda p: (-p.speakers, p.prompt_id)),
        retired=retired_prompt_ids(db),
        fix_or_retire=_fix_or_retire(db),
    )


def _fix_or_retire(db: Session) -> list[dict[str, Any]]:
    reactivated = dict(
        db.execute(
            select(PromptRetirement.prompt_id, func.max(PromptRetirement.reactivated_at)).group_by(
                PromptRetirement.prompt_id
            )
        ).all()
    )
    reasons: dict[str, Counter[str]] = defaultdict(Counter)
    skips = (
        select(Assignment.prompt_id, Assignment.skip_reason, Assignment.skipped_at)
        .join(Participant, Participant.participant_id == Assignment.participant_id)
        .where(
            Assignment.skip_source == CONTRIBUTOR,
            Assignment.prompt_id.in_(reactivated),
            Participant.is_test.is_(False),  # as in src/tasks/retirement.py
        )
    )
    for prompt_id, reason, skipped_at in db.execute(skips):
        since = reactivated[prompt_id]
        if since is None or skipped_at > since:
            reasons[prompt_id][reason] += 1
    rows = db.execute(
        select(PromptRetirement, Prompt)
        .join(Prompt, Prompt.prompt_id == PromptRetirement.prompt_id)
        .where(PromptRetirement.reactivated_at.is_(None))
        .order_by(PromptRetirement.created_at, PromptRetirement.prompt_id)
    )
    return [
        {
            "prompt_id": prompt.prompt_id,
            "prompt_type": prompt.prompt_type,
            "domain": prompt.domain or NO_DOMAIN,
            "text_or_image": prompt.text or prompt.media_path or "",
            "retired_on": f"{retirement.created_at:%Y-%m-%d}",
            "rule": retirement.rule,
            "skips": reasons[prompt.prompt_id].total(),
            "reasons": _mix(reasons[prompt.prompt_id]),
            "speakers_offered": retirement.offered_speakers,
        }
        for retirement, prompt in rows
    ]


# ======
# OUTPUT
# ======
def _mix(counts: Counter[str]) -> str:
    return "; ".join(f"{name} {n}" for name, n in sorted(counts.items(), key=lambda item: (-item[1], item[0])))


def contributor_rows(report: Report, skipping: Skipping) -> list[dict[str, Any]]:
    return [
        {
            "participant_id": c.participant_id,
            "offered": c.offered,
            "skipped": c.skipped,
            "skip_rate": f"{c.rate:.0%}",
            "cap_hits": c.cap_hits(skipping),
            "reasons": _mix(c.reasons),
            "skips_by_domain": _mix(c.skipped_domains),
            "flags": "; ".join(c.flags(skipping)),
        }
        for c in report.contributors
    ]


def prompt_rows(report: Report) -> list[dict[str, Any]]:
    return [
        {
            "prompt_id": p.prompt_id,
            "prompt_type": p.prompt_type,
            "domain": p.domain,
            **{category: p.categories[category] for category in CATEGORIES},
            "speakers_skipped": p.speakers,
            "speakers_offered": p.offered,
            "retired": "yes" if p.prompt_id in report.retired else "no",
        }
        for p in report.prompts
    ]


CONTRIBUTOR_COLUMNS = (
    "participant_id", "offered", "skipped", "skip_rate", "cap_hits", "reasons", "skips_by_domain", "flags",
)  # fmt: skip
PROMPT_COLUMNS = (
    "prompt_id", "prompt_type", "domain", *CATEGORIES, "speakers_skipped", "speakers_offered", "retired",
)  # fmt: skip
RETIRED_COLUMNS = (
    "prompt_id", "prompt_type", "domain", "text_or_image", "retired_on", "rule", "skips", "reasons",
    "speakers_offered",
)  # fmt: skip


def _print_table(title: str, columns: Iterable[str], rows: list[dict[str, Any]]) -> None:
    print(f"\n{title} ({len(rows)})")
    if not rows:
        print("  none")
        return
    columns = list(columns)
    widths = [max(len(c), *(len(str(row[c])) for row in rows)) for c in columns]
    for cells in (columns, *([str(row[c]) for c in columns] for row in rows)):
        print("  " + "  ".join(cell.ljust(width) for cell, width in zip(cells, widths, strict=True)).rstrip())


def _write_csv(path: Path, columns: Iterable[str], rows: list[dict[str, Any]]) -> None:
    with path.open("w", newline="", encoding="utf-8") as handle:
        writer = csv.DictWriter(handle, fieldnames=list(columns))
        writer.writeheader()
        writer.writerows(rows)


def _date(value: str) -> datetime:
    return datetime.strptime(value, "%Y-%m-%d").replace(tzinfo=UTC)


def main(argv: list[str] | None = None) -> None:
    parser = argparse.ArgumentParser(description=__doc__.splitlines()[0])
    parser.add_argument("--since", type=_date, metavar="YYYY-MM-DD", help="prompts sent from this date (UTC)")
    parser.add_argument("--batch", help="only participants of this batch")
    parser.add_argument("--include-test", action="store_true", help="include test participants (is_test)")
    parser.add_argument("--csv", type=Path, metavar="DIR", help="also write the tables as CSV files here")
    args = parser.parse_args(argv)

    skipping = get_collection_config().skipping
    with get_sync_sessionmaker()() as db:
        report = build_report(db, args.since, args.batch, args.include_test)
    tables = [
        ("Contributors", "contributors.csv", CONTRIBUTOR_COLUMNS, contributor_rows(report, skipping)),
        ("Skipped prompts", "prompts.csv", PROMPT_COLUMNS, prompt_rows(report)),
        ("Fix or retire", "fix_or_retire.csv", RETIRED_COLUMNS, report.fix_or_retire),
    ]
    if args.csv is not None:
        args.csv.mkdir(parents=True, exist_ok=True)
    for title, file_name, columns, rows in tables:
        _print_table(title, columns, rows)
        if args.csv is not None:
            _write_csv(args.csv / file_name, columns, rows)
    if args.csv is not None:
        print(f"\nCSV files written to {args.csv}")


if __name__ == "__main__":
    main()
