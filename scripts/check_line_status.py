"""Check which contact numbers are active, using Twilio Lookup Line Status.

Nobody is messaged or called. The input file is never changed. Two files are
written next to it:

  <input>-line-status.csv   copy of the contacts with the new columns
  line-status-results.csv   one row per number checked (so no number is paid for twice)

New columns: line_status, line_checked_at, contact_order
  contact_order 1 = try first     (reachable, active)
                2 = try later     (unreachable, unknown)
                3 = not priority  (inactive, invalid_format)
                blank = not checked yet

Without --run it only counts numbers and estimates the cost.

Credentials (environment): TWILIO_API_KEY + TWILIO_API_SECRET, or
TWILIO_ACCOUNT_SID + TWILIO_AUTH_TOKEN.

Examples:
  uv run --env-file .env scripts/check_line_status.py contacts.csv
  uv run --env-file .env scripts/check_line_status.py contacts.csv --sample 50 --run
  uv run --env-file .env scripts/check_line_status.py contacts.csv --district kasungu --run
  uv run --env-file .env scripts/check_line_status.py contacts.csv --recheck unreachable unknown --run
"""

import argparse
import base64
import csv
import json
import os
import random
import re
import subprocess
import sys
import time
import urllib.error
import urllib.request
from collections import Counter
from concurrent.futures import ThreadPoolExecutor
from datetime import datetime, timezone
from pathlib import Path

# ========
# SETTINGS
# ========

LOOKUP_URL = "https://lookups.twilio.com/v2/PhoneNumbers/%2B{number}?Fields=line_status"
PRICE_USD = 0.007  # per lookup, Twilio list price (Aug 2026)
WORKERS = 5
CHUNK_SIZE = 50
MAX_TRIES = 5

CONTACT_ORDER = {
    "reachable": "1",
    "active": "1",
    "unreachable": "2",
    "unknown": "2",
    "inactive": "3",
    "invalid_format": "3",
}
NEW_COLUMNS = ["line_status", "line_checked_at", "contact_order"]
RESULT_COLUMNS = ["phone_number", "line_status", "error_code", "line_checked_at"]


class StopRun(Exception):
    """A problem that would affect every number, such as wrong credentials."""


# =============
# PHONE NUMBERS
# =============


def normalize(raw: str) -> str | None:
    """Return a Malawi mobile number as 265XXXXXXXXX, or None if it isn't one."""
    text = re.sub(r"\.0+$", "", raw.strip())  # Excel sometimes adds .0
    if re.search(r"[^\d\s()+\-.]", text):
        return None
    digits = re.sub(r"\D", "", text)
    digits = re.sub(r"^00", "", digits)
    if digits.startswith("265"):
        digits = digits[3:]
    digits = re.sub(r"^0", "", digits)
    return f"265{digits}" if re.fullmatch(r"[89]\d{8}", digits) else None


def network(number: str) -> str:
    """Guess the network from the prefix."""
    return "TNM" if number[3] == "8" else "Airtel"


# =============
# TWILIO LOOKUP
# =============


def auth_header() -> str:
    pairs = [
        ("TWILIO_API_KEY", "TWILIO_API_SECRET"),
        ("TWILIO_ACCOUNT_SID", "TWILIO_AUTH_TOKEN"),
    ]
    for user_var, password_var in pairs:
        user, password = os.getenv(user_var), os.getenv(password_var)
        if user and password:
            token = base64.b64encode(f"{user}:{password}".encode()).decode()
            return f"Basic {token}"
    sys.exit("Twilio credentials not found in the environment (see the top of this script).")


