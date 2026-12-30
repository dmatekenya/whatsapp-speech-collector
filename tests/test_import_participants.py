import csv
from datetime import date
from pathlib import Path

import pytest
from sqlalchemy import select

from src.importers.framework import ImportReport, run_import
from src.importers.participants import ParticipantImporter
from src.registry.participants import normalize_phone
from src.storage import db
from src.storage.models import Enrollment, Participant

HEADER = ["name", "phone_number", "age", "sex", "district", "first_language", "accent"]
TODAY = date(2026, 10, 17)

# Fake people and numbers only; never the real batch files.
ALICE = ["Alice Banda", "+265 888 72 15 91", "34", "f", "Zomba", "Chichewa", "southern"]
BEN = ["Ben Phiri", "0999 123 456", "41", "M", "Lilongwe", "Chichewa", "central"]
CARO = ["Caro Test", "+1 415 523 8886", "29", "F", "  Blantyre  ", "English", ""]
DAN = ["Dan Mwale", "0888 111 222", "55", "M", "Mzuzu", "Tumbuka", "northern"]


# =======
# HELPERS
# =======
def write_csv(tmp_path: Path, name: str, rows: list[list[str]], header: list[str] = HEADER) -> Path:
    path = tmp_path / name
    # CRLF like the real exports.
    with path.open("w", newline="", encoding="utf-8") as handle:
        writer = csv.writer(handle, lineterminator="\r\n")
        writer.writerow(header)
        writer.writerows(rows)
    return path


def run(path: Path, batch: str | None = None, **kwargs: bool) -> ImportReport:
    importer = ParticipantImporter.from_file(path, batch=batch)
    importer.today = TODAY
    return run_import(importer, path, db.get_sync_sessionmaker(), **kwargs)


def participants() -> list[Participant]:
    with db.get_sync_sessionmaker()() as session:
        return list(session.scalars(select(Participant).order_by(Participant.id)))


# =============
# PHONE NUMBERS
# =============
@pytest.mark.parametrize("raw", ["+265 888 72 15 91", "0888721591", "888721591", "+265888721591"])
def test_malawi_numbers_normalize_to_e164(raw: str) -> None:
    assert normalize_phone(raw, "MW", ["265", "1"]) == "+265888721591"


def test_us_test_number_allowed_with_plus_one() -> None:
    assert normalize_phone("+1 415 523 8886", "MW", ["265", "1"]) == "+14155238886"


@pytest.mark.parametrize(
    "raw",
    [
        "12345",  # too short
        "0888 72 15 9",  # missing a digit
        "(415) 523-8886",  # US number without +1 is read as Malawian: rejected, not guessed
        "not a number",
        "+44 20 7946 0958",  # valid UK number, but +44 isn't allowed
    ],
)
def test_invalid_numbers_rejected(raw: str) -> None:
    with pytest.raises(ValueError) as error:
        normalize_phone(raw, "MW", ["265", "1"])
    assert "4155238886" not in str(error.value) and "88872159" not in str(error.value)


# ======
# IMPORT
# ======
def test_ids_assigned_with_defaults_and_unique_across_files(clean_db: None, tmp_path: Path) -> None:
    first = run(write_csv(tmp_path, "batch_one.csv", [ALICE, BEN]))
    second = run(write_csv(tmp_path, "batch_two.csv", [CARO, DAN]))

    assert first.ok and second.ok, (first.render(), second.render())
    rows = participants()
    assert [p.participant_id for p in rows] == ["P0001", "P0002", "P0003", "P0004"]
    alice, ben, caro, _ = rows
    assert alice.phone_number == "+265888721591"
    assert ben.phone_number == "+265999123456"
    assert caro.phone_number == "+14155238886"
    assert alice.status == "active" and alice.is_test is False
    assert alice.batch == "batch_one" and caro.batch == "batch_two"
    assert alice.enrolled_on == TODAY
    assert alice.source_file == "batch_one.csv"
    assert alice.attributes == {
        "age": 34,
        "sex": "F",
        "district": "Zomba",
        "first_language": "Chichewa",
        "accent": "southern",
    }
    assert caro.attributes["district"] == "Blantyre"
    assert "accent" not in caro.attributes  # blank values aren't stored


def test_reimport_is_idempotent_and_matches_by_phone(clean_db: None, tmp_path: Path) -> None:
    path = write_csv(tmp_path, "batch.csv", [ALICE, BEN])
    run(path)
    before = [(p.participant_id, p.updated_at) for p in participants()]

    again = run(path)

    assert again.ok
    assert again.counts["unchanged"] == 2 and again.counts["new"] == 0
    assert [(p.participant_id, p.updated_at) for p in participants()] == before

    # Same people, numbers written differently, one attribute changed.
    alice = ["Alice Banda", "0888721591", "35", "F", "Zomba", "Chichewa", "southern"]
    changed = run(write_csv(tmp_path, "batch_fix.csv", [alice, BEN]))

    assert changed.counts["updated"] == 1 and changed.counts["unchanged"] == 1
    rows = participants()
    assert [p.participant_id for p in rows] == ["P0001", "P0002"]
    assert rows[0].attributes["age"] == 35
    assert rows[0].batch == "batch" and rows[0].source_file == "batch.csv"  # kept


