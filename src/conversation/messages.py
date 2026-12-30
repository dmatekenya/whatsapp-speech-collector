"""The bot's message catalogs: messages/bot_messages_<language>.yaml, one per language.

Which languages participants can choose: language in config/assignment_settings.yaml.

A message value is a string or a list of variants; render() picks a variant
at random and reports which one (key + index) so it can be recorded. Rendering
is strict: a placeholder without a value is an error, never a silent blank.
validate() checks at startup that every key the engine uses exists and only
uses placeholders the engine supplies (REQUIRED below).
"""

import random
import re
import string
from dataclasses import dataclass
from functools import lru_cache
from pathlib import Path
from collections.abc import Iterable
from typing import Any

import yaml

from src.config import PROJECT_ROOT
from src.tasks.config import SKIP_BACK, Skipping, get_collection_config

MESSAGES_DIR = PROJECT_ROOT / "messages"
KEYWORD_CATEGORIES = ("greetings", "yes", "later", "instructions", "progress", "help", "stop", "skip", "language")
# Categories that can't hold a number: numbers answer the bot's numbered lists.
NO_NUMBERS = ("skip", "language")
# WhatsApp's limits for reply buttons and list rows.
BUTTON_LIMIT = 20
LIST_TITLE_LIMIT = 24
LIST_DESCRIPTION_LIMIT = 72
# The text of a message that has buttons or a list.
INTERACTIVE_BODY_LIMIT = 1024
_STRIP = " \t\r\n.,!?;:*_-'\"()"


class CatalogError(RuntimeError):
    pass


@dataclass(frozen=True)
class Rendered:
    key: str
    variant: int | None  # index into a list of variants; None for a plain string
    text: str

    @property
    def record(self) -> dict[str, Any]:
        return {"key": self.key, "variant": self.variant}


# ============================
# KEYS AND PLACEHOLDERS IN USE
# ============================
def _progress_values(task_types: list[str]) -> set[str]:
    return {"total_done", "total_target"} | {
        f"{task_type}_{part}" for task_type in task_types for part in ("done", "target")
    }


def required_keys(task_types: Iterable[str], unprompted: Iterable[str] = ()) -> dict[str, set[str]]:
    """Every key the engine renders, with the placeholders it supplies for it."""
    task_types, unprompted = list(task_types), set(unprompted)
    # max_length: the clip limit as text ("45 seconds", "1 minute"), for the task type (and
    # origin, in a retake); max_length_older: for forwarded voice notes and audio files.
    durations = {"duration", "min_seconds", "max_length", "max_length_older"}
    totals = {"first_name", "total_done", "total_target"}
    keys: dict[str, set[str]] = {
        "welcome.first_time": {"first_name"},
        "welcome.returning": {"first_name"},
        "progress.none_yet": set(),
        "progress.summary": _progress_values(task_types),
        "progress.line": {"label", "done", "target"},
        "progress.target_reached": _progress_values(task_types),
        "instructions.general": set(),
        "instructions.reminder": set(),
        "ready.ask": set(),
        "ready.later": set(),
        "ready.unclear": set(),
        "prompt.ack_prefix": set(),
        "prompt.sentence": {"n", "session_size", "text"},
        "prompt.conversation_starter": {"n", "session_size", "text"},
        "prompt.image_caption": {"n", "session_size"},
        "session.type_target_reached": totals | {"task_name", "next_task_name"},
        "session.type_target_reached_no_next": totals | {"task_name"},
        "session.continue_ask": totals | {"session_size", "next_task_name"},
        "session.paused": set(),
        "session.open_prompt_reminder": set(),
        "stop.confirm": set(),
        "stop.done": set(),
        "stop.cancelled": set(),
        "help": {"support_contact"},
        "unregistered": set(),
        "participant.paused": set(),
        "participant.completed": set(),
        "no_prompts_left": {"task_name"},
        "task_names_join": {"a", "b"},
        "durations.seconds": {"n"},
        "durations.minute": {"n"},
        "durations.minutes": {"n"},
        "language.ask": set(),
        "language.name": set(),
        "language.changed": set(),
        "language.help_line": set(),
    }
    for problem in (
        "text_instead_of_audio",
        "image_instead_of_audio",
        "video_instead_of_audio",
        "document_instead_of_audio",
        "other_instead_of_audio",
        "empty_audio",
        "too_short",
        "too_long",
        "no_speech",
        "duplicate",
        "retake_limit",
        "not_recorded",
        "uploaded_audio_file",
    ):
        keys[f"problems.{problem}"] = durations
    for task_type in task_types:
        keys[f"task_names.{task_type}"] = set()
        keys[f"task_labels.{task_type}"] = set()
        if task_type in unprompted:
            keys[f"prompt.{task_type}"] = {"n", "session_size"}
        keys[f"today.{task_type}"] = set()
        keys[f"instructions.{task_type}"] = durations
    return keys