def look_up(number: str, auth: str) -> dict | None:
    """Return a result row, or None if the lookup failed and should be retried later."""
    request = urllib.request.Request(
        LOOKUP_URL.format(number=number), headers={"Authorization": auth}
    )
    for attempt in range(MAX_TRIES):
        try:
            with urllib.request.urlopen(request, timeout=30) as response:
                body = json.load(response)
            break
        except urllib.error.HTTPError as error:
            if error.code in (401, 403):
                raise StopRun(
                    f"Twilio refused the request (HTTP {error.code}). "
                    "Check the credentials and that Line Status is enabled."
                ) from None
            if error.code != 429 and error.code < 500:
                return None
        except (urllib.error.URLError, TimeoutError, ConnectionError, ValueError):
            pass
        if attempt < MAX_TRIES - 1:
            time.sleep(2**attempt + random.random())
    else:
        return None

    line = body.get("line_status") or {}
    status = str(line.get("status") or "unknown").lower()
    return {
        "phone_number": number,
        "line_status": status if status in CONTACT_ORDER else "unknown",
        "error_code": line.get("error_code") or "",
        "line_checked_at": datetime.now(timezone.utc).strftime("%Y-%m-%dT%H:%M:%SZ"),
    }


# =====
# FILES
# =====


def read_csv(path: Path) -> tuple[list[str], list[dict]]:
    with path.open(newline="", encoding="utf-8-sig") as file:
        reader = csv.DictReader(file)
        return list(reader.fieldnames or []), list(reader)


def load_results(path: Path) -> dict[str, dict]:
    """Latest result per number."""
    return {row["phone_number"]: row for row in read_csv(path)[1]} if path.exists() else {}


def append_results(path: Path, rows: list[dict]) -> None:
    is_new = not path.exists()
    with path.open("a", newline="", encoding="utf-8") as file:
        writer = csv.DictWriter(file, RESULT_COLUMNS)
        if is_new:
            writer.writeheader()
        writer.writerows(rows)


def write_contacts(
    path: Path, columns: list[str], rows: list[dict], phone_column: str, results: dict
) -> None:
    columns = [c for c in columns if c not in NEW_COLUMNS] + NEW_COLUMNS
    temporary = path.with_suffix(".tmp.csv")
    with temporary.open("w", newline="", encoding="utf-8") as file:
        writer = csv.DictWriter(file, columns, extrasaction="ignore")
        writer.writeheader()
        for row in rows:
            number = normalize(row[phone_column] or "")
            result = results.get(number, {}) if number else {"line_status": "invalid_format"}
            status = result.get("line_status", "")
            writer.writerow(
                row
                | {
                    "line_status": status,
                    "line_checked_at": result.get("line_checked_at", ""),
                    "contact_order": CONTACT_ORDER.get(status, ""),
                }
            )
    temporary.replace(path)


def stop_if_not_ignored(paths: list[Path]) -> None:
    """Inside a git repo, refuse to write phone numbers to files git would track."""
    for path in paths:
        try:
            code = subprocess.run(
                ["git", "check-ignore", "-q", path.name], cwd=path.parent, capture_output=True
            ).returncode
        except FileNotFoundError:
            return  # git not installed
        if code == 1:  # 0 = ignored, 128 = not a git repo
            sys.exit(f"{path.name} is not git-ignored. Add its folder to .gitignore first.")


# ====
# MAIN
# ====


def parse_args() -> argparse.Namespace:
    parser = argparse.ArgumentParser(
        description=__doc__, formatter_class=argparse.RawDescriptionHelpFormatter
    )
    parser.add_argument("contacts", type=Path, help="contacts CSV")
    parser.add_argument("--phone-column", default="phone_number")
    parser.add_argument("--district-column", default="district")
    parser.add_argument("--district", nargs="+", help="only check these districts")
    parser.add_argument("--sample", type=int, help="check a random N numbers per network")
    parser.add_argument(
        "--recheck", nargs="+", default=[], choices=["unreachable", "unknown", "inactive"],
        help="check numbers again that had this status",
    )
    parser.add_argument("--run", action="store_true", help="do the paid lookups")
    return parser.parse_args()


