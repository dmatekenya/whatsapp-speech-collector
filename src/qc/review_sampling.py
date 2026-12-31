"""Which clips supervisors review (tier 3): config/supervision.yaml and the sampler.

One run (scripts/sample_for_review.py, and after every scheduled ASR batch), in one
transaction under an advisory lock:

1. Open items whose recording has a supervisor decision become "reviewed".
2. Flags: clips picked by the flag rules (src/qc/review_rules.py).
3. Baseline: each speaker's clips are topped up to baseline_per_type per task type, drawn at
   random from their first baseline_from_first eligible clips of that type.
4. Escalation: more clips from speakers with too many rejected baseline clips, once each.

daily_cap limits a run's new items, in that order. Nothing is ever queued twice under the
same rule, and items are never deleted.

Logs and prints recording and participant IDs and counts only: never names or numbers.
"""

import hashlib
import logging
import random
from collections import Counter, defaultdict
from collections.abc import Iterable
from dataclasses import dataclass, field
from datetime import UTC, date, datetime
from pathlib import Path
from typing import Any
from zoneinfo import ZoneInfo

import yaml
from pydantic import (
    BaseModel,
    ConfigDict,
    Field,
    ValidationError,
    field_validator,
    model_validator,
)
from sqlalchemy import Select, exists, func, select, text, update
from sqlalchemy.orm import Session, sessionmaker

from src.config import PROJECT_ROOT
from src.qc.review_rules import FlagRule, evaluate, parse_rule, problems_in
from src.storage.models import (
    Assignment,
    Participant,
    QcHumanReview,
    ReviewItem,
    main_recordings,
)
from src.tasks.config import get_collection_config

logger = logging.getLogger(__name__)

DEFAULT_PATH = PROJECT_ROOT / "config" / "supervision.yaml"
LOCK_KEY = "review_sampling"
LOCAL_TZ = ZoneInfo("Africa/Blantyre")  # run dates and --since are Malawi dates, as in the ASR batch
# Between the flags' 1 (top of the queue) and anything less urgent: the baseline has to be
# reviewed while the speaker is still recording.
BASELINE_PRIORITY = 2
ESCALATION_PRIORITY = 2
REASONS = ("flag", "baseline", "escalation")  # in the order daily_cap serves them


# ======
# CONFIG
# ======
class ReviewConfigError(ValueError):
    """config/supervision.yaml is missing something or has a wrong value."""


class _Model(BaseModel):
    model_config = ConfigDict(frozen=True, extra="forbid")


class Escalation(_Model):
    min_baseline_reviewed: int = Field(ge=1)
    reject_threshold: int = Field(ge=1)
    extra_per_type: int = Field(ge=0)  # 0: no escalation


class ReviewSampling(_Model):
    baseline_per_type: int = Field(ge=0)  # 0: no baseline
    baseline_from_first: int = Field(ge=1)
    task_types: list[str]
    flag_rules: dict[str, FlagRule]
    escalation: Escalation
    daily_cap: int = Field(ge=0)  # 0: paused
    seed: int

    @field_validator("flag_rules", mode="before")
    @classmethod
    def _rules(cls, value: Any) -> dict[str, FlagRule]:
        rules, problems = {}, []
        for name, raw in (value or {}).items():
            try:
                rules[name] = parse_rule(name, raw)
            except ValueError as exc:
                problems.append(str(exc))
        if problems:
            raise ValueError("; ".join(problems))
        return rules

    @model_validator(mode="after")
    def _consistent(self) -> "ReviewSampling":
        known = set(get_collection_config().task_types)
        if set(self.task_types) != known or len(self.task_types) != len(known):
            raise ValueError(f"task_types must be the task types of assignment_settings.yaml: {sorted(known)}")
        for name, rule in self.flag_rules.items():
            if rule.task_types != "all" and (wrong := sorted(set(rule.task_types) - known)):
                raise ValueError(f"flag_rules.{name}: {wrong} not in task_types {sorted(known)}")
        if self.baseline_per_type > self.baseline_from_first:
            raise ValueError("baseline_per_type is above baseline_from_first, so it could never be reached")
        baseline = self.baseline_per_type * len(known)
        if baseline and self.escalation.min_baseline_reviewed > baseline:
            raise ValueError(f"escalation.min_baseline_reviewed is above the whole baseline ({baseline} clips)")
        extra = self.escalation.extra_per_type * len(known)
        if self.daily_cap and extra > self.daily_cap:
            # A speaker is escalated once, with all their extra clips in the same run.
            raise ValueError(f"daily_cap is below one speaker's escalation ({extra} clips)")
        return self


