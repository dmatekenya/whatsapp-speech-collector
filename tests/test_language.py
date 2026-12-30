"""Choosing the bot's language, and redoing a recording by swiping. Texts come from the message
files, so no test here depends on the wording."""

from datetime import UTC, datetime, timedelta

import pytest
from sqlalchemy import select

from scripts import reset_participant
from src.channels.base import META, TWILIO
from src.conversation.harness import ChatHarness
from src.conversation.messages import get_catalog
from src.storage import db
from src.storage.models import (
    Assignment,
    ConversationState,
    Enrollment,
    InboundMessage,
    Participant,
    Prompt,
    Recording,
)
from src.tasks.bank import minutes_recorded
from src.tasks.config import LanguageSettings
from tests.conftest import REGISTERED_SENDER, add_participant
from tests.test_conversation import config as small_config

T0 = datetime(2026, 12, 1, 9, 0, tzinfo=UTC)
EN, NY = get_catalog("en"), get_catalog("ny")
CATALOGS = {"en": EN, "ny": NY}
NAME = {code: catalog.text("language.name") for code, catalog in CATALOGS.items()}
OTHER_PHONE = "+265991234568"


# ========
# FIXTURES
# ========
def use(monkeypatch: pytest.MonkeyPatch, *languages: str, default: str = "en") -> None:
    current = small_config().model_copy(
        update={"language": LanguageSettings(available=languages, default=default),
                "skipping": get_real_skipping()}
    )  # fmt: skip
    monkeypatch.setattr("src.conversation.engine.get_collection_config", lambda: current)


def get_real_skipping():  # noqa: ANN201
    from src.tasks.config import get_collection_config

    return get_collection_config().skipping


@pytest.fixture
def world(clean_db: None, monkeypatch: pytest.MonkeyPatch) -> None:
    add_participant("P0001", REGISTERED_SENDER, name="Chisomo Banda")
    with db.get_sync_sessionmaker().begin() as session:
        for n in range(1, 11):
            words = f"Sentence number {n} for reading aloud today."
            session.add(Prompt(prompt_id=f"S{n:05d}", prompt_type="sentence", text=words, normalized_text=words, source_file="t"))
    use(monkeypatch, "ny", "en")


def harness(provider: str = META, phone: str = REGISTERED_SENDER) -> ChatHarness:
    return ChatHarness(phone, start=T0, provider=provider)


def in_session(language: str = "en", provider: str = META) -> ChatHarness:
    """A chat with the first sentence open."""
    chat = harness(provider)
    chat.text("Hi")
    chat.text(NAME[language])
    chat.first = chat.text("1")
    return chat


def rows(model=Assignment) -> list:  # noqa: ANN001
    with db.get_sync_sessionmaker()() as session:
        return list(session.scalars(select(model).order_by(model.id)))


def participant() -> Participant:
    return rows(Participant)[0]


def update(model, **values: object) -> None:  # noqa: ANN001
    with db.get_sync_sessionmaker().begin() as session:
        for row in session.scalars(select(model)):
            for name, value in values.items():
                setattr(row, name, value)


def text(language: str, key: str, **values: object) -> str:
    return CATALOGS[language].text(key, **values)


def body(sent: list) -> str:
    return "\n".join(message.body for message in sent)


def is_question(sent: list) -> bool:
    return len(sent) == 1 and all(text(code, "language.ask") in sent[0].body for code in CATALOGS)


# ======
# ASKING
# ======
@pytest.mark.parametrize("language", ["ny", "en"])
def test_from_hi_to_the_first_recording(world: None, language: str) -> None:
    chat = harness()
    asked = chat.text("Hi")
    assert is_question(asked)
    assert [(i, t) for i, t, _ in asked[0].options] == [("lang:ny", NAME["ny"]), ("lang:en", NAME["en"])]
    assert participant().bot_language is None

    offer = body(chat.tap(NAME[language]))
    assert participant().bot_language == language
    for key, values in (("welcome.first_time", {"first_name": "Chisomo"}), ("ready.ask", {}), ("today.sentence", {}),
                        ("instructions.sentence", {"max_length": text(language, "durations.seconds", n=30)})):  # fmt: skip
        assert text(language, key, **values) in offer

    prompt = chat.text("1")
    values = {"n": 1, "session_size": 3, "text": rows()[0].prompt_text_snapshot}
    assert prompt[0].body == text(language, "prompt.sentence", **values)
    assert [t for _, t, _ in prompt[0].options] == [text(language, "skip.button")]
    assert chat.voice(10)[0].body.startswith(text(language, "prompt.ack_prefix"))

    # Asked only once: the next welcome comes straight away.
    chat.advance(hours=30)
    assert text(language, "welcome.returning", first_name="Chisomo") in body(chat.text("Hi"))


