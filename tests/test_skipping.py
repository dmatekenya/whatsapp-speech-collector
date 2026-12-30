"""Contributors skipping prompts: the conversation, retirement, sync and the report."""

import copy
from datetime import UTC, date, datetime, timedelta
from pathlib import Path

import pytest
import yaml
from sqlalchemy import func, select, text

from scripts import reactivate_prompt as reactivate_cli
from scripts import skip_report
from src.channels.base import META, MessageSendError
from src.config import get_settings
from src.conversation.harness import ChatHarness, RecordingChannel
from src.conversation.messages import Catalog, CatalogError, catalog_path, get_catalog
from src.conversation.outbound import CAPTION_LIMIT, restore_undelivered
from src.importers.framework import run_import
from src.importers.prompts import PromptImporter
from src.storage import db
from src.storage.models import (
    Assignment,
    ConversationState,
    OutboundMessage,
    Participant,
    Prompt,
    PromptRetirement,
    Recording,
    TaskSession,
)
from src.tasks.bank import choose_next_prompt, minutes_recorded, prompt_coverage
from src.tasks.config import DEFAULT_PATH, CollectionConfig
from src.tasks.retirement import reactivate_prompt, retire_if_skipped_enough
from tests.conftest import REGISTERED_SENDER, add_participant

T0 = datetime(2026, 12, 1, 9, 0, tzinfo=UTC)
TYPES = ("sentence", "image", "conversation_starter")
REAL = yaml.safe_load(DEFAULT_PATH.read_text())
REASONS = [(t, key, category) for t in TYPES for key, category in REAL["skipping"]["reasons"][t].items()]
CATALOG = get_catalog()


# ========
# FIXTURES
# ========
def make_config(only: str = "sentence", session_size: int = 3, **skipping: object) -> CollectionConfig:
    """The real skipping rules, with every minute of the target on one task type."""
    data = copy.deepcopy(REAL)
    data["session_size"] = session_size
    data["targets_minutes"] = {"per_participant": 30, "split": {t: float(t == only) for t in data["task_types"]}}
    data["skipping"] |= skipping
    return CollectionConfig.model_validate(data)


def add_prompts() -> None:
    with db.get_sync_sessionmaker().begin() as session:
        for n in range(1, 16):
            for prefix, prompt_type in (("S", "sentence"), ("C", "conversation_starter")):
                words = f"{prompt_type} number {n} for the skipping tests"
                session.add(Prompt(prompt_id=f"{prefix}{n:04d}", prompt_type=prompt_type, text=words,
                                   normalized_text=words, domain="farming", source_file="t"))  # fmt: skip
            session.add(Prompt(prompt_id=f"I{n:04d}", prompt_type="image", media_path=f"farm/I{n:04d}.jpg",
                               media_content_type="image/jpeg", content_sha256=f"h{n}", domain="farming",
                               source_file="t"))  # fmt: skip


@pytest.fixture
def start(clean_db: None, monkeypatch: pytest.MonkeyPatch):  # noqa: ANN201
    """start(task_type, provider, **skipping) -> a chat with the first prompt of a session sent."""
    add_participant("P0001", REGISTERED_SENDER)
    add_prompts()

    def _start(task_type: str = "sentence", provider: str = META, session_size: int = 3, **skipping: object) -> ChatHarness:
        config = make_config(task_type, session_size, **skipping)
        monkeypatch.setattr("src.conversation.engine.get_collection_config", lambda: config)
        chat = ChatHarness(REGISTERED_SENDER, start=T0, provider=provider)
        chat.text("Hi")
        chat.first = chat.text("1")
        return chat

    return _start


def rows(model=Assignment):  # noqa: ANN001, ANN201
    with db.get_sync_sessionmaker()() as session:
        return list(session.scalars(select(model).order_by(model.id)))


def message(key: str, **values: object) -> str:
    return CATALOG.raw(key).format(**values).strip()


def title(task_type: str, reason: str) -> str:
    return CATALOG.raw(f"skip.reasons.{task_type}.{reason}.title")


def buttons(sent: list) -> list[str]:
    return [option[1] for m in sent for option in m.options]


def skip(chat: ChatHarness, reason: str = "Other reason") -> list:
    chat.tap("Skip")
    return chat.tap(reason)


