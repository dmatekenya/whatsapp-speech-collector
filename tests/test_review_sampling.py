"""Which clips supervisors review: the sampler, its flag rules, the ASR batch hook and the coverage report."""

import csv
import uuid
from collections import Counter
from collections.abc import Callable
from datetime import UTC, date, datetime, timedelta
from pathlib import Path
from typing import Any

import pytest
import yaml
from alembic import command
from alembic.config import Config
from sqlalchemy import inspect, select, text, update

import scripts.asr_batch as asr_cli
import scripts.review_coverage as coverage_cli
import scripts.sample_for_review as cli
from src.qc import review_rules, review_sampling
from src.qc.review_sampling import (
    DEFAULT_PATH,
    ReviewConfigError,
    ReviewSampling,
    SamplingResult,
    load_review_config,
    run_sampling,
)
from src.storage import db
from src.storage.models import (
    Assignment,
    Enrollment,
    InboundMessage,
    Participant,
    QcHumanReview,
    QcResult,
    Recording,
    ReviewItem,
    TaskSession,
    Transcript,
)
from tests.conftest import add_participant

NOW = datetime(2026, 12, 31, 8, 0, tzinfo=UTC)
START = datetime(2026, 12, 1, 8, 0, tzinfo=UTC)
TYPES = ("sentence", "image", "conversation_starter", "free_speech")


# =======
# HELPERS
# =======
@pytest.fixture
def people(clean_db: None) -> None:
    add_participant("P0001", "+265991000001")
    add_participant("P0002", "+265991000002")


def add_clips(
    count: int, task_type: str | None = "sentence", participant_id: str = "P0001", level: int | None = None,
    **fields: Any,
) -> list[int]:  # fmt: skip
    """Stored, accepted clips an hour apart; level also adds the tier-2 result. task_type None: unassigned."""
    ids = []
    with db.get_sync_sessionmaker()() as session:
        for _ in range(count):
            n = session.query(InboundMessage).count() + 1
            inbound = InboundMessage(message_sid=f"wamid.R{n}", sender="+265991000001", message_type="audio",
                                     raw_payload={}, status="processed")  # fmt: skip
            session.add(inbound)
            session.flush()
            assignment_id = None
            if task_type is not None:
                task = TaskSession(participant_id=participant_id, task_type=task_type, status="completed", size=10,
                                   started_at=START, ended_at=START)  # fmt: skip
                session.add(task)
                session.flush()
                assignment = Assignment(participant_id=participant_id, prompt_type=task_type, session_id=task.id,
                                        position=1, status="recorded", expires_at=NOW)  # fmt: skip
                session.add(assignment)
                session.flush()
                assignment_id = assignment.id
            values = {"status": "stored", "qc_status": "accepted", "wav_path": f"{n}.wav", "duration_s": 6.0,
                      "created_at": START + timedelta(hours=n), "qc_tier2": level, **fields}  # fmt: skip
            clip = Recording(inbound_message_id=inbound.id, participant_id=participant_id,
                             assignment_id=assignment_id, **values)  # fmt: skip
            session.add(clip)
            session.flush()
            if level is not None:
                add_level(session, clip.id, level)
            ids.append(clip.id)
        session.commit()
    return ids


def add_level(session: Any, recording_id: int, level: int, version: str = "v1") -> None:
    transcript = Transcript(recording_id=recording_id, source="asr", model_key="whisper_b", text="moni")
    session.add(transcript)
    session.flush()
    session.add(QcResult(recording_id=recording_id, transcript_id=transcript.id, band=level, band_reason=f"cer:{level}",
                         metrics_version="1", thresholds_version=version))  # fmt: skip
    session.flush()


def decide(ids: list[int], decision: str = "accept") -> None:
    with db.get_sync_sessionmaker()() as session:
        for recording_id in ids:
            session.add(QcHumanReview(recording_id=recording_id, decision=decision,
                                      reason_code="noise" if decision == "reject" else None, reviewer_id="4",
                                      reviewer_name="Reviewer", operation_key=uuid.uuid4()))  # fmt: skip
        session.commit()


