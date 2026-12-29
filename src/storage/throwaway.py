"""Checks before a script empties tables: only the local test database will do.

Two checks, because settings can say one thing and the connection another:
refuse_unless_throwaway before connecting, refuse_unless_connected_to_throwaway
on the connection itself, before any TRUNCATE.
"""

import ipaddress
import sys

from sqlalchemy import Connection, text
from sqlalchemy.orm import Session

THROWAWAY_DB = "speech_collector_test"
LOCAL_HOSTS = ("localhost", "127.0.0.1", "::1")


def refuse_unless_throwaway(database: str, host: str) -> None:
    """Exit unless this is the test database's name, on this machine."""
    if database != THROWAWAY_DB:
        sys.exit(f"Refusing to run on database {database!r}: only {THROWAWAY_DB} may be emptied.")
    # A path is a Unix socket, which is always on this machine.
    if host not in LOCAL_HOSTS and not host.startswith("/"):
        sys.exit("Refusing to run: the Postgres host isn't local.")


def refuse_unless_connected_to_throwaway(connection: Connection | Session) -> None:
    """Exit unless the server says this connection is to the local test database."""
    database, address = connection.execute(
        text("SELECT current_database(), host(inet_server_addr())")
    ).one()
    if database != THROWAWAY_DB:
        sys.exit(f"Refusing to run: connected to database {database!r}, not {THROWAWAY_DB}.")
    # No address: a Unix socket.
    if address is not None and not ipaddress.ip_address(address).is_loopback:
        sys.exit("Refusing to run: connected to a Postgres server that isn't local.")
