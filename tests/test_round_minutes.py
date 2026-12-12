"""scripts/payments/round_minutes.py: which clips count, the flags, and the minutes per speaker."""

import importlib.util
from datetime import UTC, datetime, timedelta
from pathlib import Path

from sqlalchemy import select, update

from src.storage import db
from src.storage.models import (
    Assignment,
    Enrollment,
    InboundMessage,
    Participant,
    QcResult,
    Recording,
    TaskSession,
    Transcript,
)
from src.tasks import bank
from tests.conftest import add_participant

SCRIPT = Path(__file__).resolve().parents[1] / "scripts" / "payments" / "round_minutes.py"
spec = importlib.util.spec_from_file_location("round_minutes", SCRIPT)
rm = importlib.util.module_from_spec(spec)
spec.loader.exec_module(rm)

T0 = datetime(2026, 11, 11, 8, 0, tzinfo=UTC)


# =======
# HELPERS
# =======
def row(**values) -> dict:
    """One clip as the query returns it: a 60-second scored image clip by default."""
    base = {"recording_id": 1, "participant_id": "P0001", "prompt_type": "image", "duration_s": 60.0,
            "wav_path": "x.wav", "qc_tier3": None, "qc_tier3_reason": None, "qc_scored": True, "cer": None,
            "length_ratio": None, "has_digits": None, "word_count": 40, "compression_ratio": 1.5}  # fmt: skip
    return {**base, **values}


def sentence(cer: float, length_ratio: float = 1.0, has_digits: bool = False, **values) -> dict:
    return row(prompt_type="sentence", cer=cer, length_ratio=length_ratio, has_digits=has_digits, **values)


# =====
# FLAGS
# =====
def test_sentence_flag_and_reason() -> None:
    assert not rm.flag(sentence(0.40), 40.0)["flag_sentence"]
    mismatch = rm.flag(sentence(0.41, length_ratio=0.9), 40.0)
    assert mismatch["flag_sentence"] and mismatch["sentence_reason"] == "mismatch"
    stopped = rm.flag(sentence(0.9, length_ratio=0.5), 40.0)
    assert stopped["flag_sentence"] and stopped["sentence_reason"] == "stopped_early"
    assert not rm.flag(sentence(0.9, has_digits=True), 40.0)["flag_sentence"]
    assert not rm.flag(row(cer=0.9), 40.0)["flag_sentence"]  # not a sentence


def test_no_speech_flag() -> None:
    assert rm.flag(row(compression_ratio=0.684), 40.0)["flag_no_speech"]
    assert not rm.flag(row(compression_ratio=0.685), 40.0)["flag_no_speech"]
    assert rm.flag(row(word_count=0, compression_ratio=None, duration_s=5.1), 40.0)["flag_no_speech"]
    assert not rm.flag(row(word_count=0, compression_ratio=None, duration_s=5.0), 40.0)["flag_no_speech"]
    assert not rm.flag(row(word_count=None, compression_ratio=None, qc_scored=False), 40.0)["flag_no_speech"]


def test_noise_flag_supervisor_and_band() -> None:
    assert rm.flag(row(), 16.1)["flag_extreme_noise"]
    assert not rm.flag(row(), 16.2)["flag_extreme_noise"]
    assert not rm.flag(row(), None)["flag_extreme_noise"]
    assert rm.flag(row(qc_tier3="reject", qc_tier3_reason="noise"), 40.0)["supervisor_reject"]
    assert not rm.flag(row(qc_tier3="accept"), 40.0)["supervisor_reject"]
    assert [rm.band(v) for v in (None, 30.0, 29.5, 16.2, 16.1)] == ["", "clean", "noticeable", "noticeable", "beyond"]


def test_counted_statuses_match_the_bot() -> None:
    assert rm.COUNTED_STATUSES == bank.COUNTED_STATUSES