class _File(_Model):
    review_sampling: ReviewSampling


def load_review_config(path: Path = DEFAULT_PATH) -> ReviewSampling:
    """Read and check the file (read again on every run, so an edit needs no restart)."""
    try:
        return _File.model_validate(yaml.safe_load(path.read_text(encoding="utf-8")) or {}).review_sampling
    except FileNotFoundError:
        raise ReviewConfigError(f"{path} not found") from None
    except yaml.YAMLError as exc:
        raise ReviewConfigError(f"{path.name} is not valid YAML: {exc}") from None
    except ValidationError as exc:
        raise ReviewConfigError(f"{path.name}: {problems_in(exc)}") from None


# =====
# CLIPS
# =====
def main_clips() -> Select:
    """Every main-study recording of a real (not test) participant that answers an assignment,
    with the assignment's task type. Voice notes sent outside a session have no assignment: they
    never count toward targets and are never exported, so they aren't reviewed either."""
    clips = main_recordings.c
    return (
        select(
            clips.id.label("recording_id"), clips.participant_id, clips.created_at,
            clips.qc_status, clips.qc_reason, clips.qc_tier2, clips.qc_tier3,
            Assignment.prompt_type.label("task_type"),
        )
        .join(Participant, Participant.participant_id == clips.participant_id)
        .join(Assignment, Assignment.id == clips.assignment_id)
        .where(Participant.is_test.is_(False))
    )  # fmt: skip


def reviewable_clips() -> Select:
    """The clips a supervisor can be given, decided or not: stored, not a duplicate, and past the
    arrival checks. pending is left out too: the bot is still checking the clip and may reject it."""
    clips = main_recordings.c
    return main_clips().where(
        clips.status == "stored",
        clips.wav_path.is_not(None),
        clips.duplicate_of_recording_id.is_(None),
        clips.qc_status.not_in(("rejected", "pending")),
    )


def _start_of(day: date) -> datetime:
    return datetime(day.year, day.month, day.day, tzinfo=LOCAL_TZ)


# ========
# PLANNING
# ========
@dataclass(frozen=True)
class NewItem:
    recording_id: int
    participant_id: str
    task_type: str
    reason: str
    rule: str
    priority: int
    details: dict[str, Any]


@dataclass(frozen=True)
class Shortfall:
    """A speaker's task type still below its baseline after the run."""

    participant_id: str
    task_type: str
    have: int
    eligible: int


@dataclass
class SamplingResult:
    run_id: str
    seed: int
    dry_run: bool = False
    marked_reviewed: int = 0
    items: list[NewItem] = field(default_factory=list)
    shortfalls: list[Shortfall] = field(default_factory=list)
    escalated: dict[str, int] = field(default_factory=dict)  # participant ID -> rejected baseline clips
    deferred: Counter[str] = field(default_factory=Counter)  # by reason


def pick(candidates: list[int], count: int, seed: int, day: date, participant_id: str, task_type: str) -> list[int]:
    """count recording IDs at random; the same arguments always give the same ones."""
    digest = hashlib.sha256(f"{seed}|{day.isoformat()}|{participant_id}|{task_type}".encode()).digest()
    return random.Random(int.from_bytes(digest[:8])).sample(candidates, min(count, len(candidates)))


