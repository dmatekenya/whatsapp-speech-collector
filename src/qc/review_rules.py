"""Flag rules for tier-3 review: named checks in config/supervision.yaml (flag_rules).

Each rule has a kind, and each kind has an evaluator here: a function that takes the DB
session, the rule's config and the eligible clips, and returns the clips to queue. The rest
of the sampler, the table and the gateway only see reason, rule and priority, so a new check
is one config model and one evaluator with @evaluator("its_kind"), plus a config entry.

The eligible clips are a subquery with these columns: recording_id, participant_id,
task_type, created_at, qc_status, qc_reason, qc_tier2.
"""

import re
from collections.abc import Callable
from dataclasses import dataclass
from typing import Any, Literal

from pydantic import BaseModel, ConfigDict, Field, ValidationError, model_validator
from sqlalchemy import Subquery, select
from sqlalchemy.dialects.postgresql import distinct_on
from sqlalchemy.orm import Session

from src.storage.models import QcResult

# Used by the sampler itself (and "manual" by hand), so no flag rule can have these names.
RESERVED_RULES = ("baseline", "escalation", "manual")
_RULE_NAME = re.compile(r"^[a-z][a-z0-9_]*$")


# ========
# REGISTRY
# ========
class FlagRule(BaseModel):
    """The keys every rule has; a kind adds its own."""

    model_config = ConfigDict(frozen=True, extra="forbid")

    kind: str
    enabled: bool = True
    task_types: Literal["all"] | list[str] = "all"


@dataclass(frozen=True)
class Flagged:
    recording_id: int
    details: dict[str, Any]
    priority: int


Evaluator = Callable[[Session, Any, Subquery], list[Flagged]]
KINDS: dict[str, tuple[type[FlagRule], Evaluator]] = {}


def evaluator(kind: str, config: type[FlagRule]) -> Callable[[Evaluator], Evaluator]:
    def register(function: Evaluator) -> Evaluator:
        KINDS[kind] = (config, function)
        return function

    return register


def problems_in(exc: ValidationError) -> str:
    return "; ".join(
        f"{'.'.join(str(part) for part in error['loc']) or '(whole)'}: {error['msg'].removeprefix('Value error, ')}"
        for error in exc.errors()
    )


def parse_rule(name: str, raw: Any) -> FlagRule:
    """The rule's config, checked by its kind. ValueError says what is wrong (disabled rules too)."""
    if not isinstance(name, str) or not _RULE_NAME.match(name):
        raise ValueError(f"{name!r}: a rule name has only lower-case letters, digits and _")
    if name in RESERVED_RULES:
        raise ValueError(f"{name}: this name is used by the sampler itself")
    kind = raw.get("kind") if isinstance(raw, dict) else None
    if kind not in KINDS:
        raise ValueError(f"{name}: unknown kind {kind!r}; available: {', '.join(sorted(KINDS))}")
    try:
        return KINDS[kind][0].model_validate(raw)
    except ValidationError as exc:
        raise ValueError(f"{name}: {problems_in(exc)}") from None


def evaluate(db: Session, rule: FlagRule, eligible: Subquery) -> list[Flagged]:
    if rule.task_types != "all":
        eligible = select(eligible).where(eligible.c.task_type.in_(rule.task_types)).subquery()
    return KINDS[rule.kind][1](db, rule, eligible)


# =================
# TIER 1: QC_STATUS
# =================
class QcStatusRule(FlagRule):
    # rejected and pending clips are never eligible, so a rule on them would do nothing.
    values: list[Literal["accepted", "needs_review"]] = Field(min_length=1)
    priority: int = Field(ge=1, le=9)


@evaluator("qc_status", QcStatusRule)
def flag_qc_status(db: Session, rule: QcStatusRule, eligible: Subquery) -> list[Flagged]:
    rows = db.execute(
        select(eligible.c.recording_id, eligible.c.qc_reason).where(eligible.c.qc_status.in_(rule.values))
    )
    return [Flagged(row.recording_id, {"qc_reason": row.qc_reason}, rule.priority) for row in rows]


# =============
# TIER 2: LEVEL
# =============
class Tier2LevelRule(FlagRule):
    max_level: int = Field(ge=1, le=4)
    priority_by_level: dict[int, int]

    @model_validator(mode="after")
    def _a_priority_per_level(self) -> "Tier2LevelRule":
        levels = list(range(1, self.max_level + 1))
        missing = [level for level in levels if level not in self.priority_by_level]
        if missing:
            raise ValueError(f"priority_by_level has no priority for level(s) {missing}")
        if any(not 1 <= priority <= 9 for priority in self.priority_by_level.values()):
            raise ValueError("priority_by_level: priorities go from 1 to 9")
        return self


@evaluator("tier2_level", Tier2LevelRule)
def flag_tier2_level(db: Session, rule: Tier2LevelRule, eligible: Subquery) -> list[Flagged]:
    """By the clip's level only. Which metrics set a level is decided in config/qc_tier2.yaml."""
    latest = (
        select(QcResult.recording_id, QcResult.band, QcResult.band_reason, QcResult.thresholds_version)
        .ext(distinct_on(QcResult.recording_id))
        .order_by(QcResult.recording_id, QcResult.created_at.desc(), QcResult.id.desc())
        .subquery()
    )
    rows = db.execute(
        select(eligible.c.recording_id, eligible.c.qc_tier2, latest.c.band, latest.c.band_reason,
               latest.c.thresholds_version)
        .join(latest, latest.c.recording_id == eligible.c.recording_id, isouter=True)
        .where(eligible.c.qc_tier2 <= rule.max_level)
    )  # fmt: skip
    return [
        Flagged(
            row.recording_id,
            {"band": row.band, "band_reason": row.band_reason, "thresholds_version": row.thresholds_version},
            rule.priority_by_level[row.qc_tier2],
        )
        for row in rows
    ]