def config(flags: dict[str, Any] | None = None, escalation: dict[str, int] | None = None, **changes: Any) -> ReviewSampling:
    """The real settings with changes; flags replaces the flag rules (default: none)."""
    raw = yaml.safe_load(DEFAULT_PATH.read_text())["review_sampling"]
    raw["flag_rules"] = flags or {}
    raw["escalation"].update(escalation or {})
    return ReviewSampling.model_validate({**raw, **changes})


def real_rules(*names: str) -> dict[str, Any]:
    rules = yaml.safe_load(DEFAULT_PATH.read_text())["review_sampling"]["flag_rules"]
    return {name: rules[name] for name in names or rules}


def sample(settings: ReviewSampling | None = None, **options: Any) -> SamplingResult:
    return run_sampling(db.get_sync_sessionmaker(), settings or config(), now=options.pop("now", NOW), **options)


def items(**where: Any) -> list[ReviewItem]:
    with db.get_sync_sessionmaker()() as session:
        return list(session.scalars(select(ReviewItem).filter_by(**where).order_by(ReviewItem.id)))


def ids(rows: list[Any]) -> set[int]:
    return {row.recording_id for row in rows}


# ======
# CONFIG
# ======
def test_the_real_config() -> None:
    settings = load_review_config()
    assert set(settings.task_types) == set(TYPES)
    assert (settings.baseline_per_type, settings.baseline_from_first, settings.daily_cap) == (3, 10, 400)
    assert list(settings.flag_rules) == ["arrival_needs_review", "tier2_level"]


@pytest.mark.parametrize(
    ("change", "message"),
    [
        ({"flag_rules": {"speaker": {"kind": "speaker_similarity"}}}, "speaker: unknown kind 'speaker_similarity'"),
        ({"flag_rules": {"speaker": None}}, "speaker: unknown kind None"),
        ({"flag_rules": {"baseline": {"kind": "qc_status", "values": ["accepted"], "priority": 1}}}, "used by the sampler"),
        ({"flag_rules": {"a": {"kind": "qc_status", "values": ["rejected"], "priority": 1}}}, "a: values.0"),
        ({"flag_rules": {"a": {"kind": "qc_status", "values": ["needs_review"]}}}, "a: priority"),
        ({"flag_rules": {"a": {"kind": "qc_status", "values": ["accepted"], "priority": 1, "max_level": 2}}}, "a: max_level"),
        # A disabled rule is checked too.
        ({"flag_rules": {"a": {"kind": "tier2_level", "max_level": 2, "priority_by_level": {1: 1}, "enabled": False}}},
         "no priority for level(s) [2]"),
        ({"flag_rules": {"a": {"kind": "tier2_level", "max_level": 1, "priority_by_level": {1: 1}, "task_types": ["song"]}}},
         "['song'] not in task_types"),
        ({"task_types": ["sentence", "image"]}, "task_types must be"),
        ({"baseline_per_type": 11}, "above baseline_from_first"),
        ({"baseline_per_type": 1}, "above the whole baseline"),
        ({"daily_cap": 5}, "below one speaker's escalation"),
        ({"dayly_cap": 5}, "dayly_cap"),
    ],
)  # fmt: skip
def test_a_bad_config_stops_the_sampler(
    clean_db: None, tmp_path: Path, monkeypatch: pytest.MonkeyPatch, capsys: pytest.CaptureFixture,
    change: dict[str, Any], message: str,
) -> None:  # fmt: skip
    raw = yaml.safe_load(DEFAULT_PATH.read_text())
    raw["review_sampling"].update(change)
    path = tmp_path / "supervision.yaml"
    path.write_text(yaml.safe_dump(raw))
    with pytest.raises(ReviewConfigError) as error:
        load_review_config(path)
    assert message in str(error.value)
    monkeypatch.setattr(cli, "load_review_config", lambda: load_review_config(path))
    assert cli.main([]) == 2
    assert message in capsys.readouterr().err