# ====================
# SKIPPING ON WHATSAPP
# ====================
@pytest.mark.parametrize(("task_type", "reason", "category"), REASONS)
def test_skip_with_each_reason(start, task_type: str, reason: str, category: str) -> None:  # noqa: ANN001
    chat = start(task_type)
    listed = chat.tap("Skip")
    assert buttons(listed) == [*(title(t, key) for t, key, _ in REASONS if t == task_type), "Back"]
    assert [a.status for a in rows()] == ["sent"]  # nothing skipped yet

    sent = chat.tap(title(task_type, reason))

    skipped, replacement = rows()
    assert (skipped.status, skipped.skip_reason, skipped.skip_category) == ("skipped", reason, category)
    assert (skipped.skip_source, skipped.skipped_at) == ("contributor", T0)
    assert replacement.status == "sent" and replacement.prompt_id != skipped.prompt_id
    assert skipped.position == replacement.position == 1
    assert sent[0].body.startswith("👍 Skipped. ") and "1 of 3" in sent[0].body
    with db.get_sync_sessionmaker()() as session:
        assert prompt_coverage(session, skipped.prompt_id, T0) == 0
        assert sum(minutes_recorded(session, "P0001").values()) == 0


def test_back_sends_the_prompt_again(start) -> None:  # noqa: ANN001
    chat = start()
    original = chat.first[-1]
    chat.tap("Skip")
    (again,) = chat.tap("Back")
    assert again.body in original.body and buttons([again]) == ["Skip"]
    (assignment,) = rows()
    assert assignment.status == "sent"

    # A swipe onto the older copy still finds the prompt, even once another one is open.
    chat.voice(10, reply_to=again.sid)
    chat.voice(12, reply_to=original.sid)
    first, second = rows()
    assert first.status == "recorded" and first.retake_count == 1 and second.status == "sent"


@pytest.mark.parametrize("typed", ["skip", " SKIP. "])
def test_typed_skip_opens_the_list(start, typed: str) -> None:  # noqa: ANN001
    assert buttons(start().text(typed))[-1] == "Back"


def test_twilio_numbered_list(start) -> None:  # noqa: ANN001
    chat = start(provider="twilio")
    assert buttons(chat.first) == []
    unclear = message("problems.text_instead_of_audio")
    assert chat.text("1")[0].body == unclear  # no list open

    body = chat.text("skip")[0].body
    assert "1. Spelling mistake: " in body and "6. Back: " in body
    assert chat.text("9")[0].body == body  # not a choice: asked again
    chat.text("progress")
    chat.text("2")
    skipped, _ = rows()
    assert skipped.skip_reason == "hard_to_read"

    assert chat.text("2")[0].body == unclear  # closed again
    chat.text("skip")
    assert chat.text("6")[0].body.startswith("Sentence 1 of 3")  # Back
    assert [a.status for a in rows()] == ["skipped", "sent"]


def test_stop_closes_the_numbered_list(start) -> None:  # noqa: ANN001
    chat = start(provider="twilio")
    chat.text("skip")
    chat.text("stop")
    assert chat.text("2")[0].body == message("stop.cancelled")
    chat.text("1")
    assert [a.status for a in rows()] == ["sent"]


@pytest.mark.parametrize("provider", ["meta", "twilio"])
def test_voice_note_while_the_list_is_open_answers_the_prompt(start, provider: str) -> None:  # noqa: ANN001
    chat = start(provider=provider)
    chat.text("skip")
    chat.voice(12)
    answered, following = rows()
    assert answered.status == "recorded" and following.position == 2
    assert chat.text("1")[0].body == message("problems.text_instead_of_audio")


def test_cap_and_places(start) -> None:  # noqa: ANN001
    chat = start(session_size=3)
    chat.voice(12)
    for _ in range(2):
        assert buttons(skip(chat)) == ["Skip"]
    assert buttons(skip(chat)) == []  # the third: no button any more

    refused = message("skip.cap_reached", max_skips=3)
    assert chat.text("skip")[0].body == refused
    assert chat.tap("Skip")[0].body.startswith(message("skip.not_current"))  # a button on an old message
    assert rows()[-1].status == "sent"

    chat.voice(12)
    done = chat.voice(12)
    assert "That's 3 recordings" in done[0].body
    assert [(a.position, a.status) for a in rows()[:6]] == [
        (1, "recorded"), (2, "skipped"), (2, "skipped"), (2, "skipped"), (2, "recorded"), (3, "recorded"),
    ]  # fmt: skip
    assert rows(TaskSession)[0].status == "completed"