def test_reimport_keeps_the_bot_language_they_chose(clean_db: None, tmp_path: Path) -> None:
    run(write_csv(tmp_path, "batch.csv", [ALICE]))
    with db.get_sync_sessionmaker().begin() as session:
        session.scalar(select(Participant)).bot_language = "ny"
    older = [*ALICE[:2], "35", *ALICE[3:]]
    assert run(write_csv(tmp_path, "batch_fix.csv", [older])).counts["updated"] == 1
    assert participants()[0].bot_language == "ny"


def test_batch_option_replaces_the_file_name(clean_db: None, tmp_path: Path) -> None:
    # A batch column value wins for its row; --batch fills the rest instead of the file name.
    header = [*HEADER, "batch"]
    path = write_csv(tmp_path, "cohort_03.csv", [[*ALICE, ""], [*BEN, "testers"]], header=header)

    report = run(path, batch="pilot")

    assert report.ok, report.render()
    alice, ben = participants()
    assert (alice.batch, ben.batch) == ("pilot", "testers")
    assert alice.source_file == "cohort_03.csv"  # the file is still recorded

    # Like the other defaults, it is for new participants only: a re-import with another
    # --batch leaves existing participants' batch as it was.
    again = run(write_csv(tmp_path, "cohort_03_fix.csv", [ALICE, CARO]), batch="pilot-2")
    assert again.ok and again.counts["new"] == 1
    assert [p.batch for p in participants()] == ["pilot", "testers", "pilot-2"]


def test_batch_option_on_the_command_line(
    clean_db: None, tmp_path: Path, monkeypatch: pytest.MonkeyPatch,
) -> None:
    from scripts.import_participants import main
    from src.registry.welcome import get_welcome_config

    welcome = get_welcome_config()
    monkeypatch.setattr(
        "src.registry.welcome.get_welcome_config",
        lambda: welcome.model_copy(update={"send_on_import": False}),
    )
    path = write_csv(tmp_path, "cohort_04.csv", [ALICE])
    with pytest.raises(SystemExit) as done:
        main([str(path), "--batch", "  pilot  "])
    assert done.value.code == 0
    assert [p.batch for p in participants()] == ["pilot"]  # spaces trimmed

    with pytest.raises(SystemExit) as refused:
        main([str(path), "--batch", " "])
    assert refused.value.code == 2  # argparse: an empty batch is refused


@pytest.mark.parametrize(
    ("batch", "round_name", "expected_cap"),
    [
        ("round1", "round1", 60),
        ("pilot", "pilot", 80),
        ("pilot", "round1", 80),
        ("other-cohort", "pilot", 60),
    ],
)
def test_new_participant_lifetime_cap_follows_batch(
    clean_db: None, tmp_path: Path, batch: str, round_name: str, expected_cap: int,
) -> None:
    from scripts.import_participants import main

    path = write_csv(tmp_path, "new_participant.csv", [ALICE])
    with pytest.raises(SystemExit) as done:
        main([str(path), "--batch", batch, "--round", round_name, "--no-send-welcome"])
    assert done.value.code == 0

    (participant,) = participants()
    assert participant.batch == batch
    assert participant.lifetime_cap_minutes == expected_cap
    with db.get_sync_sessionmaker()() as session:
        enrollment = session.scalars(select(Enrollment)).one()
        assert enrollment.participant_id == participant.participant_id
        assert enrollment.round == round_name


def test_ids_copy_written_and_original_untouched(clean_db: None, tmp_path: Path) -> None:
    path = write_csv(tmp_path, "test_participants.csv", [ALICE, BEN])
    original = path.read_bytes()

    report = run(path, write_ids=True)

    assert path.read_bytes() == original
    copy = tmp_path / "test_participants_imported.csv"
    assert any(str(copy) in note for note in report.notes)
    with copy.open(newline="") as handle:
        rows = list(csv.DictReader(handle))
    assert [row["participant_id"] for row in rows] == ["P0001", "P0002"]
    assert rows[0]["name"] == "Alice Banda"

    # Re-importing the copy matches by participant_id: nothing new.
    again = run(copy)
    assert again.counts["unchanged"] == 2 and again.counts["new"] == 0
    assert len(participants()) == 2


def test_validation_errors_reported_without_pii(clean_db: None, tmp_path: Path) -> None:
    rows = [
        ["Young Person", "0888 300 400", "17", "F", "Zomba", "Chichewa", ""],
        ["Odd Age", "0888 300 401", "abc", "M", "Zomba", "Chichewa", ""],
        ["Bad Sex", "0888 300 402", "30", "X", "Zomba", "Chichewa", ""],
        ["Bad Phone", "0888 72 15 9", "30", "F", "Zomba", "Chichewa", ""],
        ["", "0888 300 404", "30", "F", "Zomba", "Chichewa", ""],
    ]

    report = run(write_csv(tmp_path, "bad.csv", rows))

    issues = {(issue.row, issue.column) for issue in report.errors}
    assert issues == {
        (2, "age"),
        (3, "age"),
        (4, "sex"),
        (5, "phone_number"),
        (6, "name"),
    }
    rendered = report.render()
    assert "must be at least 18" in rendered
    assert "nothing imported" in rendered
    for secret in ("Young Person", "Bad Phone", "300 400", "88872159"):
        assert secret not in rendered
    assert participants() == []


