"""Make the bot's Chichewa message file from the translators' spreadsheet.

    uv run python -m scripts.build_chichewa_messages messages/bot_messages_en_nya.csv
    uv run python -m scripts.build_chichewa_messages messages/bot_messages_en_nya.csv --write

The CSV is the Google Sheet bot_messages_en_nya, tab messages, downloaded as is.
Without --write it only reports. With --write it makes messages/bot_messages_ny.yaml:
the keys of messages/bot_messages_en.yaml, in the same order, with the texts of the
CSV's chichewa column. Keywords are copied from the English file, and so are spaces
at the start or end of a text, which Google Sheets drops. The CSV's comments aren't
copied.

It stops, writing nothing, if a key is missing, unknown or repeated, a text is empty,
its placeholders differ from the English, or it is over WhatsApp's limit, and then runs
the checks the bot runs at startup. It only warns if the English in the CSV and in the
English file differ, or the number of * or lines does.
"""

import argparse
import csv
import json
import re
import sys
from dataclasses import dataclass, field
from pathlib import Path
from typing import Any

import yaml

from src.config import PROJECT_ROOT
from src.conversation.messages import (
    MESSAGES_DIR,
    Catalog,
    CatalogError,
    catalog_path,
    cross_problems,
    placeholders,
    text_limits,
    validate_catalog,
)
from src.tasks.config import get_collection_config

LANGUAGE = "ny"
COLUMNS = ("key", "english", "chichewa")
COPIED = ("meta", "keywords")  # sections that aren't in the spreadsheet
# Control characters and unusual line breaks, which YAML would change or refuse.
UNWRITABLE = "[\x00-\x08\x0b-\x1f\x7f-\x9f\u2028\u2029\ufeff]"
HEADER = """\
# ==================================
# BOT MESSAGES (CHICHEWA, GENERATED)
# ==================================
# Don't edit this file by hand: the next build replaces it. It is made by
# scripts/build_chichewa_messages.py from the translators' Google Sheet bot_messages_en_nya (tab
# messages) and bot_messages_en.yaml. To change a text, edit the Sheet, download it and run the script.
"""


@dataclass
class Build:
    data: dict[str, Any] = field(default_factory=dict)
    texts: dict[str, str] = field(default_factory=dict)  # key -> Chichewa text
    problems: list[str] = field(default_factory=list)
    warnings: list[str] = field(default_factory=list)


# =====
# TEXTS
# =====
def flatten(data: dict[str, Any]) -> dict[str, str]:
    """Every text by its path; variants are numbered from 1: prompt.image_caption[1]."""
    texts: dict[str, str] = {}

    def walk(node: Any, path: str) -> None:
        if isinstance(node, dict):
            for name, child in node.items():
                walk(child, f"{path}.{name}" if path else str(name))
        elif isinstance(node, list):
            for number, child in enumerate(node, start=1):
                walk(child, f"{path}[{number}]")
        else:
            texts[path] = str(node)

    walk({name: section for name, section in data.items() if name not in COPIED}, "")
    return texts


def _unflatten(node: Any, texts: dict[str, str], path: str = "") -> Any:
    """The same structure as the English node, with these texts."""
    if isinstance(node, dict):
        return {name: _unflatten(child, texts, f"{path}.{name}" if path else str(name)) for name, child in node.items()}
    if isinstance(node, list):
        return [_unflatten(child, texts, f"{path}[{number}]") for number, child in enumerate(node, start=1)]
    return texts[path]


def _with_edges_of(english: str, text: str) -> str:
    """text with the spaces and line breaks the English has at its start and end."""
    start = english[: len(english) - len(english.lstrip())]
    return start + text + english[len(english.rstrip()) :]


def _clean(cell: str | None) -> str:
    return (cell or "").replace("\r\n", "\n").replace("\r", "\n").strip()


# =====
# BUILD
# =====
def _text_problems(key: str, english: str, chichewa: str, limits: dict[str, int]) -> list[str]:
    if not chichewa:
        return ["the Chichewa text is empty"]
    problems = []
    try:
        ours, theirs = placeholders(chichewa), placeholders(english)
        if theirs - ours:
            problems.append("missing " + ", ".join(f"{{{name}}}" for name in sorted(theirs - ours)))
        if ours - theirs:
            problems.append("not in the English: " + ", ".join(f"{{{name}}}" for name in sorted(ours - theirs)))
    except ValueError as exc:
        problems.append(f"wrong {{braces}}: {exc}")
    if re.search(UNWRITABLE, chichewa):
        problems.append("contains an invisible control character; type the text again in the Sheet")
    limit = limits.get(re.sub(r"\[\d+\]$", "", key))
    if limit is not None and len(chichewa) > limit:
        problems.append(f"{len(chichewa)} characters; WhatsApp allows {limit}")
    return problems


def _text_warnings(english: str, csv_english: str, chichewa: str) -> list[str]:
    warnings = []
    if csv_english != english.strip():
        warnings.append("the English in the CSV isn't the English the bot uses; check the translation")
    if chichewa.count("*") != english.count("*"):
        warnings.append(f"{chichewa.count('*')} * for bold, the English has {english.count('*')}")
    lines, expected = chichewa.count("\n") + 1, english.strip().count("\n") + 1
    if lines != expected:
        warnings.append(f"{lines} lines, the English has {expected}")
    return warnings