def test_the_cap_is_per_session_and_refuses_the_open_prompt(start) -> None:  # noqa: ANN001
    chat = start(max_per_session=1)
    skip(chat)
    open_id = rows()[-1].id
    # A reason chosen from a list that was opened before the cap was reached.
    assert chat.tap_id(f"skip:{open_id}:other")[0].body == message("skip.cap_reached", max_skips=1)
    for _ in range(3):
        chat.voice(12)
    assert buttons(chat.text("1")) == ["Skip"]


def test_retake_limit_skip_keeps_its_place_and_is_not_capped(start) -> None:  # noqa: ANN001
    chat = start(max_per_session=1)
    chat.voice(2)
    chat.voice(2)
    after = chat.voice(2)
    automatic, following = rows()
    assert (automatic.status, automatic.skip_source, automatic.skip_reason) == ("skipped", "retake_limit", None)
    assert automatic.skipped_at == T0 and following.position == 2
    assert buttons(after) == ["Skip"]  # the cap of 1 is untouched
    with db.get_sync_sessionmaker()() as session:
        assert retire_if_skipped_enough(session, automatic.prompt_id, T0, make_config(retirement={"min_speakers": 1})) is None


def test_tapping_twice_skips_once(start) -> None:  # noqa: ANN001
    chat = start()
    skip(chat)
    (again,) = chat.tap("Other reason")
    assert again.body.startswith(message("skip.not_current"))
    assert [a.status for a in rows()] == ["skipped", "sent"]


def test_skipped_prompt_goes_to_others_but_never_back(start) -> None:  # noqa: ANN001
    skip(start())
    skipped = rows()[0].prompt_id
    add_participant("P0002", "+265888000002")
    with db.get_sync_sessionmaker()() as session:
        session.execute(text("UPDATE prompts SET active = (prompt_id = :id)"), {"id": skipped})
        assert choose_next_prompt(session, "P0001", "sentence", T0) is None
        assert choose_next_prompt(session, "P0002", "sentence", T0).prompt_id == skipped


def test_skipping_the_last_prompt_does_not_claim_a_full_session(start) -> None:  # noqa: ANN001
    chat = start()
    with db.get_sync_sessionmaker().begin() as session:
        session.execute(text("UPDATE prompts SET active = false"))
    (reply,) = skip(chat)
    assert reply.body == f"{message('skip.ack')}\n\n{message('no_prompts_left', task_name='reading sentences')}"


def test_running_out_of_prompts_after_a_skip_offers_the_next_task(start, monkeypatch: pytest.MonkeyPatch) -> None:  # noqa: ANN001
    chat = start()
    with db.get_sync_sessionmaker().begin() as session:
        session.execute(text("UPDATE prompts SET active = false WHERE prompt_type = 'sentence'"))
    monkeypatch.setattr("src.tasks.config.CollectionConfig.targets_for",
                        lambda self, attributes: dict.fromkeys(self.task_types, 5.0))  # fmt: skip
    (reply,) = skip(chat)
    assert "no more reading sentences tasks" in reply.body and "Next up: *describing pictures*" in reply.body
    assert "I" == chat.text("1")[-2].prompt_id[0]


def test_typed_skip_swiped_onto_an_older_prompt_is_not_for_the_open_one(start) -> None:  # noqa: ANN001
    chat = start()
    chat.voice(12)
    (reply,) = chat.text("skip", reply_to=chat.first[-1].sid)
    assert reply.body.startswith(message("skip.not_current")) and buttons([reply]) == ["Skip"]


def test_free_speech_has_no_skip(start) -> None:  # noqa: ANN001
    chat = start("free_speech")
    assert buttons(chat.first) == []
    assert chat.text("skip")[0].body == message("problems.text_instead_of_audio")


