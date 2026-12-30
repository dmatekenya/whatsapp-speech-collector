"""scripts/build_chichewa_messages.py: from the translators' CSV to a message file the bot accepts."""

import copy
import csv
from pathlib import Path

import pytest
import yaml

from scripts import build_chichewa_messages as script
from src import startup
from src.config import Settings
from src.conversation import messages
from src.conversation.messages import Catalog, catalog_path, check_message_files, get_catalog, validate_catalog
from src.tasks.config import LanguageSettings, get_collection_config

ENGLISH = yaml.safe_load(catalog_path("en").read_text(encoding="utf-8"))
SECRET_COMMENT = "Wording by a translator"


# ========
# FIXTURES
# ========
def rows() -> list[dict[str, str]]:
    """A good CSV: every text marked, and without spaces at the end, as Google Sheets exports it."""
    marked = {"language.name": "Chichewa"}
    return [
        {"key": key, "used_for": "", "english": text.strip(), "chichewa": marked.get(key, text.strip()),
         "max_characters": "", "comments": SECRET_COMMENT}
        for key, text in script.flatten(ENGLISH).items()
    ]  # fmt: skip


def write_csv(folder: Path, content: list[dict[str, str]]) -> Path:
    path = folder / "messages.csv"
    with path.open("w", newline="", encoding="utf-8") as handle:
        writer = csv.DictWriter(handle, fieldnames=list(content[0]))
        writer.writeheader()
        writer.writerows(content)
    return path


@pytest.fixture
def output(tmp_path: Path, monkeypatch: pytest.MonkeyPatch) -> Path:
    monkeypatch.setattr(script, "MESSAGES_DIR", tmp_path)
    return tmp_path / "bot_messages_ny.yaml"


def change(content: list[dict[str, str]], row_key: str, /, **values: str) -> list[dict[str, str]]:
    next(row for row in content if row["key"] == row_key).update(values)
    return content


# ========
# BUILDING
# ========
def test_a_good_csv_makes_a_file_the_bot_accepts(tmp_path: Path, output: Path, capsys: pytest.CaptureFixture) -> None:
    path = write_csv(tmp_path, rows())
    assert script.main([str(path)]) == 0
    assert not output.exists() and "Nothing written" in capsys.readouterr().out

    assert script.main([str(path), "--write"]) == 0

    text = output.read_text(encoding="utf-8")
    data = yaml.safe_load(text)
    assert list(script.flatten(data)) == list(script.flatten(ENGLISH)) and list(data) == list(ENGLISH)
    assert data["keywords"] == ENGLISH["keywords"] and data["meta"]["language"] == "ny"
    # Spaces at the end come back, and variants stay a list.
    assert data["prompt"]["ack_prefix"].endswith(" ") and data["skip"]["ack"].endswith(" ")
    assert len(data["prompt"]["image_caption"]) == len(ENGLISH["prompt"]["image_caption"]) > 1
    assert "GENERATED" in text and SECRET_COMMENT not in text
    validate_catalog(Catalog.load(output))


def test_a_run_with_only_wording_changed(tmp_path: Path, output: Path, capsys: pytest.CaptureFixture) -> None:
    script.main([str(write_csv(tmp_path, rows())), "--write"])
    capsys.readouterr()
    awkward = 'N\'chifukwa: "chiyani"? # 100% inde \\ 🙏'
    content = change(rows(), "session.paused", chichewa=awkward, english="No problem, *stop*.")
    content = change(content, "help", chichewa="Mzere\r\n\r\n• *Moni*: {support_contact}")

    assert script.main([str(write_csv(tmp_path, content)), "--write"]) == 0

    printed = capsys.readouterr().out
    assert "Changed since the current file: 2 (session.paused, help)" in printed
    catalog = Catalog.load(output)
    assert catalog.raw("session.paused") == awkward
    assert catalog.raw("help") == "Mzere\n\n• *Moni*: {support_contact}\n"
    validate_catalog(catalog)
    # Warnings don't stop it.
    assert "session.paused: the English in the CSV" in printed and "session.paused: 0 *" in printed
    assert "help: 3 lines" in printed


# ========
# PROBLEMS
# ========
@pytest.mark.parametrize(
    ("key", "values", "problem"),
    [
        ("ready.ask", {"key": "ready.nope"}, "ready.nope: unknown key"),
        ("ready.ask", {"key": "ready.nope"}, "ready.ask: missing"),
        ("ready.later", {"key": "ready.ask"}, "ready.ask: repeated, already in row"),
        ("prompt.image_caption[2]", {"key": "prompt.image_caption[9]"}, "prompt.image_caption[2]: missing"),
        ("ready.ask", {"chichewa": "  "}, "ready.ask: the Chichewa text is empty"),
        ("prompt.sentence", {"chichewa": "Chiganizo {n} mwa {session_size}"}, "prompt.sentence: missing {text}"),
        ("prompt.free_speech[1]", {"chichewa": "{n} {session_size} {name}"}, "not in the English: {name}"),
        ("welcome.returning", {"chichewa": "Moni {first_name"}, "welcome.returning: wrong {braces}"),
        ("welcome.returning", {"chichewa": "Moni {first_name} {}"}, "welcome.returning: wrong {braces}"),
        ("skip.button", {"chichewa": "x" * 21}, "skip.button: 21 characters; WhatsApp allows 20"),
        ("language.name", {"chichewa": "x" * 21}, "WhatsApp allows 20"),
        ("skip.reasons.image.unclear.title", {"chichewa": "x" * 25}, "WhatsApp allows 24"),
        ("skip.reasons.image.unclear.description", {"chichewa": "x" * 73}, "WhatsApp allows 72"),
        ("language.name", {"chichewa": "English"}, "'language.name' is the same in two languages"),
        ("ready.ask", {"chichewa": "Moni\x07"}, "control character"),
    ],
)
def test_problems_are_listed_and_nothing_is_written(
    key: str, values: dict, problem: str, tmp_path: Path, output: Path, capsys: pytest.CaptureFixture
) -> None:
    path = write_csv(tmp_path, change(rows(), key, **values))
    assert script.main([str(path), "--write"]) == 1
    assert problem in capsys.readouterr().out and not output.exists()