def build(csv_path: Path, english: dict[str, Any]) -> Build:
    """Check the CSV and make the Chichewa messages. data is only complete without problems."""
    result = Build()
    try:
        with csv_path.open(newline="", encoding="utf-8-sig") as handle:
            reader = csv.DictReader(handle)
            rows, columns = list(reader), reader.fieldnames or []
    except (OSError, UnicodeDecodeError, csv.Error) as exc:
        result.problems.append(f"can't read the CSV: {exc}")
        return result
    missing = [name for name in COLUMNS if name not in columns]
    if missing:
        result.problems.append(f"the CSV has no column {', '.join(missing)}")
        return result

    expected = flatten(english)
    limits = text_limits(get_collection_config().skipping)
    seen: dict[str, int] = {}
    for number, row in enumerate(rows, start=2):  # as in the spreadsheet: row 1 is the header
        key, csv_english, chichewa = (_clean(row[name]) for name in COLUMNS)
        if not (key or csv_english or chichewa):
            continue
        where = f"row {number}, {key or '(no key)'}"
        if key not in expected:
            result.problems.append(f"{where}: unknown key")
            continue
        if key in seen:
            result.problems.append(f"{where}: repeated, already in row {seen[key]}")
            continue
        seen[key] = number
        text_problems = _text_problems(key, expected[key], chichewa, limits)
        result.problems += [f"{where}: {problem}" for problem in text_problems]
        result.warnings += [f"{where}: {w}" for w in _text_warnings(expected[key], csv_english, chichewa) if chichewa]
        result.texts[key] = _with_edges_of(expected[key], chichewa)
    result.problems += [f"no row, {key}: missing" for key in expected if key not in seen]
    if result.problems:
        return result

    translated = _unflatten({k: v for k, v in english.items() if k not in COPIED}, result.texts)
    result.data = {name: translated.get(name, section) for name, section in english.items()}
    result.data["meta"] = {**english.get("meta", {}), "language": LANGUAGE}
    # The bot's own checks, so that a file written here always passes at startup.
    catalogs = {LANGUAGE: Catalog(result.data), "en": Catalog(english)}
    try:
        for catalog in catalogs.values():
            validate_catalog(catalog)
        result.problems += [f"with the English file: {problem}" for problem in cross_problems(catalogs)]
    except CatalogError as exc:
        result.problems += str(exc).splitlines()
    return result


# ====
# FILE
# ====
def _scalar(value: Any, indent: str) -> str:
    """Quoted on one line, or a | block for several lines, as in the English file."""
    if not isinstance(value, str):
        return json.dumps(value)
    body = value.removesuffix("\n")
    lines = body.split("\n")
    if value.endswith("\n") and body and not lines[0].startswith(" ") and not body.endswith("\n"):
        return "|\n" + "\n".join(f"{indent}  {line}" if line else "" for line in lines)
    return json.dumps(value, ensure_ascii=False)


def _lines(node: dict[Any, Any], indent: str = "") -> list[str]:
    lines = []
    for name, value in node.items():
        key = json.dumps(name) if yaml.safe_load(str(name)) != name else name
        if isinstance(value, dict):
            lines += [f"{indent}{key}:", *_lines(value, indent + "  ")]
        elif isinstance(value, list):
            lines += [f"{indent}{key}:", *(f"{indent}  - {_scalar(item, indent + '  ')}" for item in value)]
        else:
            lines.append(f"{indent}{key}: {_scalar(value, indent)}")
    return lines


def render(data: dict[str, Any]) -> str:
    """The YAML file, read back to make sure it says exactly this."""
    text = HEADER + "\n" + "\n".join(_lines(data)) + "\n"
    if yaml.safe_load(text) != data:
        raise RuntimeError("the generated YAML doesn't read back as the same messages")
    return text


# ===
# CLI
# ===
def main(argv: list[str] | None = None) -> int:
    parser = argparse.ArgumentParser(description=__doc__.splitlines()[0])
    parser.add_argument("csv", type=Path, help="the spreadsheet, downloaded as CSV")
    parser.add_argument("--write", action="store_true", help="write the message file (default: only report)")
    args = parser.parse_args(argv)

    english = yaml.safe_load(catalog_path("en").read_text(encoding="utf-8"))
    result = build(args.csv, english)
    for warning in result.warnings:
        print(f"warning: {warning}")
    if result.problems:
        print(f"{len(result.problems)} problem(s), nothing written:")
        for problem in result.problems:
            print(f"  {problem}")
        return 1

    output = MESSAGES_DIR / f"bot_messages_{LANGUAGE}.yaml"
    text = render(result.data)
    try:
        before = flatten(yaml.safe_load(output.read_text(encoding="utf-8")) or {})
    except (OSError, yaml.YAMLError, AttributeError):
        before = {}  # none yet, or damaged: it is replaced as a whole
    changed = [key for key, value in result.texts.items() if before.get(key) != value]
    print(f"{len(result.texts)} texts, no problems, {len(result.warnings)} warning(s).")
    print(f"Changed since the current file: {len(changed)}" + (f" ({', '.join(changed)})" if before and changed else ""))
    if not args.write:
        print("Nothing written. Add --write to make the file.")
        return 0
    output.write_text(text, encoding="utf-8")
    print(f"Written: {output.relative_to(PROJECT_ROOT) if output.is_relative_to(PROJECT_ROOT) else output}")
    return 0


if __name__ == "__main__":
    sys.exit(main())