# ========
# BASELINE
# ========
def test_baseline_tops_up_and_never_goes_above(people: None) -> None:
    first = add_clips(2)
    sample()
    assert ids(items(reason="baseline")) == set(first)  # what there is so far
    later = add_clips(6)
    result = sample()
    rows = items(reason="baseline")
    assert len(rows) == 3 and len(ids(rows) & set(later)) == 1
    assert {(row.rule, row.status, row.priority, row.participant_id, row.task_type) for row in rows} == {
        ("baseline", "open", 2, "P0001", "sentence")
    }
    assert rows[-1].details == {"seed": 20261231, "run_date": "2026-12-31", "run_id": result.run_id}
    assert rows[-1].run_id == result.run_id
    sample()
    assert len(items()) == 3


def test_every_speaker_and_task_type_gets_its_own_baseline(people: None) -> None:
    for pid in ("P0001", "P0002"):
        for task_type in TYPES:
            add_clips(5, task_type, pid)
    assert sample().shortfalls == []
    assert Counter((i.participant_id, i.task_type) for i in items()) == {(p, t): 3 for p in ("P0001", "P0002") for t in TYPES}


def test_clips_already_reviewed_count_toward_the_baseline(people: None) -> None:
    clips = add_clips(8)
    decide(clips[5:7])  # chosen by a supervisor, not by the sampler
    sample()
    assert len(items(reason="baseline")) == 1
    # A baseline clip that is then reviewed isn't counted twice, nor replaced.
    decide([items()[0].recording_id], "reject")
    sample()
    assert [item.status for item in items()] == ["reviewed"]


def test_baseline_draws_only_from_the_first_clips(people: None) -> None:
    clips = add_clips(20)
    for day in range(1, 9):  # different days, so different draws
        sample(config(baseline_per_type=4, baseline_from_first=5), now=NOW + timedelta(days=day))
        assert ids(items()) <= set(clips[:5])
    # The window stays on the first clips as they are reviewed.
    decide([item.recording_id for item in items()][:2])
    sample(config(baseline_per_type=5, baseline_from_first=5), now=NOW + timedelta(days=20))
    assert ids(items()) == set(clips[:5])


def test_the_same_seed_gives_the_same_picks(people: None) -> None:
    add_clips(10)
    picks = [ids(sample(dry_run=True).items) for _ in range(2)]
    assert picks[0] == picks[1]
    others = [ids(sample(config(seed=seed), dry_run=True).items) for seed in range(6)]
    assert any(other != picks[0] for other in others)
    sample()
    assert ids(items()) == picks[0]


def test_rerunning_adds_nothing(people: None) -> None:
    add_clips(6)
    add_clips(2, qc_status="needs_review", qc_reason="low_speech")
    add_clips(2, level=1)
    settings = config(real_rules())
    sample(settings)
    before = [(i.recording_id, i.rule) for i in items()]
    assert sample(settings).items == []
    assert sample(settings, now=NOW + timedelta(days=1)).items == []
    assert [(i.recording_id, i.rule) for i in items()] == before


# ===========
# ELIGIBILITY
# ===========
def test_clips_that_are_never_selected(people: None) -> None:
    add_participant("P0009", "+265991000009")
    with db.get_sync_sessionmaker()() as session:
        session.execute(update(Participant).where(Participant.participant_id == "P0009").values(is_test=True))
        study = Enrollment(participant_id="P0002", study="qc_calibration", round="r1", status="paused")
        session.add(study)
        session.commit()
        study_id = study.id
    good = add_clips(1, level=1)
    flagged = {"qc_status": "needs_review", "qc_reason": "low_speech"}
    add_clips(2, participant_id="P0009", level=1, **flagged)  # test participant
    add_clips(2, level=1, duplicate_of_recording_id=good[0])
    add_clips(2, level=1, qc_status="rejected", qc_reason="too_short")
    add_clips(2, level=1, qc_status="pending")  # the bot is still checking it
    add_clips(2, level=1, status="failed", wav_path=None)
    add_clips(2, participant_id="P0002", level=1, enrollment_id=study_id, **flagged)  # calibration study
    decide(add_clips(1, level=1, **flagged))
    sample(config(real_rules()))
    assert ids(items()) == set(good)