def test_with_one_language_nothing_is_asked(world: None, monkeypatch: pytest.MonkeyPatch) -> None:
    use(monkeypatch, "en")
    chat = harness()
    offer = chat.text("Hi")
    assert text("en", "welcome.first_time", first_name="Chisomo") in offer[0].body and offer[0].options == ()
    assert text("en", "language.help_line") not in body(chat.text("help"))
    assert body(chat.text("language")) == text("en", "ready.unclear")  # an ordinary text
    assert participant().bot_language is None


def test_returning_speaker_without_a_choice(world: None, monkeypatch: pytest.MonkeyPatch) -> None:
    use(monkeypatch, "en")
    chat = harness()
    chat.text("Hi")
    chat.text("1")
    use(monkeypatch, "ny", "en")  # switched on while a session is open
    assert text("en", "prompt.ack_prefix") in body(chat.voice(10))  # never interrupted
    chat.advance(hours=30)
    assert is_question(chat.text("Hi"))
    assert text("ny", "welcome.returning", first_name="Chisomo") in body(chat.tap(NAME["ny"]))


def test_anything_else_asks_again_but_commands_work(world: None) -> None:
    chat = harness()
    chat.text("Hi")
    assert is_question(chat.text("what?")) and is_question(chat.text("1"))  # Meta has buttons, no numbers
    assert is_question(chat.voice(10)) and is_question(chat.image())
    assert [r.assignment_id for r in rows(Recording)] == [None]
    assert text("en", "language.help_line") in body(chat.text("thandizo"))
    chat.text("stop")
    chat.text("2")
    assert is_question(chat.text("hm"))
    assert text("ny", "ready.ask") in body(chat.text(NAME["ny"].upper()))


def test_twilio_numbers(world: None) -> None:
    chat = harness(TWILIO)
    asked = chat.text("Hi")
    assert is_question(asked) and asked[0].options == ()
    assert asked[0].body.endswith(f"1. {NAME['ny']}\n2. {NAME['en']}")
    assert is_question(chat.text("3"))
    assert text("en", "ready.ask") in body(chat.text("2"))
    assert text("en", "ready.later") == body(chat.text("2"))  # the question is closed: 2 means later again
    assert participant().bot_language == "en"


# ========
# CHANGING
# ========
def test_change_in_a_session_keeps_the_open_prompt(world: None) -> None:
    chat = in_session("en")
    (opened,) = rows()
    assert is_question(chat.text("Chilankhulo"))
    (reply,) = chat.tap(NAME["ny"])
    values = {"n": 1, "session_size": 3, "text": opened.prompt_text_snapshot}
    assert reply.body == text("ny", "language.changed") + "\n\n" + text("ny", "prompt.sentence", **values)
    assert [(a.id, a.status) for a in rows()] == [(opened.id, "sent")]
    # The reason list follows too, and keywords of both languages still work.
    listed = chat.tap(text("ny", "skip.button"))
    assert text("ny", "skip.reasons.sentence.other.title") in [t for _, t, _ in listed[0].options]
    assert listed[0].body == body(chat.text("skip")) == body(chat.text("dumphani"))


def test_a_voice_note_answers_the_open_prompt_while_the_question_is_open(world: None) -> None:
    chat = in_session("en")
    chat.text("language")
    assert is_question(chat.text("hm"))
    assert body(chat.voice(10)).startswith(text("en", "prompt.ack_prefix"))
    assert [a.status for a in rows()] == ["recorded", "sent"]
    assert body(chat.text("hm")) == text("en", "problems.text_instead_of_audio")  # closed


def test_a_tap_on_an_old_button_is_a_new_choice(world: None) -> None:
    chat = in_session("en")
    assert text("ny", "language.changed") in body(chat.tap_id("lang:ny"))
    assert participant().bot_language == "ny"
    assert text("ny", "problems.text_instead_of_audio") == body(chat.tap_id("lang:zz"))  # not a language