def test_disabled(start) -> None:  # noqa: ANN001
    chat = start(enabled=False)
    assert buttons(chat.first) == []
    assert chat.text("skip")[0].body == message("problems.text_instead_of_audio")
    assert "SKIP" not in chat.text("help")[0].body


# ===============
# PROMPT MESSAGES
# ===============
def test_picture_with_a_separate_button(start) -> None:  # noqa: ANN001
    chat = start("image")
    picture, button = chat.first[-2:]
    assert picture.is_image and picture.options == ()
    assert button.body == "Skip this picture?" and not button.is_image and buttons([button]) == ["Skip"]
    (assignment,) = rows()
    assert assignment.outbound_message_sid == picture.sid
    assert [r.assignment_id for r in rows(OutboundMessage)[-2:]] == [assignment.id] * 2


def test_picture_with_the_button_on_it(start) -> None:  # noqa: ANN001
    chat = start("image", image_button="header")
    picture = chat.first[-1]
    assert picture.is_image and picture.media_url and buttons([picture]) == ["Skip"]


@pytest.mark.parametrize(
    ("task_type", "image_button", "copy_index"),
    [("sentence", "separate", -1), ("conversation_starter", "separate", -1),
     ("image", "separate", -2), ("image", "separate", -1), ("image", "header", -1)],
)  # fmt: skip
def test_swipe_reply_binds_to_the_right_prompt(start, task_type: str, image_button: str, copy_index: int) -> None:  # noqa: ANN001
    chat = start(task_type, image_button=image_button)
    first = chat.first[copy_index]
    chat.voice(12)
    assert [a.status for a in rows()] == ["recorded", "sent"]

    chat.voice(14, reply_to=first.sid)  # an older prompt than the open one

    answered, still_open = rows()
    assert answered.retake_count == 1 and still_open.status == "sent"
    assert rows(Recording)[-1].assignment_id == answered.id


def test_swipe_onto_a_skipped_prompt_never_answers_the_open_one(start) -> None:  # noqa: ANN001
    chat = start()
    first = chat.first[-1].sid
    skip(chat)
    (reply,) = chat.voice(12, reply_to=first)
    assert reply.body.startswith(message("skip.already_skipped"))
    assert [a.status for a in rows()] == ["skipped", "sent"]
    assert rows(Recording)[-1].assignment_id is None


def test_long_text_goes_before_a_prompt_with_a_button(start, monkeypatch: pytest.MonkeyPatch) -> None:  # noqa: ANN001
    data = copy.deepcopy(CATALOG.data)
    data["instructions"]["sentence"] = "x" * CAPTION_LIMIT
    monkeypatch.setattr("src.conversation.engine.get_catalog", lambda language: Catalog(data))
    monkeypatch.setattr("src.conversation.engine.Engine._instructions",
                        lambda self, turn, task_type, force=False: [self.r("instructions.sentence")])  # fmt: skip
    chat = start()
    tips, prompt = chat.first
    assert tips.options == () and prompt.body.startswith("Sentence 1 of 3") and buttons([prompt]) == ["Skip"]
    assert rows()[0].outbound_message_sid == prompt.sid


class NoButtons(RecordingChannel):
    def send_reply_buttons(self, to, body, action, image_url=None):  # noqa: ANN001, ANN201
        raise MessageSendError("refused", 400, 131009, permanent=True)


def test_a_failed_skip_button_leaves_the_picture_open(start) -> None:  # noqa: ANN001
    chat = start("image")
    chat.channel = NoButtons()
    chat.voice(12)
    picture, button = rows(OutboundMessage)[-2:]
    assert (picture.status, button.status) == ("sent", "failed")
    restore_undelivered(button.id)
    chat.voice(13)
    assert [a.status for a in rows()] == ["recorded", "recorded", "sent"]


def test_undelivered_picture_rolls_back_even_if_its_button_arrived(start) -> None:  # noqa: ANN001
    start("image")
    with db.get_sync_sessionmaker().begin() as session:
        *_, picture, button = session.scalars(select(OutboundMessage).order_by(OutboundMessage.id))
        picture.status, button.status = "failed", "delivered"
        picture_id = picture.id
    restore_undelivered(picture_id)
    with db.get_sync_sessionmaker()() as session:
        assert session.get(ConversationState, "P0001").state == "awaiting_ready"