def skip_option_key(task_type: str, option: str) -> str:
    """Catalog key (without .title / .description) of a row in the reason list."""
    return f"skip.{SKIP_BACK}" if option == SKIP_BACK else f"skip.reasons.{task_type}.{option}"


def text_limits(skipping: Skipping) -> dict[str, int]:
    """WhatsApp's limit for every text on a button or list row, or in a message with them."""
    limits = {
        "language.name": BUTTON_LIMIT,
        "skip.button": BUTTON_LIMIT,
        "skip.reasons_button": BUTTON_LIMIT,
        "skip.picture_ask": INTERACTIVE_BODY_LIMIT,
        "skip.reason_ask": INTERACTIVE_BODY_LIMIT,
    }
    for task_type, reasons in skipping.reasons.items():
        for option in (*reasons, SKIP_BACK):
            key = skip_option_key(task_type, option)
            limits[f"{key}.title"] = LIST_TITLE_LIMIT
            limits[f"{key}.description"] = LIST_DESCRIPTION_LIMIT
    return limits


def skip_keys(skipping: Skipping) -> dict[str, set[str]]:
    """The keys used when contributors can skip prompts, with their placeholders."""
    totals = {"first_name", "total_done", "total_target"}
    return {
        **{key: set() for key in text_limits(skipping)},
        "skip.picture_ask": set(),
        "skip.reason_ask": set(),
        "skip.reason_ask_numbered": set(),
        "skip.reason_line": {"number", "title", "description"},
        "skip.ack": set(),
        "skip.cap_reached": {"max_skips"},
        "skip.not_current": set(),
        "skip.already_skipped": set(),
        "skip.continue_ask": totals | {"task_name", "next_task_name"},
        "skip.help_line": {"max_skips"},
    }


# =======
# CATALOG
# =======
def placeholders(template: str) -> set[str]:
    """The names in {braces}. ValueError if the braces don't match or hold more than a name."""
    names = set()
    for _, name, spec, conversion in string.Formatter().parse(template):
        if name is None:
            continue
        if not name.isidentifier() or spec or conversion:
            raise ValueError(f"{{{name}}} isn't a plain placeholder name")
        names.add(name)
    return names


def normalize_reply(text: str) -> str:
    """For keyword matching: lowercase, spaces collapsed, edge punctuation removed."""
    return " ".join(text.lower().split()).strip(_STRIP)


def keyword_problems(keywords: dict[str, set[str]]) -> list[str]:
    """Words that would mean two things, and numbers where they can't be used."""
    problems = []
    for position, category in enumerate(KEYWORD_CATEGORIES):
        for word in sorted(keywords[category]):
            used = [name for name in KEYWORD_CATEGORIES[:position] if word in keywords[name]]
            if used:
                problems.append(f"keywords.{category}: {word!r} is also in keywords.{used[0]}")
            elif category in NO_NUMBERS and word.isdecimal():
                problems.append(f"keywords.{category}: {word!r} is a number (used for numbered replies)")
    return problems