def pick_numbers(rows: list[dict], args: argparse.Namespace, results: dict) -> list[str]:
    """Unique valid numbers to check now, after the district and sample filters."""
    districts = {d.strip().lower() for d in args.district or []}
    numbers = []
    for row in rows:
        if districts and (row[args.district_column] or "").strip().lower() not in districts:
            continue
        if number := normalize(row[args.phone_column] or ""):
            numbers.append(number)
    numbers = sorted(set(numbers))

    if args.sample:
        rng = random.Random(1)  # same sample every time, so a rerun continues it
        rng.shuffle(numbers)
        numbers = [
            number
            for name in ("Airtel", "TNM")
            for number in [n for n in numbers if network(n) == name][: args.sample]
        ]
    return [
        n for n in numbers if n not in results or results[n]["line_status"] in args.recheck
    ]


def run_lookups(numbers: list[str], results: dict, results_path: Path) -> None:
    auth = auth_header()
    failed = 0
    with ThreadPoolExecutor(WORKERS) as pool:
        for start in range(0, len(numbers), CHUNK_SIZE):
            chunk = numbers[start : start + CHUNK_SIZE]
            futures = [pool.submit(look_up, number, auth) for number in chunk]
            found, stop = [], None
            for future in futures:
                try:
                    if row := future.result():
                        found.append(row)
                except StopRun as error:
                    stop = error
            append_results(results_path, found)  # saved after every chunk
            results.update({row["phone_number"]: row for row in found})
            if stop:
                raise stop
            failed += len(chunk) - len(found)
            print(f"  {start + len(chunk):,} of {len(numbers):,} done")
            if not found:
                raise StopRun("Every lookup in the last batch failed, so the run stopped.")
    if failed:
        print(f"{failed:,} lookups failed; run the same command again to retry them.")


def print_summary(numbers: set[str], results: dict) -> None:
    counts = Counter(
        (results[n]["line_status"], network(n)) for n in numbers if n in results
    )
    print(f"\n{'status':<14}{'Airtel':>8}{'TNM':>8}{'order':>7}")
    for status, order in CONTACT_ORDER.items():
        if status != "invalid_format":
            airtel, tnm = counts[status, "Airtel"], counts[status, "TNM"]
            print(f"{status:<14}{airtel:>8,}{tnm:>8,}{order:>7}")


def main() -> None:
    args = parse_args()
    if args.sample is not None and args.sample < 1:
        sys.exit("--sample must be 1 or more.")
    if not args.contacts.exists():
        sys.exit(f"File not found: {args.contacts}")
    columns, rows = read_csv(args.contacts)
    needed = [args.phone_column] + ([args.district_column] if args.district else [])
    if missing := [c for c in needed if c not in columns]:
        sys.exit(f"Column not found: {', '.join(missing)}\nColumns: {', '.join(columns)}")

    folder = args.contacts.resolve().parent
    results_path = folder / "line-status-results.csv"
    output_path = folder / f"{args.contacts.stem}-line-status.csv"
    results = load_results(results_path)

    all_numbers = {n for row in rows if (n := normalize(row[args.phone_column] or ""))}
    invalid = sum(normalize(row[args.phone_column] or "") is None for row in rows)
    to_check = pick_numbers(rows, args, results)

    print(f"Rows in file:             {len(rows):,}")
    print(f"Rows with invalid number: {invalid:,}")
    print(f"Unique valid numbers:     {len(all_numbers):,}")
    print(f"Already checked:          {len(all_numbers & results.keys()):,}")
    print(f"To check now:             {len(to_check):,}")
    print(f"Estimated cost:           ${len(to_check) * PRICE_USD:,.2f}")

    if not args.run:
        print("\nDry run: nothing sent to Twilio, no files written. Add --run to start.")
        return

    stop_if_not_ignored([results_path, output_path])
    problem = None
    if to_check:
        print()
        try:
            run_lookups(to_check, results, results_path)
        except StopRun as error:
            problem = error
    write_contacts(output_path, columns, rows, args.phone_column, results)
    print_summary(all_numbers, results)
    print(f"\nSaved {output_path.name}")
    if problem:
        sys.exit(f"\nStopped early: {problem}")


if __name__ == "__main__":
    main()