def test_change_at_the_ready_question(world: None) -> None:
    chat = harness()
    chat.text("Hi")
    chat.tap(NAME["en"])
    chat.text("language")
    assert body(chat.tap(NAME["ny"])) == text("ny", "language.changed") + "\n\n" + text("ny", "ready.unclear")
    with db.get_sync_sessionmaker()() as session:
        assert session.get(ConversationState, "P0001").state == "awaiting_ready"
    chat.text("1")
    assert [a.status for a in rows()] == ["sent"]


def test_a_language_no_longer_available_counts_as_not_chosen(world: None) -> None:
    update(Participant, bot_language="zz")
    assert is_question(harness().text("Hi"))


# =============
# FIXED REPLIES
# =============
def test_unregistered_number_gets_the_default_language(world: None, monkeypatch: pytest.MonkeyPatch) -> None:
    use(monkeypatch, "ny", "en", default="ny")
    assert body(harness(phone=OTHER_PHONE).text("Hi")) == text("ny", "unregistered")


@pytest.mark.parametrize("status", ["paused", "completed"])
@pytest.mark.parametrize(("chosen", "expected"), [("ny", "ny"), (None, "en")])
def test_paused_and_completed(world: None, status: str, chosen: str | None, expected: str) -> None:
    update(Participant, status=status, bot_language=chosen)
    assert body(harness().text("Hi")) == text(expected, f"participant.{status}")


def test_the_target_reached_in_a_turn_uses_the_choice(world: None) -> None:
    chat = in_session("ny")
    update(Enrollment, target_minutes=0)
    assert body(chat.text("hm")) == text("ny", "participant.completed")


def test_task_names_are_joined_in_the_chosen_language(world: None) -> None:
    update(Participant, bot_language="ny")
    with db.get_sync_sessionmaker().begin() as session:
        for prompt in session.scalars(select(Prompt)):
            prompt.active = False
    names = [text("ny", f"task_names.{t}") for t in ("sentence", "image", "conversation_starter")]
    joined = text("ny", "task_names_join", a=text("ny", "task_names_join", a=names[0], b=names[1]), b=names[2])
    assert text("ny", "no_prompts_left", task_name=joined) in body(harness().text("Hi"))


def test_reset_can_clear_the_language(world: None, capsys: pytest.CaptureFixture) -> None:
    in_session("ny")
    assert reset_participant.main(["P0001", "--yes"]) == 0 and participant().bot_language == "ny"
    assert reset_participant.main(["P0001", "--clear-language", "--dry-run"]) == 0
    assert participant().bot_language == "ny"
    assert reset_participant.main(["P0001", "--clear-language", "--yes"]) == 0
    assert participant().bot_language is None and "bot language: ny -> not chosen" in capsys.readouterr().out
    assert is_question(harness().text("Hi"))


# ==================
# REDOING BY SWIPING
# ==================
def sid_of_recording(number: int) -> str:
    """The provider's ID of the speaker's nth voice note."""
    with db.get_sync_sessionmaker()() as session:
        return session.scalars(
            select(InboundMessage.message_sid)
            .join(Recording, Recording.inbound_message_id == InboundMessage.id)
            .order_by(Recording.id)
        ).all()[number - 1]


@pytest.mark.parametrize("provider", [META, TWILIO])
@pytest.mark.parametrize("own", [True, False])
def test_a_swipe_redoes_the_older_prompt(world: None, provider: str, own: bool) -> None:
    chat = in_session(provider=provider)
    chat.voice(10)
    chat.voice(14, reply_to=sid_of_recording(1) if own else chat.first[-1].sid)
    first, second = rows()
    assert (first.status, first.retake_count, second.status) == ("recorded", 1, "sent")
    assert [r.assignment_id for r in rows(Recording)] == [first.id, first.id]
    with db.get_sync_sessionmaker()() as session:
        assert minutes_recorded(session, "P0001")["sentence"] == pytest.approx(14 / 60)