# ========
# SPEAKERS
# ========
def test_each_clip_counts_once_under_the_first_category() -> None:
    clips = [
        rm.flag(row(recording_id=1), 40.0),                                                         # clean
        rm.flag(sentence(0.9, recording_id=2, qc_tier3="reject", qc_tier3_reason="other"), 10.0),  # all four
        rm.flag(sentence(0.9, recording_id=3, compression_ratio=0.5), 40.0),                        # + no speech
        rm.flag(row(recording_id=4, compression_ratio=0.5), 10.0),                                  # + noise
        rm.flag(row(recording_id=5), 10.0),                                                         # noise only
        rm.flag(sentence(0.9, recording_id=6, qc_tier3="accept"), 10.0),                            # accepted
        rm.flag(row(recording_id=7, qc_tier3="accept", compression_ratio=0.5), 10.0),               # accepted
    ]  # fmt: skip
    (s,) = rm.speakers(clips)
    assert list(s) == rm.SPEAKER_FIELDS
    assert s == {"participant_id": "P0001", "recorded": 7.0, "supervisor_rejected": 1.0, "wrong_sentence": 1.0,
                 "wrong_sentence_supervisor_accepted": 1.0, "no_speech": 1.0, "extreme_noise": 1.0,
                 "total_rejected": 4.0, "accepted": 3.0, "pay_mwk": 2100, "check_before_paying": True}  # fmt: skip


def test_rows_add_up_after_rounding() -> None:
    clips = [rm.flag(row(recording_id=1, duration_s=10.0), 40.0),
             rm.flag(row(recording_id=2, duration_s=10.0, compression_ratio=0.5), 40.0)]
    (s,) = rm.speakers(clips)
    assert (s["recorded"], s["no_speech"], s["accepted"], s["pay_mwk"]) == (0.33, 0.17, 0.16, 112)
    assert s["accepted"] == round(s["recorded"] - s["total_rejected"], 2)


def test_check_before_paying_rules() -> None:
    clean = [rm.flag(row(recording_id=i), 40.0) for i in range(1, 21)]                 # 20 min
    noisy = [rm.flag(row(recording_id=30 + i), 10.0) for i in range(3)]
    (s,) = rm.speakers(clean + noisy)                                                   # 3 of 23 = 13%
    assert not s["check_before_paying"] and s["accepted"] == 20.0
    (s,) = rm.speakers(clean + noisy + [rm.flag(row(recording_id=40), 10.0)])
    assert s["check_before_paying"]                                                     # 4 of 24 = 17%
    many = [rm.flag(row(recording_id=i), 40.0) for i in range(1, 101)]                 # 100 min
    six = [rm.flag(sentence(0.9, recording_id=200 + i), 40.0) for i in range(6)]
    (s,) = rm.speakers(many + six)                                                      # 6 of 106 = 5.7%
    assert s["total_rejected"] / s["recorded"] < rm.CHECK_SHARE_ABOVE and s["check_before_paying"]
    accepted = [rm.flag(sentence(0.9, recording_id=200 + i, qc_tier3="accept"), 40.0) for i in range(6)]
    (s,) = rm.speakers(many + accepted)
    assert not s["check_before_paying"] and s["wrong_sentence_supervisor_accepted"] == 6.0


def test_selection_has_only_rejected_clips_of_marked_speakers() -> None:
    marked = [rm.flag(row(recording_id=1, participant_id="P0001"), 40.0),
              rm.flag(sentence(0.9, recording_id=2, participant_id="P0001", length_ratio=0.3), 12.0),
              rm.flag(sentence(0.9, recording_id=3, participant_id="P0001", qc_tier3="accept"), 40.0)]
    other = [rm.flag(row(recording_id=i, participant_id="P0002"), 40.0) for i in range(4, 14)]
    other.append(rm.flag(row(recording_id=14, participant_id="P0002", compression_ratio=0.5), 40.0))
    clips = marked + other
    picked = rm.selection(clips, rm.speakers(clips), "main/cohort-1")
    assert picked == [{"listen_no": 1, "recording_id": 2, "group": "sentence+extreme_noise", "verdict": "",
                       "reason": "", "level_snr_db": 12.0, "band": "beyond", "task_type": "sentence",
                       "source": "main/cohort-1"}]  # fmt: skip
    assert list(picked[0]) == rm.SELECTION_FIELDS