def test_voice_notes_sent_outside_a_session_are_left_out(people: None) -> None:
    # The speaker's earliest clips, and each would be flagged by both rules.
    outside = add_clips(6, None, level=1, qc_status="needs_review", qc_reason="low_speech")
    decide(outside[:4], "reject")
    settings = config(real_rules(), {"min_baseline_reviewed": 3})
    assert sample(settings).items == []

    # They don't count toward the free-speech baseline: it is still three clips.
    talks = add_clips(5, "free_speech")
    sample(settings)
    chosen = ids(items())
    assert len(chosen) == 3 and chosen <= set(talks)
    assert {(item.reason, item.task_type) for item in items()} == {("baseline", "free_speech")}

    # Nor do they arrive through escalation, once the speaker has one.
    decide(list(chosen), "reject")
    sample(settings)
    assert ids(items(reason="escalation")) == set(talks) - chosen
    assert not ids(items()) & set(outside)

    with db.get_sync_sessionmaker()() as session:
        rows = {row["task_type"]: row for row in coverage_cli.coverage_rows(session)}
    assert (rows["free_speech"]["eligible"], rows["free_speech"]["reviewed"]) == (5, 3)


def test_participants_and_since(people: None) -> None:
    mine = add_clips(12)
    add_clips(3, participant_id="P0002")
    with db.get_sync_sessionmaker()() as session:
        session.execute(update(Recording).where(Recording.id.in_(mine[8:])).values(created_at=NOW))
        session.commit()
    sample(participants=["P0001"], since=date(2026, 12, 31))
    # Only recent clips are queued, and still only from the speaker's first ten.
    assert ids(items()) == set(mine[8:10])


# =====
# FLAGS
# =====
def test_flagged_clips_are_queued_once_with_rule_and_priority(people: None) -> None:
    review = add_clips(1, "image", qc_status="needs_review", qc_reason="low_speech")
    low, two, _three = add_clips(1, level=1), add_clips(1, level=2), add_clips(1, level=3)
    settings = config(real_rules(), baseline_per_type=0)
    sample(settings)
    sample(settings)
    found = {i.recording_id: (i.reason, i.rule, i.priority, i.details) for i in items()}
    assert len(items()) == 3
    assert found == {
        review[0]: ("flag", "arrival_needs_review", 1, {"qc_reason": "low_speech"}),
        low[0]: ("flag", "tier2_level", 1, {"band": 1, "band_reason": "cer:1", "thresholds_version": "v1"}),
        two[0]: ("flag", "tier2_level", 2, {"band": 2, "band_reason": "cer:2", "thresholds_version": "v1"}),
    }


def test_details_come_from_the_latest_result(people: None) -> None:
    clip = add_clips(1, level=2)[0]
    with db.get_sync_sessionmaker()() as session:
        add_level(session, clip, 1, "v2")
        session.execute(update(Recording).where(Recording.id == clip).values(qc_tier2=1))
        session.commit()
    sample(config(real_rules("tier2_level"), baseline_per_type=0))
    assert [(i.priority, i.details["band"], i.details["thresholds_version"]) for i in items()] == [(1, 1, "v2")]


def test_a_baseline_clip_flagged_later_has_two_items_and_counts_once(people: None) -> None:
    clips = add_clips(6)
    sample()
    chosen = items()[0].recording_id
    with db.get_sync_sessionmaker()() as session:
        add_level(session, chosen, 1)
        session.execute(update(Recording).where(Recording.id == chosen).values(qc_tier2=1))
        session.commit()
    sample(config(real_rules()))
    assert sorted(i.rule for i in items(recording_id=chosen)) == ["baseline", "tier2_level"]
    assert len(items(reason="baseline")) == 3
    decide([chosen])
    sample(config(real_rules()))
    assert {i.status for i in items(recording_id=chosen)} == {"reviewed"}
    assert len(items(reason="baseline")) == 3 and len(clips) == 6


