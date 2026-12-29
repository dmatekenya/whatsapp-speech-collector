"""Bring back prompts that were retired because speakers skipped them.

    uv run python -m scripts.reactivate_prompt S01234 --note "Skipped by mistake in training"

Each prompt becomes active again and its retirement row gets the time and the
note. Earlier skips no longer count toward retiring it; speakers who already
had it still never get it again. A corrected prompt isn't reactivated: import
it as a new prompt. All or nothing: if one ID isn't retired, nothing changes.
"""

import argparse

from src.storage.db import get_sync_sessionmaker
from src.tasks.retirement import reactivate_prompt


def main(argv: list[str] | None = None) -> None:
    parser = argparse.ArgumentParser(description=__doc__.splitlines()[0])
    parser.add_argument("prompt_ids", nargs="+", metavar="PROMPT_ID", help="e.g. S01234")
    parser.add_argument("--note", required=True, help="why it comes back (stored with the retirement)")
    args = parser.parse_args(argv)
    with get_sync_sessionmaker()() as db:
        try:
            for prompt_id in dict.fromkeys(args.prompt_ids):
                retirement = reactivate_prompt(db, prompt_id, args.note)
                print(f"{prompt_id}: active again (retired {retirement.created_at:%Y-%m-%d}, rule: {retirement.rule})")
        except (LookupError, ValueError) as exc:
            db.rollback()
            parser.exit(1, f"{exc}. Nothing was changed.\n")
        db.commit()


if __name__ == "__main__":
    main()