def test_every_problem_is_listed_with_its_row(tmp_path: Path, output: Path, capsys: pytest.CaptureFixture) -> None:
    content = change(change(rows(), "ready.ask", chichewa=""), "ready.later", chichewa="")
    numbers = [n for n, row in enumerate(content, start=2) if not row["chichewa"]]
    assert script.main([str(write_csv(tmp_path, content))]) == 1
    printed = capsys.readouterr().out
    assert "2 problem(s)" in printed and all(f"row {n}, ready." in printed for n in numbers)


def test_unreadable_csv(tmp_path: Path, output: Path, capsys: pytest.CaptureFixture) -> None:
    assert script.main([str(tmp_path / "none.csv"), "--write"]) == 1
    assert script.main([str(write_csv(tmp_path, [{"key": "help", "english": "x"}])), "--write"]) == 1
    assert "no column chichewa" in capsys.readouterr().out


# =============
# MESSAGE FILES
# =============
def test_the_committed_chichewa_file_is_valid_and_complete() -> None:
    """Whether or not it is switched on yet; nothing here depends on the wording."""
    data = yaml.safe_load(catalog_path("ny").read_text(encoding="utf-8"))
    assert list(script.flatten(data)) == list(script.flatten(ENGLISH))
    assert data["keywords"] == ENGLISH["keywords"]
    catalogs = {"ny": Catalog(data), "en": Catalog(ENGLISH)}
    for catalog in catalogs.values():
        validate_catalog(catalog)
    assert messages.cross_problems(catalogs) == []


def available(monkeypatch: pytest.MonkeyPatch, *languages: str) -> None:
    config = get_collection_config().model_copy(
        update={"language": LanguageSettings(available=languages, default=languages[0])}
    )
    monkeypatch.setattr(messages, "get_collection_config", lambda: config)


def test_startup_stops_with_every_problem(
    tmp_path: Path, monkeypatch: pytest.MonkeyPatch
) -> None:
    broken = copy.deepcopy(ENGLISH)
    broken["ready"]["ask"] = "{nope}"
    del broken["stop"]["done"]
    (tmp_path / "bot_messages_xx.yaml").write_text(yaml.safe_dump(broken), encoding="utf-8")
    (tmp_path / "bot_messages_yy.yaml").write_text("a: [", encoding="utf-8")
    monkeypatch.setattr(messages, "MESSAGES_DIR", tmp_path)
    available(monkeypatch, "xx", "yy", "zz")
    with pytest.raises(SystemExit) as stopped:
        startup.check_or_exit()
    report = str(stopped.value)
    for part in ("xx.yaml: message 'ready.ask' uses unknown", "xx.yaml: message key 'stop.done' is missing",
                 "yy.yaml: the file can't be read", "zz.yaml: the file doesn't exist"):  # fmt: skip
        assert part in report


def test_keywords_may_not_clash_between_languages(tmp_path: Path, monkeypatch: pytest.MonkeyPatch) -> None:
    other = copy.deepcopy(ENGLISH)
    other["language"]["name"] = "Other"
    other["keywords"]["later"].append("skip")
    other["keywords"]["skip"] = ["leave"]
    (tmp_path / "bot_messages_xx.yaml").write_text(yaml.safe_dump(other), encoding="utf-8")
    (tmp_path / "bot_messages_en.yaml").write_text(yaml.safe_dump(ENGLISH), encoding="utf-8")
    monkeypatch.setattr(messages, "MESSAGES_DIR", tmp_path)
    available(monkeypatch, "xx", "en")
    messages._load_catalog.cache_clear()
    try:
        with pytest.raises(messages.CatalogError, match="keywords.skip: 'skip' is also in keywords.later"):
            check_message_files()
    finally:
        messages._load_catalog.cache_clear()


# ======
# CONFIG
# ======
@pytest.mark.parametrize(
    "values",
    [{"available": []}, {"available": ["en", "en"]}, {"available": ["../x"], "default": "../x"},
     {"available": ["ny"], "default": "en"}, {"available": ["aa", "bb", "cc", "en"]}],
)  # fmt: skip
def test_invalid_language_settings(values: dict) -> None:
    with pytest.raises(ValueError):
        LanguageSettings.model_validate(values)


def test_a_leftover_bot_language_in_env_is_ignored(tmp_path: Path, monkeypatch: pytest.MonkeyPatch) -> None:
    env = tmp_path / "leftover.env"
    env.write_text("BOT_LANGUAGE=ny\n", encoding="utf-8")
    monkeypatch.setenv("BOT_LANGUAGE", "zz")  # docker compose passes .env as environment variables
    for name in ("POSTGRES_USER", "POSTGRES_PASSWORD"):
        monkeypatch.setenv(name, "x")
    settings = Settings(_env_file=env)
    assert not hasattr(settings, "bot_language")
    assert get_catalog().data["meta"]["language"] == get_collection_config().language.default