class _Planner:
    """Works out one run's new items, reading only."""

    def __init__(
        self, db: Session, config: ReviewSampling, result: SamplingResult, day: date,
        participants: tuple[str, ...], since: date | None,
    ) -> None:  # fmt: skip
        self.db, self.config, self.result, self.day = db, config, result, day
        self.participants, self.since = participants, since
        self.randomness = {"seed": config.seed, "run_date": day.isoformat(), "run_id": result.run_id}

        self.clips = self._rows(reviewable_clips())
        self.by_id = {clip.recording_id: clip for clip in self.clips}
        # Every reviewable clip by speaker and task type, oldest first: the baseline's "first N"
        # doesn't move on as clips are reviewed or queued.
        self.in_order: dict[tuple[str, str], list[Any]] = defaultdict(list)
        for clip in sorted(self.clips, key=lambda c: (c.created_at, c.recording_id)):
            self.in_order[clip.participant_id, clip.task_type].append(clip)
        self.speakers = sorted({clip.participant_id for clip in self.clips})

        self.stored = db.execute(
            select(ReviewItem.recording_id, ReviewItem.participant_id, ReviewItem.task_type, ReviewItem.reason,
                   ReviewItem.rule, ReviewItem.status)
        ).all()  # fmt: skip
        self.queued = {item.recording_id for item in self.stored}  # under any rule, cancelled too
        self.decided = {
            row.recording_id: row for row in self._rows(main_clips().where(main_recordings.c.qc_tier3.is_not(None)))
        }

    def _rows(self, query: Select) -> list[Any]:
        if self.participants:
            query = query.where(main_recordings.c.participant_id.in_(self.participants))
        return list(self.db.execute(query))

    def _can_queue(self, clip: Any) -> bool:
        """Eligible, inside --since, and not queued yet."""
        return (
            clip.qc_tier3 is None
            and clip.recording_id not in self.queued
            and (self.since is None or clip.created_at >= _start_of(self.since))
        )

    @property
    def _room(self) -> int:
        return self.config.daily_cap - len(self.result.items)

    def _add(self, items: list[NewItem]) -> None:
        """As many as daily_cap still allows; the rest wait for the next run."""
        room = self._room
        self.result.items += items[:room]
        self.queued |= {item.recording_id for item in items}  # deferred ones too: they are spoken for
        for item in items[room:]:
            self.result.deferred[item.reason] += 1

    def flags(self) -> None:
        eligible = reviewable_clips().where(main_recordings.c.qc_tier3.is_(None))
        if self.participants:
            eligible = eligible.where(main_recordings.c.participant_id.in_(self.participants))
        if self.since:
            eligible = eligible.where(main_recordings.c.created_at >= _start_of(self.since))
        subquery = eligible.subquery()
        known = {(item.recording_id, item.rule) for item in self.stored}
        items = []
        for name, rule in self.config.flag_rules.items():
            if not rule.enabled:
                continue
            for flagged in evaluate(self.db, rule, subquery):
                clip = self.by_id.get(flagged.recording_id)
                if clip is None or (flagged.recording_id, name) in known:
                    continue
                items.append(
                    NewItem(clip.recording_id, clip.participant_id, clip.task_type, "flag", name,
                            flagged.priority, flagged.details)
                )  # fmt: skip
        self._add(sorted(items, key=lambda i: (i.priority, i.recording_id, i.rule)))

    def baseline(self) -> None:
        target = self.config.baseline_per_type
        # Distinct clips per speaker and type: baseline items, and anything already decided.
        have: dict[tuple[str, str], set[int]] = defaultdict(set)
        for item in self.stored:
            if item.reason == "baseline" and item.status != "cancelled":
                have[item.participant_id, item.task_type].add(item.recording_id)
        for row in self.decided.values():
            have[row.participant_id, row.task_type].add(row.recording_id)

        for participant_id in self.speakers:
            for task_type in self.config.task_types:
                key = (participant_id, task_type)
                window = self.in_order[key][: self.config.baseline_from_first]
                candidates = [clip.recording_id for clip in window if self._can_queue(clip)]
                chosen = pick(candidates, max(target - len(have[key]), 0), self.config.seed, self.day, *key)
                before = len(self.result.items)
                self._add(
                    [NewItem(rid, *key, "baseline", "baseline", BASELINE_PRIORITY, self.randomness) for rid in chosen]
                )
                now_have = len(have[key]) + len(self.result.items) - before
                if now_have < target:
                    eligible = sum(clip.qc_tier3 is None for clip in self.in_order[key])
                    self.result.shortfalls.append(Shortfall(*key, now_have, eligible))

    def escalation(self) -> None:
        rules = self.config.escalation
        done = {item.participant_id for item in self.stored if item.reason == "escalation"}
        decisions: dict[str, list[str]] = defaultdict(list)
        for item in self.stored:
            if item.reason == "baseline" and item.recording_id in self.decided:
                decisions[item.participant_id].append(self.decided[item.recording_id].qc_tier3)
        for participant_id in sorted(set(decisions) - done):
            reviewed, rejected = len(decisions[participant_id]), decisions[participant_id].count("reject")
            if reviewed < rules.min_baseline_reviewed or rejected < rules.reject_threshold:
                continue
            details = {"rejected": rejected, "reviewed": reviewed, **self.randomness}
            items = []
            for task_type in self.config.task_types:
                key = (participant_id, task_type)
                candidates = [clip.recording_id for clip in self.in_order[key] if self._can_queue(clip)]
                items += [
                    NewItem(rid, *key, "escalation", "escalation", ESCALATION_PRIORITY, details)
                    for rid in pick(candidates, rules.extra_per_type, self.config.seed, self.day, *key)
                ]
            if len(items) > self._room:
                # All or nothing: it happens once per speaker, so a part would never be completed.
                self.result.deferred["escalation"] += len(items)
            elif items:
                self._add(items)
                self.result.escalated[participant_id] = rejected