def test_a_new_rule_of_an_existing_kind_needs_only_config(people: None) -> None:
    add_clips(1, level=1)
    image = add_clips(1, "image", level=1)
    add_clips(1, "image", level=2)
    rule = {"kind": "tier2_level", "max_level": 1, "task_types": ["image"], "priority_by_level": {1: 3}}
    sample(config({"worst_images": rule}, baseline_per_type=0))
    assert [(i.recording_id, i.rule, i.priority) for i in items()] == [(image[0], "worst_images", 3)]


def test_a_new_kind_is_one_evaluator(people: None, monkeypatch: pytest.MonkeyPatch) -> None:
    monkeypatch.setattr(review_rules, "KINDS", dict(review_rules.KINDS))

    class LongClip(review_rules.FlagRule):
        over: float

    @review_rules.evaluator("long_clip", LongClip)
    def long_clip(session: Any, rule: LongClip, eligible: Any) -> list[review_rules.Flagged]:
        rows = session.scalars(
            select(eligible.c.recording_id)
            .join(Recording, Recording.id == eligible.c.recording_id)
            .where(Recording.duration_s > rule.over)
        )
        return [review_rules.Flagged(rid, {}, 4) for rid in rows]

    add_clips(1)
    clip = add_clips(1, duration_s=90.0)
    sample(config({"long": {"kind": "long_clip", "over": 60}}, baseline_per_type=0))
    assert [(i.recording_id, i.rule, i.priority) for i in items()] == [(clip[0], "long", 4)]


def test_disabling_and_cancelling_a_rule(people: None, capsys: pytest.CaptureFixture) -> None:
    rules = real_rules("tier2_level")
    old, reviewed = add_clips(1, level=1), add_clips(1, level=2)
    sample(config(rules, baseline_per_type=0))
    decide(reviewed)
    add_clips(1, level=1)
    rules["tier2_level"]["enabled"] = False
    sample(config(rules, baseline_per_type=0))
    assert {i.recording_id: i.status for i in items()} == {old[0]: "open", reviewed[0]: "reviewed"}

    assert cli.main(["--cancel-rule", "tier2_level", "--dry-run"]) == 0
    assert items(recording_id=old[0])[0].status == "open"
    assert cli.main(["--cancel-rule", "tier2_level"]) == 0
    assert "1 open item(s) cancelled" in capsys.readouterr().out
    assert {i.recording_id: i.status for i in items()} == {old[0]: "cancelled", reviewed[0]: "reviewed"}
    assert cli.main(["--cancel-rule", "tier2"]) == 2  # a typo is not silently "0 cancelled"
    # Switched on again: the cancelled clip isn't queued a second time.
    rules["tier2_level"]["enabled"] = True
    sample(config(rules, baseline_per_type=0))
    assert len(items(recording_id=old[0])) == 1 and len(items()) == 3


# ==========
# ESCALATION
# ==========
def reviewed_baseline(accepted: int, rejected: int) -> None:
    """P0001 with 8 clips of two types, their whole baseline (6) queued, and some decided."""
    add_clips(8)
    add_clips(8, "image")
    sample()
    chosen = [item.recording_id for item in items(reason="baseline")]
    assert len(chosen) == 6
    decide(chosen[:rejected], "reject")
    decide(chosen[rejected : rejected + accepted])


@pytest.mark.parametrize(("accepted", "rejected", "extra"), [(4, 2, 6), (5, 1, 0), (0, 5, 0), (0, 6, 6)])
def test_escalation_needs_enough_reviews_and_rejections(people: None, accepted: int, rejected: int, extra: int) -> None:
    reviewed_baseline(accepted, rejected)
    result = sample()
    rows = items(reason="escalation")
    assert len(rows) == extra
    assert result.escalated == ({"P0001": rejected} if extra else {})
    if extra:
        assert Counter(row.task_type for row in rows) == {"sentence": 3, "image": 3}
        assert rows[0].details["rejected"] == rejected and rows[0].rule == "escalation"
        assert not ids(rows) & ids(items(reason="baseline"))


