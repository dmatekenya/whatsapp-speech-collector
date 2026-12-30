"""The conversation engine: what the bot says in reply to each inbound message.

respond(message_sid) runs inside process_inbound, after the audio has been
stored. Per turn, in one transaction: take an advisory lock on the sender
(so one participant's messages are handled one at a time), read the state,
decide, write the new state and the reply's outbound_messages rows, commit.
The send_outbound job then sends them. Re-running a turn whose reply exists
just returns that reply's pending rows, so a retried job never replies twice.

Tier 1 ends in the turn: the turn's clip leaves it accepted, needs_review or
rejected (finish_arrival_checks), so a clip still 'pending' is one whose turn
never finished.

Skipping: a Skip button (Meta) or keyword opens a list of reasons, and a reason
skips the prompt. Button and row IDs are skip:<assignment>[:<reason or back>],
so taps on old messages are recognised. Without buttons (Twilio) the list is
numbered; while it is open its options are kept in context["skip_menu"].

Language: with several languages available, a participant who hasn't chosen is
asked before their welcome, and LANGUAGE asks again. The question is open while
context["language_question"] is set; it isn't a state of its own, so the
conversation goes on where it was. Button IDs are lang:<code>.

States: idle | awaiting_ready | in_session | awaiting_continue | awaiting_stop_confirm.

After a gap longer than fresh_start_after_hours since the participant's previous
message, a non-idle conversation starts afresh: the open session is paused,
its unanswered prompts expire, and the message gets the welcome-back offer.
Each reply row keeps the state before and after its turn, so the send job can
put the conversation back if the reply is never delivered (see outbound.py).
"""

import copy
import logging
from dataclasses import dataclass
from datetime import UTC, datetime, timedelta
from functools import cached_property, reduce
from typing import Any

from sqlalchemy import func, select, update
from sqlalchemy.dialects.postgresql import insert
from sqlalchemy.orm import Session
from sqlalchemy.orm.attributes import flag_modified

from src.channels.base import META
from src.channels.base import InboundMessage as ChannelMessage
from src.channels.factory import get_channel
from src.config import get_settings
from src.conversation.locks import lock_conversation
from src.conversation.states import (  # noqa: F401 - STATES is re-exported
    AWAITING_CONTINUE,
    AWAITING_READY,
    AWAITING_STOP_CONFIRM,
    IDLE,
    IN_SESSION,
    INITIAL_STATE,
    STATES,
    initial_context,
)
from src.conversation.messages import (
    Catalog,
    Rendered,
    get_catalog,
    language_question,
    normalize_reply,
    skip_option_key,
)
from src.conversation.outbound import PromptPart, Reply, emit
from src.logging_config import mask_phone
from src.registry.enrollments import MAIN, active_enrollment, pause_main_session, received_enrollment
from src.storage.audio import apply_audio_origin, apply_length_flag
from src.storage.db import get_sync_sessionmaker
from src.storage.duplicates import EXPERIMENT_DUPLICATE
from src.studies.qc_calibration import flow as calibration
from src.storage.models import (
    Assignment,
    ConversationState,
    Enrollment,
    InboundMessage,
    OutboundMessage,
    Participant,
    Recording,
    TaskSession,
)
from src.tasks.bank import (
    ANSWERABLE_STATUSES,
    CONTRIBUTOR,
    assign_next_prompt,
    choose_task_type,
    contributor_skips,
    end_session,
    expire_stale_assignments,
    find_open_assignment,
    find_replied_assignment,
    get_active_session,
    handle_response,
    enrollment_limits,
    minutes_recorded,
    record_failed_attempt,
    skip_assignment,
    skip_by_contributor,
    start_session,
)
from src.tasks.config import SKIP_BACK, CollectionConfig, get_collection_config
from src.tasks.retirement import retire_if_skipped_enough

logger = logging.getLogger(__name__)

UNREGISTERED_REPLY_EVERY = timedelta(hours=24)
# Shorter than this, a voice note is treated as empty.
EMPTY_AUDIO_SECONDS = 0.5
# Catalog problem -> recordings.qc_reason for clips rejected as failed attempts.
FAILED_ATTEMPT_REASONS = {
    "empty_audio": "empty",
    "too_short": "too_short",
    "too_long": "too_long",
    "no_speech": "no_speech",
}
SKIP_ID = "skip"
LANGUAGE_ID = "lang"
_MEDIA_PROBLEMS = {"image": "image", "video": "video", "document": "document", "other": "other"}


# =======
# HELPERS
# =======
def _kind(message: InboundMessage, inbound: ChannelMessage) -> str:
    """text | audio | image | video | document | other."""
    if message.message_type in ("text", "audio"):
        return message.message_type
    content_type = inbound.media_content_type or ""
    for prefix, kind in (("image/", "image"), ("video/", "video"), ("application/", "document"), ("text/", "document")):
        if content_type.startswith(prefix):
            return kind
    return "other"


def _first_name(participant: Participant) -> str:
    return (participant.name or "").split()[0] if participant.name else "there"


def _minutes(value: float) -> str:
    return f"{value:.1f}"