# ========
# DATABASE
# ========
def clip(participant_id: str, enrollment_id: int, *, assignment_status: str = "recorded", current: bool = True,
         **columns) -> int:
    """A stored, assigned recording in a session of the given enrollment."""
    with db.get_sync_sessionmaker()() as session:
        n = session.query(InboundMessage).count() + 1
        inbound = InboundMessage(message_sid=f"wamid.M{n}", sender="+265991000001", message_type="audio",
                                 raw_payload={}, status="processed")  # fmt: skip
        task_session = TaskSession(participant_id=participant_id, task_type="sentence", status="completed", size=10,
                                   started_at=T0, ended_at=T0, enrollment_id=enrollment_id)  # fmt: skip
        session.add_all([inbound, task_session])
        session.flush()
        assignment = Assignment(participant_id=participant_id, prompt_type="sentence", session_id=task_session.id,
                                position=1, status=assignment_status, expires_at=T0 + timedelta(days=1))  # fmt: skip
        session.add(assignment)
        session.flush()
        recording = Recording(inbound_message_id=inbound.id, participant_id=participant_id,
                              assignment_id=assignment.id, enrollment_id=enrollment_id, wav_path=f"R{n}.wav",
                              status=columns.pop("status", "stored"), qc_status=columns.pop("qc_status", "accepted"),
                              duration_s=6.0, **columns)  # fmt: skip
        session.add(recording)
        session.flush()
        if current:
            assignment.recording_id = recording.id
        session.commit()
        return recording.id


def result(recording_id: int, cer: float, created_at: datetime) -> None:
    with db.get_sync_sessionmaker()() as session:
        transcript = Transcript(recording_id=recording_id, source="asr", model_key="whisper_b", text="moni")
        session.add(transcript)
        session.flush()
        session.add(QcResult(recording_id=recording_id, transcript_id=transcript.id, stage="asr", cer=cer,
                             word_count=1, compression_ratio=1.0, has_digits=False, length_ratio=1.0, band=4,
                             band_reason="all_ok", metrics_version="1", thresholds_version="t",
                             created_at=created_at))  # fmt: skip
        session.commit()


def enrollment_of(participant_id: str) -> int:
    with db.get_sync_sessionmaker()() as session:
        return session.scalar(select(Enrollment.id).where(Enrollment.participant_id == participant_id))


def test_fetch_counts_what_the_bot_counts(clean_db: None) -> None:
    add_participant("P0001", "+265991000001")
    add_participant("P0002", "+265991000002")
    with db.get_sync_engine().begin() as conn:
        conn.execute(update(Participant).where(Participant.participant_id == "P0002").values(is_test=True))
    real, test = enrollment_of("P0001"), enrollment_of("P0002")

    counted = clip("P0001", real)
    accepted_assignment = clip("P0001", real, assignment_status="accepted")
    result(counted, 0.2, T0)
    result(counted, 0.7, T0 + timedelta(hours=1))                     # the latest result is used
    clip("P0001", real, qc_status="rejected")                         # rejected at arrival
    clip("P0001", real, duplicate_of_recording_id=counted)            # duplicate
    clip("P0001", real, status="failed")                              # not stored
    clip("P0001", real, current=False)                                # replaced by a retake
    clip("P0001", real, assignment_status="expired")                  # assignment not counted
    clip("P0002", test)                                               # test participant

    with db.get_sync_engine().connect() as conn:
        rows = rm.fetch(conn, "pilot")
        assert rm.fetch(conn, "cohort-1") == []
    assert [r["recording_id"] for r in rows] == [counted, accepted_assignment]
    assert rows[0]["cer"] == 0.7 and rows[0]["qc_scored"] and not rows[1]["qc_scored"]
    assert set(rows[0]) == {"recording_id", "participant_id", "prompt_type", "duration_s", "wav_path", "qc_tier3",
                            "qc_tier3_reason", "qc_scored", "cer", "length_ratio", "has_digits", "word_count",
                            "compression_ratio"}  # fmt: skip