# ==================
# CONFIG AND CATALOG
# ==================
@pytest.mark.parametrize(
    ("change", "error"),
    [
        ({"task_types": ["sentence", "free_speech"], "reasons": {"sentence": {"a": "other"}, "free_speech": {"a": "other"}}}, "not prompted"),
        ({"reasons": {"sentence": {"a": "other"}}}, "exactly the task types"),
        ({"task_types": ["sentence"], "reasons": {"sentence": {"back": "other"}}}, "invalid reason keys"),
        ({"task_types": ["sentence"], "reasons": {"sentence": {f"r{n}": "other" for n in range(10)}}}, "1 to 9"),
        ({"task_types": ["sentence"], "reasons": {"sentence": {"a": "nonsense"}}}, "prompt_problem"),
    ],
)
def test_invalid_config(change: dict, error: str) -> None:
    with pytest.raises(ValueError, match=error):
        make_config(**change)


@pytest.mark.parametrize(
    ("path", "value", "error"),
    [
        (("keywords", "skip"), ["Later"], "also in keywords.later"),
        (("keywords", "skip"), ["3"], "is a number"),
        (("skip", "button"), "x" * 21, "longer than 20"),
        (("skip", "reasons", "image", "unclear", "title"), "x" * 25, "longer than 24"),
        (("skip", "reasons", "image", "unclear", "description"), "x" * 73, "longer than 72"),
        (("skip", "reasons", "image", "unclear"), {}, "unclear.title' is missing"),
    ],
)
def test_invalid_catalog(path: tuple, value: object, error: str) -> None:
    data = yaml.safe_load(catalog_path("en").read_text())
    node = data
    for key in path[:-1]:
        node = node[key]
    node[path[-1]] = value
    config = make_config()
    with pytest.raises(CatalogError, match=error):
        Catalog(data).validate(config.task_types, ["free_speech"], config.skipping)


# ==========
# RETIREMENT
# ==========
def give(prompt_id: str, participant_id: str, reason: str | None = None, at: datetime = T0, **values: object) -> None:
    """An assignment sent to this participant and, with a reason, skipped by them."""
    with db.get_sync_sessionmaker().begin() as session:
        prompt = session.scalar(select(Prompt).where(Prompt.prompt_id == prompt_id))
        if session.scalar(select(Participant).where(Participant.participant_id == participant_id)) is None:
            number = session.scalar(select(func.count(Participant.id)))
            session.add(Participant(participant_id=participant_id, name="Secret Name", phone_number=f"+26599{number:07d}",
                                    status="active", batch=values.pop("batch", "b1"), is_test=values.pop("is_test", False),
                                    enrolled_on=date(2026, 1, 1), source_file="t"))  # fmt: skip
            session.flush()
        task_session = session.scalar(select(TaskSession).where(TaskSession.participant_id == participant_id))
        if task_session is None:
            task_session = TaskSession(participant_id=participant_id, task_type=prompt.prompt_type, status="completed", size=99, started_at=at)
            session.add(task_session)
            session.flush()
        position = session.scalar(select(func.count(Assignment.id)).where(Assignment.session_id == task_session.id)) + 1
        fields = {"status": "recorded"}
        if reason is not None:
            category = REAL["skipping"]["reasons"][prompt.prompt_type][reason]
            fields = {"status": "skipped", "skip_source": "contributor", "skip_reason": reason,
                      "skip_category": category, "skipped_at": at}  # fmt: skip
        session.add(Assignment(participant_id=participant_id, prompt_id=prompt_id, prompt_type=prompt.prompt_type,
                               session_id=task_session.id, position=position, sent_at=at, expires_at=at, **fields))  # fmt: skip


def retire(prompt_id: str) -> PromptRetirement | None:
    with db.get_sync_sessionmaker()() as session:
        found = retire_if_skipped_enough(session, prompt_id, T0, make_config())
        session.commit()
        return found


def is_active(prompt_id: str) -> bool:
    with db.get_sync_sessionmaker()() as session:
        return session.scalar(select(Prompt.active).where(Prompt.prompt_id == prompt_id))


@pytest.fixture
def bank(clean_db: None) -> None:
    add_prompts()


