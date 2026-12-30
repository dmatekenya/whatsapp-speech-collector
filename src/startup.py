"""Checks before the API or the worker starts.

    python -m src.startup

Exits with the list of problems, rather than a stack trace, if a bot message file
is invalid. The API runs it when it loads; rq loads our code only when a job
arrives, so docker-compose runs it before the worker.
"""

import sys

from src.conversation.messages import CatalogError, check_message_files


def check_or_exit() -> None:
    try:
        check_message_files()
    except CatalogError as exc:
        sys.exit(f"Can't start. {exc}")


if __name__ == "__main__":
    check_or_exit()