def test_escalation_happens_once(people: None) -> None:
    reviewed_baseline(3, 3)
    sample()
    decide([item.recording_id for item in items(reason="escalation")], "reject")
    add_clips(5)
    sample(now=NOW + timedelta(days=1))
    assert len(items(reason="escalation")) == 6


def test_rejections_outside_the_baseline_do_not_escalate(people: None) -> None:
    decide(add_clips(8), "reject")
    add_clips(5)
    sample()
    assert items(reason="escalation") == []


# =========
# DAILY CAP
# =========
def test_the_cap_defers_escalation_then_baseline_then_flags(people: None) -> None:
    reviewed_baseline(4, 2)
    add_clips(2, "conversation_starter", level=1)
    add_clips(3, participant_id="P0002")
    settings = lambda cap: config(real_rules(), {"extra_per_type": 1}, daily_cap=cap)  # noqa: E731

    def planned(cap: int) -> tuple[dict[str, int], dict[str, int]]:
        result = sample(settings(cap), dry_run=True)
        return dict(Counter(item.reason for item in result.items)), dict(result.deferred)

    assert planned(400) == ({"flag": 2, "baseline": 3, "escalation": 2}, {})
    assert planned(6) == ({"flag": 2, "baseline": 3}, {"escalation": 2})  # all or nothing per speaker
    assert planned(4) == ({"flag": 2, "baseline": 2}, {"baseline": 1, "escalation": 2})
    # Paused: nothing new.
    assert planned(0) == ({}, {"flag": 2, "baseline": 3, "escalation": 2})
    # The deferred ones come in the next runs.
    for _ in range(3):
        sample(settings(4))
    assert Counter(i.reason for i in items() if i.status == "open") == {"flag": 2, "baseline": 3, "escalation": 2}


# =======
# RUNNING
# =======
def test_items_become_reviewed(people: None) -> None:
    add_clips(3)
    sample()
    first = items()[0]
    decide([first.recording_id])
    assert sample(dry_run=True).marked_reviewed == 1
    assert items()[0].status == "open"
    assert sample().marked_reviewed == 1
    assert [i.status for i in items()] == ["reviewed", "open", "open"]
    assert items()[0].updated_at > first.updated_at


def test_dry_run_writes_nothing_and_reports(people: None, capsys: pytest.CaptureFixture) -> None:
    add_clips(2)
    add_clips(1, "image", qc_status="needs_review", qc_reason="low_speech")
    assert cli.main(["--dry-run"]) == 0
    out = capsys.readouterr().out
    assert items() == []
    assert "DRY RUN" in out and "seed 20261231" in out and "New items: 3" in out
    assert "arrival_needs_review" in out and "has 2; eligible clips not reviewed yet: 2" in out
    assert "+265" not in out and "Test Person" not in out


def test_unknown_participants_are_refused(people: None, capsys: pytest.CaptureFixture) -> None:
    assert cli.main(["--participants", "P0001,P0777"]) == 2
    assert "P0777" in capsys.readouterr().err


def test_two_runs_never_overlap(people: None, capsys: pytest.CaptureFixture) -> None:
    add_clips(3)
    with db.get_sync_sessionmaker()() as other:
        review_sampling._lock(other)
        assert cli.main([]) == 3
        assert "in progress" in capsys.readouterr().err
    assert items() == []
    assert cli.main([]) == 0
    assert len(items()) == 3