def test_a_swipe_on_a_failed_voice_note_finds_its_prompt(world: None) -> None:
    chat = in_session()
    chat.voice(2)  # too short: rejected, but attached to the first prompt
    chat.voice(10)
    chat.voice(14, reply_to=sid_of_recording(1))
    assert rows(Recording)[-1].assignment_id == rows()[0].id and rows()[1].status == "sent"


def test_a_swipe_on_a_voice_note_for_a_skipped_prompt(world: None) -> None:
    chat = in_session()
    chat.voice(2)
    chat.tap(text("en", "skip.button"))
    chat.tap(text("en", "skip.reasons.sentence.other.title"))
    assert text("en", "skip.already_skipped") in body(chat.voice(10, reply_to=sid_of_recording(1)))
    assert rows(Recording)[-1].assignment_id is None and rows()[-1].status == "sent"


def test_a_swipe_on_a_voice_note_without_a_prompt(world: None) -> None:
    chat = harness()
    chat.voice(10)  # before any session
    chat.text(NAME["en"])
    chat.text("1")
    chat.voice(12, reply_to=sid_of_recording(1))
    assert [a.status for a in rows()] == ["recorded", "sent"]  # answers the open prompt, as today


def attached_elsewhere(kind: str) -> None:
    """Make the first voice note someone else's, from the other number, or from another study or round."""
    with db.get_sync_sessionmaker().begin() as session:
        recording = session.scalar(select(Recording).order_by(Recording.id).limit(1))
        if kind == "someone else":
            recording.participant_id = "P0002"
        elif kind == "other channel":
            session.get(InboundMessage, recording.inbound_message_id).channel = TWILIO
        else:
            study, name = ("qc_calibration", "r1") if kind == "study clip" else ("main", "old")
            enrollment = Enrollment(participant_id="P0001", study=study, round=name, status="completed")
            session.add(enrollment)
            session.flush()
            recording.enrollment_id = enrollment.id


@pytest.mark.parametrize("kind", ["someone else", "other channel", "study clip", "another round"])
def test_a_swipe_on_a_voice_note_from_elsewhere_answers_the_open_prompt(world: None, kind: str) -> None:
    add_participant("P0002", OTHER_PHONE)
    chat = in_session()
    chat.voice(10)
    attached_elsewhere(kind)
    chat.voice(14, reply_to=sid_of_recording(1))
    first, second, _ = rows()
    assert first.retake_count == 0 and second.status == "recorded"
    assert rows(Recording)[-1].assignment_id == second.id


@pytest.mark.parametrize("own", [True, False])
@pytest.mark.parametrize("seconds", [16, 2])
def test_too_many_redos_keep_the_recording_that_counts(world: None, own: bool, seconds: int) -> None:
    """Both a good and a too short extra recording once stopped the turn with an error."""
    chat = in_session()
    chat.voice(10)
    swiped = sid_of_recording(1) if own else chat.first[-1].sid
    chat.voice(11, reply_to=swiped)
    chat.voice(12, reply_to=swiped)
    first, second = rows()

    reply = chat.voice(seconds, reply_to=swiped)

    values = {"n": 2, "session_size": 3, "text": second.prompt_text_snapshot}
    assert body(reply) == text("en", "problems.retake_limit") + "\n\n" + text("en", "prompt.sentence", **values)
    kept, still_open = rows()
    assert (kept.status, kept.recording_id, kept.retake_count) == ("recorded", first.recording_id, 2)
    assert still_open.status == "sent"
    recordings = rows(Recording)
    assert recordings[2].id == kept.recording_id and recordings[2].qc_status == "accepted"
    assert recordings[-1].assignment_id is None
    with db.get_sync_sessionmaker()() as session:
        assert minutes_recorded(session, "P0001")["sentence"] == pytest.approx(12 / 60)
    chat.voice(13)  # and the conversation goes on
    assert [a.status for a in rows()] == ["recorded", "recorded", "sent"]


def test_a_swipe_on_an_own_voice_note_after_a_gap(world: None, monkeypatch: pytest.MonkeyPatch) -> None:
    chat = in_session()
    chat.voice(10)
    with db.get_sync_sessionmaker().begin() as session:
        session.get(Assignment, rows()[0].id).expires_at = T0 + timedelta(hours=60)
    chat.advance(hours=30)
    chat.voice(14, reply_to=sid_of_recording(1))
    assert rows()[0].retake_count == 1