def finish_arrival_checks(recording: Recording | None) -> None:
    """End tier 1 for this turn's clip, on every path: a duplicate is rejected (unless already
    rejected for another reason); a clip still pending passed the arrival checks, so it is
    accepted. needs_review and rejected are left as they are. After this only a clip whose
    turn never finished (the engine failed; the job is retried) is still pending."""
    if recording is None or recording.status != "stored":
        return
    if recording.duplicate_of_recording_id is not None and recording.qc_status != "rejected":
        recording.qc_status, recording.qc_reason = "rejected", "duplicate"
    elif recording.qc_status == "pending":
        recording.qc_status, recording.qc_reason = "accepted", None


def length_text(seconds: float, catalog: Catalog) -> str:
    """A clip limit as participants read it: "45 seconds", "1 minute", "2 minutes"."""
    if seconds >= 60 and seconds % 60 == 0:
        minutes = int(seconds // 60)
        return catalog.text("durations.minute" if minutes == 1 else "durations.minutes", n=minutes)
    return catalog.text("durations.seconds", n=f"{seconds:g}")


def chosen_language(participant: Participant, config: CollectionConfig) -> str | None:
    """The language they chose, if it is still available."""
    return participant.bot_language if participant.bot_language in config.language.available else None


@dataclass
class Turn:
    db: Session
    message: InboundMessage
    participant: Participant
    state: ConversationState
    recording: Recording | None
    now: datetime
    # When the participant's previous message (any channel) arrived; None if this is their first.
    previous_inbound_at: datetime | None = None

    @cached_property
    def inbound(self) -> ChannelMessage:
        """The stored message, parsed by the adapter of the channel it arrived on."""
        return get_channel(self.message.channel).parse_inbound(self.message.raw_payload or {})

    @property
    def body(self) -> str:
        return self.inbound.text or ""

    @property
    def replied_to(self) -> str | None:
        """The provider message ID of the message this swipe-replies to."""
        return self.inbound.replied_to_message_id

    @property
    def channel(self) -> str:
        return self.message.channel

    @property
    def context(self) -> dict[str, Any]:
        return self.state.context


# ======
# ENGINE
# ======
class Engine:
    def __init__(
        self,
        db: Session,
        catalog: Catalog,
        config: CollectionConfig,
        now: datetime,
        catalogs: dict[str, Catalog] | None = None,
    ) -> None:
        """catalog: the participant's language. catalogs: every available one, by code."""
        self.db = db
        self.catalog = catalog
        self.catalogs = catalogs or {config.language.default: catalog}
        self.config = config
        self.now = now

    # =========
    # RENDERING
    # =========

    def r(self, key: str, **values: Any) -> Rendered:
        return self.catalog.render(key, **values)

    def matches(self, category: str, text: str) -> bool:
        """Keywords of every available language work, whatever the participant chose."""
        return any(catalog.matches(category, text) for catalog in self.catalogs.values())

    def _values(self, participant: Participant, **extra: Any) -> dict[str, Any]:
        targets = self.config.targets_for(participant.attributes)
        done = minutes_recorded(self.db, participant.participant_id)
        types = self.config.task_types
        values: dict[str, Any] = {
            "first_name": _first_name(participant),
            "total_done": _minutes(sum(done.values())),
            # Always the sum of the per-type targets.
            "total_target": _minutes(self.config.total(targets)),
            "session_size": self.config.session_size,
            "min_seconds": f"{self.config.clip_limits.min_seconds:g}",
            **self._length_values(None),
            "support_contact": get_settings().support_contact,
        }
        for task_type in types:
            values[f"{task_type}_done"] = _minutes(done.get(task_type, 0.0))
            values[f"{task_type}_target"] = _minutes(targets.get(task_type, 0.0))
        values.update(extra)
        return values

    def _length_values(self, task_type: str | None, origin: str | None = None) -> dict[str, str]:
        """max_length: the limit for this task type and origin; max_length_older: for an
        older voice note or audio file (forwarded / uploaded) in this task type."""
        limits = self.config.clip_limits
        return {
            "max_length": length_text(limits.max_seconds(task_type, origin), self.catalog),
            "max_length_older": length_text(limits.max_seconds(task_type, "forwarded"), self.catalog),
        }

    def task_name(self, task_type: str) -> str:
        """Lowercase, for use mid-sentence ("Next up: *reading sentences*")."""
        return self.catalog.text(f"task_names.{task_type}")

    def task_label(self, task_type: str) -> str:
        """Capitalised, for lists ("Reading sentences")."""
        return self.catalog.text(f"task_labels.{task_type}")

    def _progress(self, participant: Participant) -> Rendered:
        """The summary line, then one progress.line per task type (types with
        nothing to record and nothing recorded are left out)."""
        done = minutes_recorded(self.db, participant.participant_id)
        if sum(done.values()) <= 0:
            return self.r("progress.none_yet")
        values = self._values(participant)
        targets = self.config.targets_for(participant.attributes)
        header = self.r("progress.summary", **values)
        lines = [
            self.r(
                "progress.line",
                label=self.task_label(t),
                done=values[f"{t}_done"],
                target=values[f"{t}_target"],
            ).text
            for t in self.config.task_types
            if targets.get(t, 0.0) > 0 or done.get(t, 0.0) > 0
        ]
        return Rendered(header.key, header.variant, "\n".join([header.text, *lines]))

    def _unmet_types(self, participant: Participant) -> list[str]:
        targets = self.config.targets_for(participant.attributes)
        done = minutes_recorded(self.db, participant.participant_id)
        return [t for t in self.config.task_types if done.get(t, 0.0) < targets.get(t, 0.0)]

    def _nothing_to_offer(self, participant: Participant) -> Rendered:
        unmet = self._unmet_types(participant)
        if not unmet:
            return self.r("progress.target_reached", **self._values(participant))
        names = reduce(lambda a, b: self.catalog.text("task_names_join", a=a, b=b), map(self.task_name, unmet))
        return self.r("no_prompts_left", task_name=names)

    def _instructions(self, turn: Turn, task_type: str | None, force: bool = False) -> list[Rendered]:
        """Tips not yet seen (or all of them when force), marking them seen."""
        seen = dict(turn.context.get("instructions_seen") or {})
        parts = []
        for key in ("general", task_type):
            if key and (force or not seen.get(key)):
                lengths = self._length_values(task_type) if key == task_type else {}
                parts.append(self.r(f"instructions.{key}", **self._values(turn.participant, **lengths)))
                seen[key] = True
        if parts:
            parts.append(self.r("instructions.reminder"))
        turn.context["instructions_seen"] = seen
        return parts

    def _prompt(self, turn: Turn, assignment: Assignment) -> PromptPart:
        task_session = self.db.get(TaskSession, assignment.session_id)
        size = task_session.size if task_session else self.config.session_size
        if not self.config.is_prompted(assignment.prompt_type):
            # free_speech: an invitation to talk (variants suggest topics).
            rendered = self.r(f"prompt.{assignment.prompt_type}", n=assignment.position, session_size=size)
            return PromptPart(assignment, rendered)
        if assignment.prompt_type == "image":
            rendered = self.r("prompt.image_caption", n=assignment.position, session_size=size)
            part = PromptPart(assignment, rendered, media_prompt_id=assignment.prompt_id)
        else:
            rendered = self.r(
                f"prompt.{assignment.prompt_type}",
                n=assignment.position,
                session_size=size,
                text=assignment.prompt_text_snapshot or "",
            )
            part = PromptPart(assignment, rendered)
        if turn.channel == META and self._can_skip(assignment):
            button = {"id": f"{SKIP_ID}:{assignment.id}", "title": self.catalog.text("skip.button")}
            part.skip_button = {"type": "button", "action": {"buttons": [{"type": "reply", "reply": button}]}}
            if part.media_prompt_id is not None and self.config.skipping.image_button == "separate":
                part.skip_message = self.r("skip.picture_ask")
        return part

    def _can_skip(self, assignment: Assignment) -> bool:
        skipping = self.config.skipping
        return (
            skipping.allows(assignment.prompt_type)
            and contributor_skips(self.db, assignment.session_id) < skipping.max_per_session
        )

    # =====
    # STATE
    # =====

    def _set(self, turn: Turn, state: str, **context: Any) -> None:
        turn.state.state = state
        turn.context.update(context)

    def _commit_context(self, turn: Turn) -> None:
        # context is edited in place, which SQLAlchemy doesn't see on its own.
        flag_modified(turn.state, "context")

    # ===========
    # FRESH START
    # ===========

    def _after_a_gap(self, turn: Turn) -> bool:
        if turn.previous_inbound_at is None:
            return False
        received = turn.message.received_at or self.now
        return received - turn.previous_inbound_at > timedelta(hours=self.config.fresh_start_hours)

    def _swiped_onto_open_prompt(self, turn: Turn, kind: str) -> bool:
        """A voice note swipe-replying to a prompt that hasn't expired: answered as usual."""
        if kind != "audio" or not turn.replied_to:
            return False
        assignment = find_replied_assignment(self.db, turn.participant.participant_id, turn.replied_to, turn.channel)
        return (
            assignment is not None
            and assignment.status in ANSWERABLE_STATUSES
            and assignment.status != "expired"
            and assignment.expires_at is not None
            and assignment.expires_at > self.now
        )

    def fresh_start(self, turn: Turn) -> None:
        """Pause the open session, expire its unanswered prompts, back to idle."""
        participant_id = turn.participant.participant_id
        active = get_active_session(self.db, participant_id)
        if active is not None:
            self.db.execute(
                update(Assignment)
                .where(Assignment.session_id == active.id, Assignment.status == "sent")
                .values(status="expired")
                .execution_options(synchronize_session="fetch")
            )
            end_session(self.db, active.id, "paused", self.now)
        logger.info(
            "Fresh start for %s after %.1f h without messages (was %s)",
            participant_id,
            ((turn.message.received_at or self.now) - turn.previous_inbound_at).total_seconds() / 3600,
            turn.state.state,
        )
        self._set(
            turn, IDLE, offered_task_type=None, previous_state=None, session_id=None, language_question=None
        )

    def _undelivered_prompt(self, participant_id: str) -> Assignment | None:
        """A prompt in the active session that was never delivered (its send failed)."""
        task_session = get_active_session(self.db, participant_id)
        if task_session is None:
            return None
        return self.db.scalar(
            select(Assignment)
            .where(
                Assignment.session_id == task_session.id,
                Assignment.status == "sent",
                Assignment.sent_at.is_(None),
            )
            .order_by(Assignment.position.desc())
            .limit(1)
        )

    # =====
    # FLOWS
    # =====

    def offer(self, turn: Turn, reply: Reply | None = None) -> Reply:
        """idle: welcome + progress + today's task + instructions + ready question.
        First the language, if there is a choice and they haven't made it."""
        reply = reply or Reply()
        participant = turn.participant
        if self.config.language.has_choice and chosen_language(participant, self.config) is None:
            self._set(turn, IDLE, offered_task_type=None)
            return self.ask_language(turn, reply)
        welcome = "welcome.returning" if turn.context.get("welcomed") else "welcome.first_time"
        reply.add(self.r(welcome, first_name=_first_name(participant)))
        turn.context["welcomed"] = True
        task_type = choose_task_type(self.db, participant.participant_id, self.now, self.config)
        if task_type is None:
            if not self._unmet_types(participant):
                reply.add(self._nothing_to_offer(participant))
            else:
                reply.add(self._progress(participant), self._nothing_to_offer(participant))
            self._set(turn, IDLE, offered_task_type=None)
            return reply
        reply.add(self._progress(participant), self.r(f"today.{task_type}"))
        reply.add(*self._instructions(turn, task_type))
        reply.add(self.r("ready.ask"))
        self._set(turn, AWAITING_READY, offered_task_type=task_type)
        return reply

    def start(self, turn: Turn, task_type: str | None, reply: Reply | None = None) -> Reply:
        """Start a session of task_type and send its first prompt."""
        reply = reply or Reply()
        participant_id = turn.participant.participant_id
        if task_type is None:
            return self.offer(turn, reply)
        stale = get_active_session(self.db, participant_id)
        if stale is not None:
            end_session(self.db, stale.id, "abandoned", self.now)
        task_session = start_session(self.db, participant_id, task_type, self.now, self.config)
        assignment = assign_next_prompt(self.db, task_session, self.now, self.config)
        if assignment is None:
            end_session(self.db, task_session.id, "abandoned", self.now)
            reply.add(self._nothing_to_offer(turn.participant))
            self._set(turn, IDLE, offered_task_type=None)
            return reply
        reply.add(*self._instructions(turn, task_type))
        reply.prompt = self._prompt(turn, assignment)
        self._set(turn, IN_SESSION, offered_task_type=None, session_id=task_session.id)
        return reply

    def next_prompt(
        self, turn: Turn, reply: Reply, prefix: str | None = "prompt.ack_prefix", skipped: Assignment | None = None
    ) -> Reply:
        """After an answer, or a prompt the contributor skipped: the next prompt
        (after the message key prefix), or wrap up the session."""
        participant_id = turn.participant.participant_id
        task_session = get_active_session(self.db, participant_id)
        if task_session is not None:
            assignment = assign_next_prompt(self.db, task_session, self.now, self.config)
            if assignment is not None:
                reply.prompt = self._prompt(turn, assignment)
                if prefix is not None:
                    reply.prompt_prefix = self.r(prefix)
                self._set(turn, IN_SESSION)
                return reply
            end_session(self.db, task_session.id, "completed", self.now)
        next_type = choose_task_type(self.db, participant_id, self.now, self.config)
        if next_type is not None:
            values = self._values(turn.participant, next_task_name=self.task_name(next_type))
            if skipped is None:
                reply.add(self.r("session.continue_ask", **values))
            else:
                # The skip freed its place, so the session isn't full: the prompts ran out.
                reply.add(self.r("skip.continue_ask", **values, task_name=self.task_name(skipped.prompt_type)))
            self._set(turn, AWAITING_CONTINUE, offered_task_type=next_type)
        else:
            if skipped is not None:
                reply.add(self.r("skip.ack"))
            reply.add(self._nothing_to_offer(turn.participant))
            self._set(turn, IDLE, offered_task_type=None)
        return reply

    def repeat_prompt(self, turn: Turn, assignment: Assignment, *parts: Rendered) -> Reply:
        reply = Reply(parts=list(parts))
        reply.prompt = self._prompt(turn, assignment)
        return reply

    # ========
    # LANGUAGE
    # ========

    def ask_language(self, turn: Turn, reply: Reply | None = None) -> Reply:
        """The question in every available language, with a button for each, or a
        numbered list where there are no buttons."""
        reply = reply or Reply()
        turn.context["language_question"] = True
        names = {code: catalog.text("language.name") for code, catalog in self.catalogs.items()}
        body = language_question(self.catalogs)
        if turn.channel == META:
            buttons = [
                {"type": "reply", "reply": {"id": f"{LANGUAGE_ID}:{code}", "title": name}} for code, name in names.items()
            ]
            reply.interactive = {"type": "button", "action": {"buttons": buttons}}
        else:
            lines = [f"{number}. {name}" for number, name in enumerate(names.values(), start=1)]
            body = "\n".join([body, "", *lines])
        return reply.add(Rendered("language.ask", None, body))

    def _language_choice(self, turn: Turn, asked: bool) -> str | None:
        """The language this message chooses: a button, however old, or while the
        question is open a language's name or its number in the list."""
        reply_id = turn.inbound.interactive_reply_id or ""
        if reply_id.startswith(f"{LANGUAGE_ID}:"):
            code = reply_id.partition(":")[2]
            return code if code in self.catalogs else None
        if not asked:
            return None
        answer = normalize_reply(turn.body)
        for number, (code, catalog) in enumerate(self.catalogs.items(), start=1):
            if answer == normalize_reply(catalog.text("language.name")):
                return code
            if turn.channel != META and answer == str(number):
                return code
        return None

    def choose_language(self, turn: Turn, language: str) -> Reply:
        """Store the choice and go on in that language: the welcome if they were
        waiting for it, else a confirmation and whatever is still open."""
        first = chosen_language(turn.participant, self.config) is None
        turn.participant.bot_language = language
        self.catalog = self.catalogs[language]
        turn.context["language_question"] = None
        if first and turn.state.state == IDLE:
            return self.offer(turn)
        reply = Reply(parts=[self.r("language.changed")])
        if turn.state.state == IN_SESSION:
            participant_id = turn.participant.participant_id
            assignment = find_open_assignment(self.db, participant_id) or self._undelivered_prompt(participant_id)
            if assignment is not None:
                reply.prompt = self._prompt(turn, assignment)
        elif turn.state.state in (AWAITING_READY, AWAITING_CONTINUE):
            reply.add(self.r("ready.unclear"))  # still waiting for 1 or 2
        return reply

    # ========
    # SKIPPING
    # ========

    def _reason_list(self, turn: Turn, assignment: Assignment) -> Reply:
        """Why skip this one? A WhatsApp list, or numbered text where there are no lists."""
        options = [*self.config.skipping.reasons[assignment.prompt_type], SKIP_BACK]
        texts = []
        for option in options:
            key = skip_option_key(assignment.prompt_type, option)
            texts.append((self.catalog.text(f"{key}.title"), self.catalog.text(f"{key}.description")))
        if turn.channel == META:
            rows = [
                {"id": f"{SKIP_ID}:{assignment.id}:{option}", "title": title, "description": description}
                for option, (title, description) in zip(options, texts, strict=True)
            ]
            action = {"button": self.catalog.text("skip.reasons_button"), "sections": [{"rows": rows}]}
            return Reply(parts=[self.r("skip.reason_ask")], interactive={"type": "list", "action": action})
        turn.context["skip_menu"] = {"assignment_id": assignment.id, "options": options}
        header = self.r("skip.reason_ask_numbered")
        lines = [
            self.catalog.text("skip.reason_line", number=number, title=title, description=description)
            for number, (title, description) in enumerate(texts, start=1)
        ]
        return Reply(parts=[Rendered(header.key, header.variant, "\n".join([header.text, *lines]))])

    def skip_request(self, turn: Turn, assignment: Assignment, menu: dict[str, Any] | None) -> Reply | None:
        """The reply to a Skip tap, a chosen reason or a typed skip, with this
        prompt open. None if the message is none of these."""
        reply_id = turn.inbound.interactive_reply_id or ""
        number = normalize_reply(turn.body)
        choice = None
        if reply_id.startswith(f"{SKIP_ID}:"):
            _, target, *rest = reply_id.split(":")
            if target != str(assignment.id):
                # An old button, or a second tap on a reason already used.
                return self.repeat_prompt(turn, assignment, self.r("skip.not_current"))
            choice = rest[0] if rest else None
        elif menu is not None and menu["assignment_id"] == assignment.id and number.isdecimal():
            if 1 <= int(number) <= len(menu["options"]):
                choice = menu["options"][int(number) - 1]
        elif self.matches("skip", turn.body):
            if turn.replied_to:
                swiped = find_replied_assignment(
                    self.db, turn.participant.participant_id, turn.replied_to, turn.channel
                )
                if swiped is not None and swiped.id != assignment.id:
                    return self.repeat_prompt(turn, assignment, self.r("skip.not_current"))
        else:
            return None

        if not self.config.skipping.allows(assignment.prompt_type):
            return None
        if choice == SKIP_BACK:
            return self.repeat_prompt(turn, assignment)
        if not self._can_skip(assignment):
            return Reply(parts=[self.r("skip.cap_reached", max_skips=self.config.skipping.max_per_session)])
        if choice not in self.config.skipping.reasons[assignment.prompt_type]:
            return self._reason_list(turn, assignment)
        skip_by_contributor(self.db, assignment.id, choice, self.now, self.config)
        retire_if_skipped_enough(self.db, assignment.prompt_id, self.now, self.config)
        return self.next_prompt(turn, Reply(), prefix="skip.ack", skipped=assignment)

    # ==================
    # AUDIO IN A SESSION
    # ==================

    def _apply_task_rules(self, turn: Turn, assignment: Assignment) -> bool:
        """Apply config audio_origin and the length flag for the task type this clip
        answers (the worker could only apply the defaults). True if the origin rule
        rejects it (e.g. forwarded or uploaded, except in free_speech)."""
        recording = turn.recording
        if recording is None or recording.status != "stored":
            return False
        apply_audio_origin(recording, recording.audio_origin, assignment.prompt_type, self.config)
        apply_length_flag(recording, assignment.prompt_type, self.config)
        return self.config.audio_policy(recording.audio_origin, assignment.prompt_type) == "reject"

    def _problem(self, recording: Recording | None, task_type: str) -> str | None:
        duration = recording.duration_s if recording is not None else None
        if recording is None or recording.status != "stored" or not duration or duration < EMPTY_AUDIO_SECONDS:
            return "empty_audio"
        if recording.duplicate_of_recording_id is not None:
            return "duplicate"
        limits = self.config.clip_limits
        if duration < limits.min_seconds:
            return "too_short"
        if duration > limits.max_seconds(task_type, recording.audio_origin):
            return "too_long"
        if self.config.clip_checks.problem(recording.active_seconds, duration) == "no_speech":
            return "no_speech"
        return None

    def _flag_low_speech(self, recording: Recording) -> None:
        """Accepted, but mostly silence: marked for review. A clip already flagged
        (e.g. speaker_check_pending for a forwarded or uploaded clip in free speech) keeps its reason."""
        if (
            self.config.clip_checks.problem(recording.active_seconds, recording.duration_s) == "low_speech"
            and recording.qc_status in ("pending", "accepted")
        ):
            recording.qc_status, recording.qc_reason = "needs_review", "low_speech"

    def audio_in_session(self, turn: Turn) -> Reply:
        participant_id = turn.participant.participant_id
        assignment = find_open_assignment(self.db, participant_id, turn.replied_to, turn.channel)
        if assignment is not None and assignment.status not in ANSWERABLE_STATUSES:
            assignment = find_open_assignment(self.db, participant_id)
        if assignment is None:
            # Nothing open (e.g. it expired): close the session, start afresh.
            stale = get_active_session(self.db, participant_id)
            if stale is not None:
                end_session(self.db, stale.id, "abandoned", self.now)
            return self.offer(turn)

        if turn.replied_to:
            swiped = find_replied_assignment(self.db, participant_id, turn.replied_to, turn.channel)
            if swiped is not None and swiped.skip_source == CONTRIBUTOR:
                # Meant for the prompt they skipped: never taken as the answer to the open one.
                return self.repeat_prompt(turn, assignment, self.r("skip.already_skipped"))

        if assignment.status == "recorded" and assignment.retake_count >= self.config.max_retakes_per_prompt:
            # Swiped to redo an answered prompt once too often: the recording that counts
            # stays, this one is kept as an unassigned recording.
            reply = Reply(parts=[self.r("problems.retake_limit")])
            still_open = find_open_assignment(self.db, participant_id)
            if still_open is None:
                return self.next_prompt(turn, reply, prefix=None)
            reply.prompt = self._prompt(turn, still_open)
            return reply

        if turn.recording is not None and turn.recording.qc_reason == EXPERIMENT_DUPLICATE:
            return self.repeat_prompt(turn, assignment, self.r("problems.duplicate"))

        if self._apply_task_rules(turn, assignment):
            # e.g. forwarded or uploaded: never used. The prompt stays open, and it
            # doesn't use up a retake. The reply says which ("forwarded" would be wrong for a file).
            record_failed_attempt(self.db, assignment.id, turn.recording.id, "not_recorded")
            key = "problems.uploaded_audio_file" if turn.recording.audio_origin == "uploaded" else "problems.not_recorded"
            return self.repeat_prompt(turn, assignment, self.r(key))

        problem = self._problem(turn.recording, assignment.prompt_type)
        values = self._values(
            turn.participant,
            duration=f"{(turn.recording.duration_s or 0) if turn.recording else 0:.0f}",
            **self._length_values(assignment.prompt_type, turn.recording.audio_origin if turn.recording else None),
        )
        if problem == "duplicate":
            return self.repeat_prompt(turn, assignment, self.r("problems.duplicate", **values))
        if problem is not None:
            # A failed attempt at this prompt: linked to it, rejected, never
            # an unassigned recording and never counted.
            if turn.recording is not None:
                record_failed_attempt(
                    self.db, assignment.id, turn.recording.id, FAILED_ATTEMPT_REASONS[problem]
                )
            if assignment.retake_count >= self.config.max_retakes_per_prompt:
                skip_assignment(self.db, assignment.id, self.now)
                reply = Reply(parts=[self.r("problems.retake_limit", **values)])
                return self.next_prompt(turn, reply, prefix=None)
            assignment.retake_count += 1
            return self.repeat_prompt(turn, assignment, self.r(f"problems.{problem}", **values))

        self._flag_low_speech(turn.recording)
        outcome = handle_response(self.db, assignment.id, turn.recording.id, self.now, self.config)
        if outcome.session_ended:
            finished = self.task_name(assignment.prompt_type)
            if outcome.next_task_type is not None:
                key_values = self._values(
                    turn.participant,
                    task_name=finished,
                    next_task_name=self.task_name(outcome.next_task_type),
                )
                self._set(turn, AWAITING_CONTINUE, offered_task_type=outcome.next_task_type)
                return Reply(parts=[self.r("session.type_target_reached", **key_values)])
            self._set(turn, IDLE, offered_task_type=None)
            return Reply(
                parts=[self.r("session.type_target_reached_no_next", **self._values(turn.participant, task_name=finished))]
            )
        # A swipe-reply re-recorded an older prompt: the current one is still
        # open, so send that again rather than a new one.
        still_open = find_open_assignment(self.db, participant_id)
        if still_open is not None and still_open.id != assignment.id:
            reply = self.repeat_prompt(turn, still_open)
            reply.prompt_prefix = self.r("prompt.ack_prefix")
            return reply
        return self.next_prompt(turn, Reply())

    # ========
    # DISPATCH
    # ========

    def global_command(self, turn: Turn) -> Reply | None:
        body = turn.body
        if self.matches("help", body):
            reply = Reply(parts=[self.r("help", **self._values(turn.participant))])
            if self.config.skipping.enabled:
                reply.add(self.r("skip.help_line", max_skips=self.config.skipping.max_per_session))
            if self.config.language.has_choice:
                reply.add(self.r("language.help_line"))
            return reply
        if self.config.language.has_choice and self.matches("language", body):
            return self.ask_language(turn)
        if self.matches("progress", body):
            return Reply(parts=[self._progress(turn.participant)])
        if self.matches("instructions", body):
            task_session = get_active_session(self.db, turn.participant.participant_id)
            task_type = task_session.task_type if task_session else turn.context.get("offered_task_type")
            return Reply(parts=self._instructions(turn, task_type, force=True))
        if self.matches("stop", body):
            self._set(turn, AWAITING_STOP_CONFIRM, previous_state=turn.state.state)
            return Reply(parts=[self.r("stop.confirm")])
        return None

    def handle(self, turn: Turn) -> Reply | None:
        kind = _kind(turn.message, turn.inbound)
        expire_stale_assignments(self.db, self.now)
        # A numbered reason list is open only for the next message (and past help or progress).
        skip_menu = turn.context.pop("skip_menu", None)
        if (
            turn.state.state != IDLE
            and self._after_a_gap(turn)
            and not self._swiped_onto_open_prompt(turn, kind)
        ):
            self.fresh_start(turn)
        state = turn.state.state

        if state == AWAITING_STOP_CONFIRM:
            if kind == "text" and self.matches("yes", turn.body):
                turn.participant.status = "withdrawn"
                active = get_active_session(self.db, turn.participant.participant_id)
                if active is not None:
                    end_session(self.db, active.id, "abandoned", self.now)
                self._set(turn, IDLE, previous_state=None, offered_task_type=None, language_question=None)
                return Reply(parts=[self.r("stop.done")])
            self._set(turn, turn.context.get("previous_state") or IDLE, previous_state=None)
            return Reply(parts=[self.r("stop.cancelled")])

        asked = bool(turn.context.get("language_question"))
        if kind == "text" and self.config.language.has_choice:
            language = self._language_choice(turn, asked)
            if language is not None:
                return self.choose_language(turn, language)

        if kind == "text":
            command = self.global_command(turn)
            if command is not None:
                if skip_menu is not None and turn.state.state == IN_SESSION:
                    turn.context["skip_menu"] = skip_menu
                return command

        if asked:
            if not self.config.language.has_choice or (state == IN_SESSION and kind == "audio"):
                turn.context["language_question"] = None  # a voice note answers the open prompt
            else:
                return self.ask_language(turn)  # audio is kept as an unassigned recording

        if state == AWAITING_READY:
            if kind == "text" and self.matches("yes", turn.body):
                return self.start(turn, turn.context.get("offered_task_type"))
            if kind == "text" and self.matches("later", turn.body):
                self._set(turn, IDLE, offered_task_type=None)
                return Reply(parts=[self.r("ready.later")])
            if kind == "audio":
                return Reply(parts=[self.r("ready.ask")])  # kept as an unassigned recording
            return Reply(parts=[self.r("ready.unclear")])

        if state == AWAITING_CONTINUE:
            if kind == "text" and self.matches("yes", turn.body):
                return self.start(turn, turn.context.get("offered_task_type"))
            if kind == "text" and self.matches("later", turn.body):
                self._set(turn, IDLE, offered_task_type=None)
                return Reply(parts=[self.r("session.paused")])
            return Reply(parts=[self.r("ready.unclear")])

        if state == IN_SESSION:
            # The last prompt never reached them (its send failed): send it again.
            undelivered = self._undelivered_prompt(turn.participant.participant_id)
            if undelivered is not None and find_open_assignment(self.db, turn.participant.participant_id) is None:
                return self.repeat_prompt(turn, undelivered)
            if kind == "audio":
                return self.audio_in_session(turn)
            open_assignment = find_open_assignment(self.db, turn.participant.participant_id)
            if open_assignment is None:
                stale = get_active_session(self.db, turn.participant.participant_id)
                if stale is not None:
                    end_session(self.db, stale.id, "abandoned", self.now)
                return self.offer(turn)
            if kind == "text":
                skip = self.skip_request(turn, open_assignment, skip_menu)
                if skip is not None:
                    return skip
                if self.matches("greetings", turn.body):
                    return self.repeat_prompt(turn, open_assignment, self.r("session.open_prompt_reminder"))
                return Reply(parts=[self.r("problems.text_instead_of_audio", **self._values(turn.participant, duration="0"))])
            problem = f"problems.{_MEDIA_PROBLEMS.get(kind, 'other')}_instead_of_audio"
            return Reply(parts=[self.r(problem, **self._values(turn.participant, duration="0"))])

        # idle: anything starts the conversation (audio is kept as an unassigned
        # recording; the worker has applied the global audio_origin rule to it).
        return self.offer(turn)


# ==========
# ENTRYPOINT
# ==========
def _state_for(db: Session, participant_id: str) -> ConversationState:
    db.execute(
        insert(ConversationState)
        .values(participant_id=participant_id, state=INITIAL_STATE, context=initial_context())
        .on_conflict_do_nothing(index_elements=[ConversationState.participant_id])
    )
    state = db.get(ConversationState, participant_id, with_for_update=True)
    if state.context is None:
        state.context = {}
    return state


def _snapshot(state: ConversationState) -> dict[str, Any]:
    return {"state": state.state, "context": copy.deepcopy(state.context or {})}


def _previous_inbound_at(db: Session, message: InboundMessage) -> datetime | None:
    """When the sender's previous message arrived, on any channel."""
    return db.scalar(
        select(func.max(InboundMessage.received_at)).where(
            InboundMessage.sender == message.sender,
            InboundMessage.id != message.id,
            InboundMessage.received_at <= message.received_at,
        )
    )


def _unregistered_reply(db: Session, message: InboundMessage, catalog: Catalog, now: datetime) -> Reply | None:
    recent = db.scalar(
        select(func.count(OutboundMessage.id))
        .join(InboundMessage, InboundMessage.id == OutboundMessage.inbound_message_id)
        .where(
            InboundMessage.sender == message.sender,
            OutboundMessage.message_keys.contains([{"key": "unregistered"}]),
            OutboundMessage.created_at > now - UNREGISTERED_REPLY_EVERY,
        )
    )
    if recent:
        return None
    return Reply(parts=[catalog.render("unregistered")])


def respond(message_sid: str, now: datetime | None = None) -> list[int]:
    """Decide and record the reply to one inbound message.

    Returns the IDs of its pending outbound messages in order ([] when the bot
    stays silent). The caller sends only the first: each one sent queues the next.
    """
    now = now or datetime.now(UTC)
    config = get_collection_config()
    catalogs = {code: get_catalog(code) for code in config.language.available}
    state_snapshot: dict[str, Any] | None = None
    with get_sync_sessionmaker()() as db:
        message = db.scalar(select(InboundMessage).where(InboundMessage.message_sid == message_sid))
        if message is None:
            raise LookupError(f"Inbound message {message_sid} not found")
        lock_conversation(db, message.sender)
        existing = db.scalars(
            select(OutboundMessage)
            .where(OutboundMessage.inbound_message_id == message.id)
            .order_by(OutboundMessage.sequence)
        ).all()
        if existing:
            # This turn already happened (a retried job): just resend what's pending.
            return [o.id for o in existing if o.status == "pending"]

        participant = db.scalar(select(Participant).where(Participant.phone_number == message.sender))
        participant_id = participant.participant_id if participant else None
        language = chosen_language(participant, config) if participant else None
        catalog = catalogs[language or config.language.default]
        recording = db.scalar(select(Recording).where(Recording.inbound_message_id == message.id))
        active = active_enrollment(db, participant_id, received_at=message.received_at) if participant else None
        received = None
        if recording is not None and recording.enrollment_id is not None:
            received = db.get(Enrollment, recording.enrollment_id)
        elif participant is not None:
            received = received_enrollment(db, participant_id, message.received_at)
        if participant is not None and participant.status == "active" and calibration.enabled(message, active, received):
            ids = calibration.respond(db, participant, active, message, recording)
            db.commit()
            return ids
        if received is not None and received.study == calibration.STUDY and recording is not None:
            if calibration.save_reserved_clip(db, received, message, recording):
                db.commit()
                return []
        main_clip = received is None or received.study == MAIN
        if participant is None:
            reply = _unregistered_reply(db, message, catalog, now)
        elif participant.status == "withdrawn":
            reply = None
        elif participant.status == "completed":
            reply = Reply(parts=[catalog.render("participant.completed")])
        elif participant.status != "active":
            reply = Reply(parts=[catalog.render("participant.paused")])
        elif active is None or received is None or active.id != received.id or active.study != MAIN:
            reply = Reply(parts=[catalog.render("participant.paused")])
        else:
            state = _state_for(db, participant_id)
            before = _snapshot(state)
            turn = Turn(db, message, participant, state, recording, now, _previous_inbound_at(db, message))
            engine = Engine(db, catalog, config, now, catalogs)
            limits = enrollment_limits(
                db, participant, active, config, exclude_recording_id=recording.id if recording else None,
            )
            if not limits.exhausted:
                reply = engine.handle(turn)
            if limits.exhausted or enrollment_limits(db, participant, active, config).exhausted:
                pause_main_session(db, participant_id, now)
                active.status = "completed"
                engine._set(turn, IDLE, offered_task_type=None, session_id=None)
                reply = Reply(parts=[engine.r("participant.completed")])
            engine._commit_context(turn)
            state_snapshot = {"before": before, "after": _snapshot(state)}
            logger.info(
                "Turn for %s (message id=%s): state %s",
                participant_id,
                message.id,
                state.state,
            )
        if main_clip:
            finish_arrival_checks(recording)

        if reply is None:
            db.commit()
            logger.info("No reply to message id=%s from %s", message.id, mask_phone(message.sender))
            return []
        # Replies go out on the channel the message arrived on.
        rows = emit(db, reply, message.id, participant_id, now, channel=message.channel, state_snapshot=state_snapshot)
        db.commit()
        return [row.id for row in rows]