def test_the_fifth_speaker_to_skip_retires_the_prompt(start, caplog: pytest.LogCaptureFixture) -> None:  # noqa: ANN001
    chat = start()
    prompt_id = rows()[0].prompt_id
    for n, reason in enumerate(("spelling", "hard_to_read", "sensitive", "other"), start=2):
        give(prompt_id, f"P{n:04d}", reason)
    assert retire(prompt_id) is None and is_active(prompt_id)

    with caplog.at_level("INFO"):
        skip(chat)

    (retirement,) = rows(PromptRetirement)
    assert (retirement.prompt_id, retirement.rule, retirement.skip_speakers) == (prompt_id, "skips", 5)
    assert not is_active(prompt_id)
    assert f"Prompt {prompt_id} retired (rule: skips)" in caplog.messages


@pytest.mark.parametrize(
    ("personal_fit", "prompt_problem", "offered", "rule"),
    [
        (5, 0, 10, "all_reasons"),
        (5, 0, 11, None),
        (4, 4, 16, "all_reasons"),  # the two kinds are counted together
        (4, 4, 17, None),
        (4, 0, 4, None),  # everyone offered it, but too few speakers
        (0, 5, 5, "skips"),
        (0, 5, 40, "skips"),  # whatever the share
        (5, 5, 10, "skips"),  # both rules apply: skips comes first
    ],
)
def test_retirement_rules(bank: None, personal_fit: int, prompt_problem: int, offered: int, rule: str | None) -> None:
    reasons = ["not_familiar"] * personal_fit + ["unclear"] * prompt_problem
    for n, reason in enumerate(reasons + [None] * (offered - len(reasons))):
        give("I0001", f"P{n:04d}", reason)
    retirement = retire("I0001")
    assert is_active("I0001") == (rule is None)
    if rule is None:
        assert retirement is None
    else:
        counts = (retirement.skip_speakers, retirement.personal_fit_speakers, retirement.offered_speakers)
        assert (retirement.rule, *counts) == (rule, prompt_problem, personal_fit, offered)


def test_skips_by_test_participants_never_count(bank: None) -> None:
    for n in range(4):
        give("I0001", f"P{n:04d}", "unclear")
    give("I0001", "P0004", "unclear", is_test=True)
    assert retire("I0001") is None and is_active("I0001")
    give("I0001", "P0005", "unclear")
    assert retire("I0001").skip_speakers == 5


def test_test_participants_are_not_in_the_offered_count(bank: None) -> None:
    for n in range(10):
        give("I0001", f"P{n:04d}", "not_familiar" if n < 5 else None)
    for n in range(10, 13):
        give("I0001", f"P{n:04d}", is_test=True)
    retirement = retire("I0001")
    assert (retirement.rule, retirement.offered_speakers) == ("all_reasons", 10)


def test_reactivating_restarts_the_count(bank: None, capsys: pytest.CaptureFixture) -> None:
    for n in range(5):
        give("S0001", f"P{n:04d}", "spelling", at=T0 - timedelta(hours=1))
    assert retire("S0001") is not None and retire("S0001") is None  # only once

    with pytest.raises(SystemExit) as stopped:
        reactivate_cli.main(["S0001", "S0002", "--note", "ok"])
    assert stopped.value.code == 1 and "S0002 isn't retired" in capsys.readouterr().err
    assert not is_active("S0001")

    with db.get_sync_sessionmaker().begin() as session:
        reactivate_prompt(session, "S0001", " Checked: text is fine ", T0)
    (retirement,) = rows(PromptRetirement)
    assert is_active("S0001") and (retirement.reactivated_at, retirement.note) == (T0, "Checked: text is fine")

    later = T0 + timedelta(days=1)
    for n in range(5, 9):
        give("S0001", f"P{n:04d}", "spelling", at=later)
    assert retire("S0001") is None
    give("S0001", "P0009", "spelling", at=later)
    assert retire("S0001").skip_speakers == 5
    assert len(rows(PromptRetirement)) == 2