# =======
# RUNNING
# =======
class SamplingLocked(RuntimeError):
    """Another sampling run holds the lock."""


def _lock(db: Session) -> None:
    """One run at a time, across containers; released when the transaction ends."""
    if not db.scalar(text("SELECT pg_try_advisory_xact_lock(hashtextextended(:key, 0))"), {"key": LOCK_KEY}):
        raise SamplingLocked("another review-sampling run is in progress; try again when it has finished")


def _open_and_decided() -> Any:
    return (ReviewItem.status == "open") & exists().where(QcHumanReview.recording_id == ReviewItem.recording_id)


def run_sampling(
    session_factory: sessionmaker[Session],
    config: ReviewSampling,
    participants: Iterable[str] = (),
    since: date | None = None,
    dry_run: bool = False,
    now: datetime | None = None,
) -> SamplingResult:
    """One run, in one transaction. A dry run works everything out and writes nothing.
    since limits what can be queued; the baseline's first clips are still counted from the
    speaker's very first one."""
    now = now or datetime.now(UTC)
    result = SamplingResult(run_id=f"{now.astimezone(UTC):%Y%m%dT%H%M%SZ}", seed=config.seed, dry_run=dry_run)
    with session_factory() as db:
        if dry_run:
            result.marked_reviewed = db.scalar(select(func.count()).select_from(ReviewItem).where(_open_and_decided()))
        else:
            _lock(db)
            result.marked_reviewed = db.execute(
                update(ReviewItem).where(_open_and_decided()).values(status="reviewed", updated_at=func.now())
                .execution_options(synchronize_session=False)
            ).rowcount  # fmt: skip
        planner = _Planner(db, config, result, now.astimezone(LOCAL_TZ).date(), tuple(participants), since)
        planner.flags()
        planner.baseline()
        planner.escalation()
        if not dry_run:
            db.add_all(ReviewItem(**vars(item), run_id=result.run_id, status="open") for item in result.items)
            db.commit()
    counts = Counter(item.reason for item in result.items)
    logger.info(
        "Review sampling run %s%s: %s marked reviewed; new items: %s; deferred by daily_cap: %s",
        result.run_id, " DRY RUN" if dry_run else "", result.marked_reviewed,
        ", ".join(f"{reason} {counts[reason]}" for reason in REASONS), result.deferred.total(),
    )  # fmt: skip
    return result


def cancel_rule(session_factory: sessionmaker[Session], rule: str, dry_run: bool = False) -> int:
    """Set the rule's open items to cancelled; how many. The clips aren't queued again under it."""
    mine = (ReviewItem.rule == rule) & (ReviewItem.status == "open")
    with session_factory() as db:
        if dry_run:
            return db.scalar(select(func.count()).select_from(ReviewItem).where(mine))
        _lock(db)
        count = db.execute(update(ReviewItem).where(mine).values(status="cancelled", updated_at=func.now())).rowcount
        db.commit()
    logger.info("Review sampling: %s open item(s) of rule %s cancelled", count, rule)
    return count


def sample_after_batch(session_factory: sessionmaker[Session]) -> SamplingResult | None:
    """For the scheduled ASR batch: whatever goes wrong here is logged and never fails the batch."""
    try:
        return run_sampling(session_factory, load_review_config())
    except (ReviewConfigError, SamplingLocked) as exc:
        logger.error("Review sampling did not run: %s", exc)
    except Exception as exc:  # noqa: BLE001 - the transcripts are stored; the next run catches up
        logger.error("Review sampling failed (%s); nothing was queued. The ASR batch is not affected", type(exc).__name__)
    return None