class Catalog:
    def __init__(self, data: dict[str, Any], rng: random.Random | None = None) -> None:
        self.data = data
        self.rng = rng or random.Random()
        self.keywords = {
            category: {normalize_reply(str(word)) for word in (data.get("keywords") or {}).get(category) or []}
            for category in KEYWORD_CATEGORIES
        }

    @classmethod
    def load(cls, path: Path, rng: random.Random | None = None) -> "Catalog":
        try:
            data = yaml.safe_load(path.read_text(encoding="utf-8"))
        except FileNotFoundError:
            raise CatalogError("the file doesn't exist") from None
        except (yaml.YAMLError, UnicodeDecodeError) as exc:
            raise CatalogError(f"the file can't be read: {exc}") from None
        if not isinstance(data, dict) or not isinstance(data.get("keywords") or {}, dict):
            raise CatalogError("the file isn't a list of message keys and texts")
        return cls(data, rng)

    def raw(self, key: str) -> str | list[str]:
        node: Any = self.data
        for part in key.split("."):
            if not isinstance(node, dict) or part not in node:
                raise CatalogError(f"message key {key!r} is missing")
            node = node[part]
        if isinstance(node, str):
            return node
        if isinstance(node, list) and node and all(isinstance(v, str) for v in node):
            return node
        raise CatalogError(f"message key {key!r} must be a string or a list of strings")

    def render(self, key: str, **values: Any) -> Rendered:
        value = self.raw(key)
        variant = None
        if isinstance(value, list):
            variant = self.rng.randrange(len(value))
            value = value[variant]
        missing = placeholders(value) - values.keys()
        if missing:
            raise CatalogError(f"message {key!r} needs values for {sorted(missing)}")
        return Rendered(key, variant, value.format(**values).strip())

    def text(self, key: str, **values: Any) -> str:
        return self.render(key, **values).text

    def matches(self, category: str, text: str) -> bool:
        return normalize_reply(text) in self.keywords.get(category, set())

    def _limit_problems(self, limits: dict[str, int]) -> list[str]:
        problems = []
        for key, limit in limits.items():
            try:
                value = self.raw(key)
            except CatalogError:
                continue  # already reported as missing
            if any(len(text.strip()) > limit for text in ([value] if isinstance(value, str) else value)):
                problems.append(f"message {key!r} is longer than {limit} characters")
        return problems

    def validate(
        self, task_types: Iterable[str], unprompted: Iterable[str] = (), skipping: Skipping | None = None
    ) -> None:
        problems = []
        keys = required_keys(task_types, unprompted)
        limits = {"language.name": BUTTON_LIMIT}
        if skipping is not None and skipping.enabled:
            keys |= skip_keys(skipping)
            limits = text_limits(skipping)
        problems.extend(self._limit_problems(limits))
        problems.extend(keyword_problems(self.keywords))
        for key, supplied in keys.items():
            try:
                value = self.raw(key)
            except CatalogError as exc:
                problems.append(str(exc))
                continue
            for variant in value if isinstance(value, list) else [value]:
                if not variant.strip():
                    problems.append(f"message {key!r} is empty")
                try:
                    unknown = placeholders(variant) - supplied
                except ValueError as exc:
                    problems.append(f"message {key!r} has wrong {{braces}}: {exc}")
                    continue
                if unknown:
                    problems.append(f"message {key!r} uses unknown placeholders {sorted(unknown)}")
        for category in KEYWORD_CATEGORIES:
            if not self.keywords[category]:
                problems.append(f"keywords.{category} is missing or empty")
        if problems:
            raise CatalogError("\n".join(problems))


# =========
# LANGUAGES
# =========
def catalog_path(language: str) -> Path:
    return MESSAGES_DIR / f"bot_messages_{language}.yaml"


def validate_catalog(catalog: Catalog) -> None:
    """Check a catalog against config/assignment_settings.yaml. CatalogError lists every problem."""
    config = get_collection_config()
    catalog.validate(config.task_types, [t for t in config.task_types if not config.is_prompted(t)], config.skipping)


def cross_problems(catalogs: dict[str, Catalog]) -> list[str]:
    """Problems between languages that participants can choose from: every language's keywords
    always work, and one message asks for the language in all of them."""
    union = {c: set().union(*(catalog.keywords[c] for catalog in catalogs.values())) for c in KEYWORD_CATEGORIES}
    problems = keyword_problems(union)
    names = [normalize_reply(catalog.text("language.name")) for catalog in catalogs.values()]
    if len(set(names)) < len(names):
        problems.append("message 'language.name' is the same in two languages")
    if len(language_question(catalogs)) > INTERACTIVE_BODY_LIMIT:
        problems.append(f"message 'language.ask' in all languages together is over {INTERACTIVE_BODY_LIMIT} characters")
    return problems


def language_question(catalogs: dict[str, Catalog]) -> str:
    """language.ask in every language, one under the other."""
    return "\n\n".join(catalog.text("language.ask") for catalog in catalogs.values())


@lru_cache
def _load_catalog(language: str) -> Catalog:
    catalog = Catalog.load(catalog_path(language))
    validate_catalog(catalog)
    return catalog


def get_catalog(language: str | None = None) -> Catalog:
    """The messages in this language, or in the config's default language."""
    return _load_catalog(language or get_collection_config().language.default)


def check_message_files() -> None:
    """Load every available language. CatalogError lists the problems of all of them."""
    problems, catalogs = [], {}
    for language in get_collection_config().language.available:
        try:
            catalogs[language] = get_catalog(language)
        except CatalogError as exc:
            problems += [f"{catalog_path(language).name}: {line}" for line in str(exc).splitlines()]
    if not problems:
        problems = [f"between languages: {problem}" for problem in cross_problems(catalogs)]
    if problems:
        raise CatalogError("Invalid message files (messages/):\n  " + "\n  ".join(problems))