def test_sync_leaves_retired_prompts_inactive(clean_db: None, tmp_path: Path) -> None:
    sentences = [
        "Moni, muli bwanji lero kuno ku mudzi kwathu ndipo kodi ana anu onse ali bwino?",
        "Mvula yagwa kwambiri lero ndipo alimi ali okondwa kwambiri chifukwa minda yawo inali youma kale.",
    ]
    path = tmp_path / "approved.csv"
    path.write_text("text,source,domain\n" + "".join(f'"{s}",csv,food\n' for s in sentences), encoding="utf-8")
    importer = PromptImporter.from_file("sentences", path, sync=True)
    factory = db.get_sync_sessionmaker()
    assert run_import(importer, path, factory).ok
    with factory.begin() as session:
        retired, other = session.scalars(select(Prompt.prompt_id).order_by(Prompt.id))
        session.execute(text("UPDATE prompts SET active = false"))
        session.add(PromptRetirement(prompt_id=retired, rule="skips", skip_speakers=5, personal_fit_speakers=0, offered_speakers=5))

    dry = run_import(importer, path, factory, dry_run=True)
    assert dry.retired_ids == [retired] and [p.name for p in tmp_path.iterdir()] == ["approved.csv"]

    report = run_import(importer, path, factory)
    assert not is_active(retired) and is_active(other)
    assert "retired by skips, not reactivated: 1" in report.render()
    assert (tmp_path / "approved_retired.csv").read_text().split() == ["prompt_id", retired]

    reactivate_cli.main([retired, "--note", "fixed"])
    assert run_import(importer, path, factory).retired_ids == [] and is_active(retired)


# ======
# REPORT
# ======
def test_report(bank: None, tmp_path: Path, capsys: pytest.CaptureFixture) -> None:
    with db.get_sync_sessionmaker().begin() as session:
        session.execute(text("UPDATE prompts SET domain = 'health' WHERE prompt_id IN ('S0001','S0002','S0003','S0004','S0005')"))
        session.execute(text("UPDATE prompts SET domain = NULL WHERE prompt_id = 'S0015'"))
    # P0001: 20 offered; 6 skipped (30%), 5 of the 5 with a domain in health, which is 5 of 19 offered.
    for n in range(1, 16):
        give(f"S{n:04d}", "P0001", "sensitive" if n <= 5 else "other" if n == 15 else None)
    for n in range(1, 6):
        give(f"C{n:04d}", "P0001")
    # P0002: every prompt offered was health, so skipping only health says nothing; too few for a rate.
    for n in range(1, 6):
        give(f"S{n:04d}", "P0002", "spelling")
    give("S0001", "P0003", "other", is_test=True)
    give("S0001", "P0004", "other", batch="b2")
    give("S0001", "P0005", "hard_to_read", at=T0 - timedelta(days=30))
    assert retire("S0001") is None  # five skips, one of them by a test participant
    give("S0001", "P0006", "hard_to_read", at=T0 - timedelta(days=30))
    assert retire("S0001") is not None

    skip_report.main(["--since", "2026-12-01", "--batch", "b1", "--csv", str(tmp_path)])

    output = capsys.readouterr().out
    files = {p.name: p.read_text(encoding="utf-8") for p in tmp_path.iterdir()}
    people = files["contributors.csv"].splitlines()[1:]
    assert people == [
        "P0002,5,5,100%,1,spelling 5,health 5,",
        "P0001,20,6,30%,1,sensitive 5; other 1,health 5; no domain 1,skip rate; domain: health",
    ]
    assert "S0001,sentence,health,1,1,0,0,2,2,yes" in files["prompts.csv"]
    assert "S0002,sentence,health,1,1,0,0,2,2,no" in files["prompts.csv"]
    (fix,) = files["fix_or_retire.csv"].splitlines()[1:]
    assert fix.startswith("S0001,sentence,health,sentence number 1 for the skipping tests,2026-12-01,skips,5,")
    for private in ("Secret Name", "+26599"):
        assert private not in output + "".join(files.values())

    with db.get_sync_sessionmaker()() as session:
        everyone = skip_report.build_report(session, include_test=True)
    assert {c.participant_id for c in everyone.contributors} == {f"P{n:04d}" for n in range(1, 7)}
    (fix,) = everyone.fix_or_retire  # test participants are left out even with include_test
    assert (fix["skips"], fix["speakers_offered"]) == (5, 5)
