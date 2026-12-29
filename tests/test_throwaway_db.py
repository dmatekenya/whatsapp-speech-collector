"""The simulators empty tables, so they only ever run on the local test database."""

from unittest.mock import MagicMock

import pytest

from scripts import chat_simulator, simulate_task_bank
from src.config import get_settings
from src.storage import db
from src.storage.throwaway import (
    THROWAWAY_DB,
    refuse_unless_connected_to_throwaway,
    refuse_unless_throwaway,
)

REAL = "speech_collector"


# ======
# CHECKS
# ======
@pytest.mark.parametrize("host", ["localhost", "127.0.0.1", "::1", "/tmp"])
def test_the_local_test_database_is_accepted(host: str) -> None:
    refuse_unless_throwaway(THROWAWAY_DB, host)


@pytest.mark.parametrize(
    ("database", "host"),
    [(REAL, "localhost"), ("other_test", "localhost"), ("", "localhost"),
     (THROWAWAY_DB, "db.example.com"), (THROWAWAY_DB, "10.0.0.5"), (THROWAWAY_DB, "")],
)  # fmt: skip
def test_other_databases_and_hosts_are_refused(database: str, host: str) -> None:
    with pytest.raises(SystemExit, match="Refusing"):
        refuse_unless_throwaway(database, host)


def connected_to(database: str, address: str | None) -> MagicMock:
    connection = MagicMock()
    connection.__enter__.return_value = connection
    connection.execute.return_value.one.return_value = (database, address)
    return connection


@pytest.mark.parametrize("address", [None, "127.0.0.1", "::1"])
def test_a_connection_to_the_local_test_database_is_accepted(address: str | None) -> None:
    refuse_unless_connected_to_throwaway(connected_to(THROWAWAY_DB, address))


@pytest.mark.parametrize(("database", "address"), [(REAL, "127.0.0.1"), (REAL, None), (THROWAWAY_DB, "10.0.0.5")])
def test_a_connection_to_anything_else_is_refused(database: str, address: str | None) -> None:
    with pytest.raises(SystemExit, match="Refusing"):
        refuse_unless_connected_to_throwaway(connected_to(database, address))


def test_the_check_on_a_real_connection(clean_db: None) -> None:
    with db.get_sync_sessionmaker()() as session:
        refuse_unless_connected_to_throwaway(session)


# ==========
# SIMULATORS
# ==========
def statements(connection: MagicMock) -> str:
    return " ".join(str(call.args[0]) for call in connection.execute.call_args_list)


# POSTGRES_DB set to the test database once let --database <the real one> through.
@pytest.mark.parametrize("configured", [REAL, THROWAWAY_DB])
def test_simulators_refuse_the_real_database_before_connecting(configured: str, monkeypatch: pytest.MonkeyPatch) -> None:
    connect = MagicMock()
    settings = get_settings().model_copy(update={"postgres_db": configured})
    monkeypatch.setattr(chat_simulator, "REAL_DB", configured)
    monkeypatch.setattr(simulate_task_bank, "get_settings", lambda: settings)
    monkeypatch.setattr(simulate_task_bank, "create_engine", connect)
    monkeypatch.setattr("sys.argv", ["simulate_task_bank", "--database", REAL])
    with pytest.raises(SystemExit, match="Refusing"):
        chat_simulator._configure(REAL)
    with pytest.raises(SystemExit, match="Refusing"):
        simulate_task_bank.main()
    connect.assert_not_called()


def test_chat_simulator_never_truncates_another_connected_database(monkeypatch: pytest.MonkeyPatch) -> None:
    connection = connected_to(REAL, "127.0.0.1")
    monkeypatch.setattr(chat_simulator, "get_sync_sessionmaker", lambda: lambda: connection)
    with pytest.raises(SystemExit, match="Refusing"):
        chat_simulator.reset("P0006")
    assert "current_database" in statements(connection) and "TRUNCATE" not in statements(connection)


def test_task_bank_simulator_never_truncates_another_connected_database(monkeypatch: pytest.MonkeyPatch) -> None:
    connection = connected_to(REAL, "127.0.0.1")
    engine = MagicMock()
    engine.connect.return_value = connection
    settings = get_settings().model_copy(update={"postgres_db": REAL, "postgres_host": "localhost"})
    monkeypatch.setattr(simulate_task_bank, "get_settings", lambda: settings)
    monkeypatch.setattr(simulate_task_bank, "create_engine", lambda url: engine)
    monkeypatch.setattr(simulate_task_bank, "Session", lambda **kwargs: connection)
    monkeypatch.setattr("sys.argv", ["simulate_task_bank"])
    with pytest.raises(SystemExit, match="Refusing"):
        simulate_task_bank.main()
    assert "current_database" in statements(connection) and "TRUNCATE" not in statements(connection)