# ===============
# AFTER ASR BATCH
# ===============
@pytest.fixture
def batch(people: None, monkeypatch: pytest.MonkeyPatch, tmp_path: Path) -> Callable[..., int]:
    """Run scripts/asr_batch.py with a fake batch that ends with the given status."""
    from src.asr.batch import BatchReport, Selection
    from src.asr.config import get_asr_config

    def run(*args: str, status: str = "completed") -> int:
        report = BatchReport(1, status, 0, 0, 0, 0, 0.0, 0.0, None, "whisper_b", None, None, [])
        monkeypatch.setattr(asr_cli, "select_clips", lambda *a, **k: Selection())
        monkeypatch.setattr(asr_cli, "run_batch", lambda *a, **k: report)
        slot = datetime(2026, 12, 31, 0, 5, tzinfo=UTC)  # 02:05 in Malawi
        assert get_asr_config().schedule.current_slot(slot) is not None
        return asr_cli.main(list(args), transcriber=object(), now=slot)

    return run


@pytest.mark.parametrize(
    ("args", "status", "queued"),
    [
        (["--scheduled"], "completed", 3),
        (["--scheduled"], "partial", 3),
        (["--scheduled"], "failed", 0),
        (["--scheduled", "--no-sampling"], "completed", 0),
        ([], "completed", 0),
    ],
)
def test_only_a_scheduled_batch_samples(batch: Callable[..., int], args: list[str], status: str, queued: int) -> None:
    add_clips(3)
    batch(*args, status=status)
    assert len(items()) == queued


@pytest.mark.parametrize("error", [ReviewConfigError("supervision.yaml: bad"), RuntimeError("boom")])
def test_a_sampling_failure_never_fails_the_batch(
    batch: Callable[..., int], monkeypatch: pytest.MonkeyPatch, caplog: pytest.LogCaptureFixture, error: Exception
) -> None:
    def fail(*args: Any, **kwargs: Any) -> None:
        raise error

    monkeypatch.setattr(review_sampling, "run_sampling", fail)
    monkeypatch.setattr(asr_cli, "setup_logging", lambda: None)
    assert batch("--scheduled") == 0
    assert "Review sampling" in caplog.text


# ===============
# COVERAGE REPORT
# ===============
def test_coverage(people: None, tmp_path: Path, capsys: pytest.CaptureFixture) -> None:
    clips = add_clips(5)
    flagged = add_clips(1, "image", level=1, qc_status="needs_review", qc_reason="low_speech")
    add_clips(1, participant_id="P0002", qc_status="rejected", qc_reason="too_short")
    sample(config(real_rules()))
    assert len(items(recording_id=flagged[0])) == 2  # two rules, one clip
    decide(clips[:2])
    decide(clips[2:3], "reject")

    out = tmp_path / "exports" / "coverage.csv"
    coverage_cli.main(["--out", str(out)])
    with out.open() as handle:
        rows = {(row["participant_id"], row["task_type"]): row for row in csv.DictReader(handle)}
    assert len(rows) == 8
    sentence = rows["P0001", "sentence"]
    assert [sentence[c] for c in coverage_cli.COUNTS] == ["5", "3", "3", "2", "1", "0"]
    assert rows["P0001", "image"]["open_flags"] == "1" and sentence["escalated"] == "no"
    assert {rows["P0002", t]["eligible"] for t in TYPES} == {"0"}
    printed = capsys.readouterr().out
    assert "Totals per batch" in printed and "Test Person" not in printed and "+265" not in printed


# =========
# MIGRATION
# =========
def test_migration_down_and_up(clean_db: None) -> None:
    alembic = Config("alembic.ini")
    engine = db.get_sync_engine()
    with engine.connect() as connection:
        assert connection.scalar(text("SELECT current_database()")) == "speech_collector_test"
    try:
        command.downgrade(alembic, "b7e4a9c2d031")
        assert not inspect(engine).has_table("review_items")
    finally:
        command.upgrade(alembic, "head")
    table = inspect(engine)
    assert {c["name"] for c in table.get_columns("review_items")} == {c.name for c in ReviewItem.__table__.columns}
    assert {i["name"] for i in table.get_indexes("review_items")} >= {i.name for i in ReviewItem.__table__.indexes}
