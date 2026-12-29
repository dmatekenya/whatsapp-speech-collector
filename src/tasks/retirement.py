"""Retiring prompts that many speakers skip, and bringing them back.

A prompt is retired while it has a prompt_retirements row without
reactivated_at. Only skips by contributors count, never automatic ones after
the retake limit, and nothing by test participants. Reactivating restarts the count: earlier skips no longer
matter. Functions never commit; the caller owns the transaction.
"""

import logging
from datetime import datetime

from sqlalchemy import func, or_, select
from sqlalchemy.orm import Session

from src.storage.models import Assignment, Participant, Prompt, PromptRetirement
from src.tasks.bank import CONTRIBUTOR, utcnow
from src.tasks.config import PERSONAL_FIT, CollectionConfig, get_collection_config

logger = logging.getLogger(__name__)


class NotRetiredError(ValueError):
    """The prompt isn't retired, so there is nothing to reactivate."""


def _open_retirement(prompt_id: str):  # noqa: ANN202 - a select statement
    return select(PromptRetirement).where(
        PromptRetirement.prompt_id == prompt_id, PromptRetirement.reactivated_at.is_(None)
    )


def retired_prompt_ids(db: Session) -> set[str]:
    return set(db.scalars(select(PromptRetirement.prompt_id).where(PromptRetirement.reactivated_at.is_(None))))


def retire_if_skipped_enough(
    db: Session, prompt_id: str, now: datetime | None = None, config: CollectionConfig | None = None
) -> PromptRetirement | None:
    """Apply the rules in config skipping.retirement after a contributor skip.

    An inactive prompt can be retired too, so that a later prompt sync leaves
    it alone.
    """
    rules = (config or get_collection_config()).skipping.retirement
    # Locked so that simultaneous skips by two speakers are counted one after the other.
    prompt = db.scalar(select(Prompt).where(Prompt.prompt_id == prompt_id).with_for_update())
    if prompt is None or db.scalar(_open_retirement(prompt_id)) is not None:
        return None
    since = db.scalar(
        select(func.max(PromptRetirement.reactivated_at)).where(PromptRetirement.prompt_id == prompt_id)
    )
    # A participant never gets a prompt twice, so assignments are distinct speakers.
    skipped = Assignment.skip_source == CONTRIBUTOR
    sent = Assignment.sent_at.is_not(None)
    if since is not None:
        skipped = skipped & (Assignment.skipped_at > since)
        sent = sent & or_(Assignment.sent_at > since, Assignment.skipped_at > since)
    skips, personal_fit, offered = db.execute(
        select(
            func.count().filter(skipped, Assignment.skip_category != PERSONAL_FIT),
            func.count().filter(skipped, Assignment.skip_category == PERSONAL_FIT),
            func.count().filter(sent),
        )
        .join(Participant, Participant.participant_id == Assignment.participant_id)
        .where(Assignment.prompt_id == prompt_id, Participant.is_test.is_(False))
    ).one()
    if skips >= rules.min_speakers:
        rule = "skips"
    elif skips + personal_fit >= max(rules.min_speakers, rules.all_reasons_min_share * offered):
        rule = "all_reasons"
    else:
        return None
    retirement = PromptRetirement(
        prompt_id=prompt_id,
        rule=rule,
        skip_speakers=skips,
        personal_fit_speakers=personal_fit,
        offered_speakers=offered,
        created_at=now or utcnow(),
    )
    prompt.active = False
    db.add(retirement)
    db.flush()
    logger.info("Prompt %s retired (rule: %s)", prompt_id, rule)
    return retirement


def reactivate_prompt(db: Session, prompt_id: str, note: str, now: datetime | None = None) -> PromptRetirement:
    """Make a retired prompt active again and close its retirement; the count starts again."""
    if not note.strip():
        raise ValueError("a note is required")
    prompt = db.scalar(select(Prompt).where(Prompt.prompt_id == prompt_id).with_for_update())
    if prompt is None:
        raise LookupError(f"Prompt {prompt_id} not found")
    retirement = db.scalar(_open_retirement(prompt_id))
    if retirement is None:
        raise NotRetiredError(f"Prompt {prompt_id} isn't retired")
    prompt.active = True
    retirement.reactivated_at = now or utcnow()
    retirement.note = note.strip()
    db.flush()
    logger.info("Prompt %s reactivated", prompt_id)
    return retirement