def test_one_invalid_row_rolls_back_whole_file(clean_db: None, tmp_path: Path) -> None:
    bad_ben = ["Ben Phiri", "0999 123 456", "41", "M", "Lilongwe", "Chichewa", "central"]
    bad_ben[2] = "200"

    report = run(write_csv(tmp_path, "mixed.csv", [ALICE, bad_ben, CARO]))

    assert not report.ok
    assert participants() == []
    # No IDs were consumed: the next good import still starts at P0001.
    run(write_csv(tmp_path, "good.csv", [ALICE]))
    assert [p.participant_id for p in participants()] == ["P0001"]


def test_dry_run_writes_nothing(clean_db: None, tmp_path: Path) -> None:
    path = write_csv(tmp_path, "batch.csv", [ALICE, BEN])

    report = run(path, dry_run=True, write_ids=True)

    assert report.ok and report.counts["new"] == 2
    assert "would assign 2 new ID(s), starting at P0001" in report.render()
    assert participants() == []
    assert not (tmp_path / "batch_imported.csv").exists()


def test_duplicates_and_unknown_ids_in_file_are_errors(clean_db: None, tmp_path: Path) -> None:
    same_phone = ["Alice Again", "0888721591", "34", "F", "Zomba", "Chichewa", ""]
    report = run(write_csv(tmp_path, "dupes.csv", [ALICE, same_phone]))
    assert [(i.row, i.column) for i in report.errors] == [(3, "phone_number")]

    header = ["participant_id", *HEADER]
    report = run(write_csv(tmp_path, "ids.csv", [["P0099", *ALICE]], header=header))
    assert [(i.row, i.column) for i in report.errors] == [(2, "participant_id")]
    assert participants() == []


def test_unknown_columns_flagged_and_kept(clean_db: None, tmp_path: Path) -> None:
    header = [*HEADER, "Village "]
    report = run(write_csv(tmp_path, "extra.csv", [[*ALICE, "Chinamwali"]], header=header))

    assert report.ok
    assert [(w.row, w.column) for w in report.warnings] == [(1, "village")]
    assert participants()[0].attributes["extra"] == {"village": "Chinamwali"}


def test_missing_required_column_is_an_error(clean_db: None, tmp_path: Path) -> None:
    header = [column for column in HEADER if column != "phone_number"]
    rows = [[value for column, value in zip(HEADER, ALICE) if column != "phone_number"]]

    report = run(write_csv(tmp_path, "no_phone.csv", rows, header=header))

    assert any(i.row == 1 and i.column == "phone_number" for i in report.errors)
    assert participants() == []


# ==============
# PRIMARY DEVICE
# ==============
DEVICE_HEADER = [*HEADER, "primary_device_type", "primary_device_brand", "primary_device_model"]


def test_primary_device_is_stored_in_attributes(clean_db: None, tmp_path: Path) -> None:
    rows = [
        [*ALICE, "phone", "Tecno", "Spark 10"],
        [*BEN, "TABLET", " Samsung ", "Galaxy  Tab A9"],  # any case; spaces normalised
        [*CARO, "", "", ""],  # all optional
    ]
    report = run(write_csv(tmp_path, "devices.csv", rows, header=DEVICE_HEADER))

    assert report.ok
    alice, ben, caro = participants()
    assert alice.attributes["primary_device_type"] == "phone"
    assert alice.attributes["primary_device_brand"] == "Tecno"
    assert alice.attributes["primary_device_model"] == "Spark 10"
    assert ben.attributes["primary_device_type"] == "tablet"
    assert ben.attributes["primary_device_brand"] == "Samsung"
    assert ben.attributes["primary_device_model"] == "Galaxy Tab A9"
    assert not {"primary_device_type", "primary_device_brand", "primary_device_model"} & set(caro.attributes)
    assert "primary_device_type" in report.render()  # counted per value, to spot typos


def test_unknown_device_type_is_an_error(clean_db: None, tmp_path: Path) -> None:
    report = run(write_csv(tmp_path, "bad_device.csv", [[*ALICE, "laptop", "HP", "Probook"]], header=DEVICE_HEADER))

    assert {(issue.row, issue.column) for issue in report.errors} == {(2, "primary_device_type")}
    assert "must be one of phone, tablet, computer" in report.render()
    assert participants() == []


def test_example_file_imports_cleanly(clean_db: None) -> None:
    path = Path(__file__).resolve().parent.parent / "data" / "participants.example.csv"
    report = run(path, dry_run=True)
    assert report.ok and report.counts["new"] == 4, report.render()
