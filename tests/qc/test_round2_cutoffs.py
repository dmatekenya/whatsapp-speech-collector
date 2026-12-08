"""Round-2 cut-offs in scripts/labelling/qc_checks_round2.py (needs the analysis extra)."""

import numpy as np
import pandas as pd
import pytest

pytest.importorskip("pandas")
pytest.importorskip("sklearn")

from scripts.labelling.qc_checks_round2 import (
    BEYOND,
    CLEAN,
    MIN_EVIDENCE,
    NOTICEABLE,
    agreement_zones,
    band_edges,
    band_of,
    fit_agreement,
    fit_flag,
    fit_pass,
    fit_review_only,
    fit_three,
    metrics,
    zones_of,
)
from src.qc.checks import FLAG, PASS, REVIEW


def scores():
    # 20 clean clips at 0.0-0.19, 5 borderline clips at 0.5 (2 problems), 10 problems at 0.9+.
    s = np.concatenate([np.arange(20) / 100, [0.5] * 5, 0.9 + np.arange(10) / 100])
    y = np.array([0] * 20 + [1, 1, 0, 0, 0] + [1] * 10)
    return s, y


# ====
# FLAG
# ====
def test_flag_is_the_most_permissive_cut_meeting_precision():
    s, y = scores()
    assert 0.5 < fit_flag(s, y, 0.95) <= 0.9


def test_flag_never_flags_forbidden_clips():
    s, y = scores()
    forbid = np.zeros(len(s), dtype=bool)
    forbid[-1] = True                      # the highest-scoring clip is a pilot clip
    assert fit_flag(s, y, 0.9, forbid=forbid) is None


# ====
# PASS
# ====
def test_pass_keeps_the_recall():
    s, y = scores()
    t = fit_pass(s, y, 0.95)
    assert y[s < t].sum() <= 0.05 * y.sum()
    assert 0.19 < t <= 0.5                 # passes all clean clips, none of the borderline ones


# =====
# THREE
# =====
def test_three_zones_put_borderline_clips_in_review():
    s, y = scores()
    z = zones_of(s, fit_three(s, y, np.ones(len(s), dtype=bool), 0.95, 0.95, 1.0))
    assert set(z[20:25]) == {REVIEW} and set(z[:20]) == {PASS} and set(z[25:]) == {FLAG}


def test_review_limit_raises_the_pass_cut_and_says_so():
    s, y = scores()
    pilot = np.ones(len(s), dtype=bool)
    cut = fit_three(s, y, pilot, 0.95, 0.95, 0.05)    # 5 of 35 in review is over 5%
    assert cut["recall_limited"]
    assert metrics(y, zones_of(s, cut), pilot)["pilot_review_load"] <= 0.05


# =========
# AGREEMENT
# =========
def test_agreement_flags_only_when_both_checks_flag():
    a = np.array([0.9, 0.9, 0.1, 0.1])
    b = np.array([0.9, 0.1, 0.9, 0.1])
    z = agreement_zones(a, b, {"a_at": 0.5, "b_at": 0.5})
    assert list(z) == [FLAG, REVIEW, REVIEW, PASS]


def test_agreement_fit_meets_criteria_on_separable_data():
    rng = np.random.default_rng(0)
    y = np.array([0] * 80 + [1] * 20)
    a = np.where(y == 1, 0.8, 0.2) + rng.normal(0, 0.05, 100)
    b = np.where(y == 1, 0.7, 0.3) + rng.normal(0, 0.05, 100)
    cut = fit_agreement(a, b, y, np.ones(100, dtype=bool), 0.95, 0.95, 0.10)
    assert cut["criteria_met"]
    m = metrics(y, agreement_zones(a, b, cut), np.ones(100, dtype=bool))
    assert m["flag_precision"] >= 0.95 and m["recall"] >= 0.95


# ===========
# REVIEW ONLY
# ===========
def test_review_only_never_flags_and_keeps_the_recall():
    s, y = scores()
    cut = fit_review_only(s, y, np.ones(len(s), dtype=bool), 0.80, 1.0)
    z = zones_of(s, cut)
    assert cut["flag_at"] is None and FLAG not in set(z)
    assert metrics(y, z, np.ones(len(s), dtype=bool))["recall"] >= 0.80


def test_review_only_respects_the_review_limit():
    s, y = scores()
    pilot = np.ones(len(s), dtype=bool)
    cut = fit_review_only(s, y, pilot, 0.95, 0.20)    # 17 of 35 needed for recall 0.95
    assert cut["recall_limited"]
    assert metrics(y, zones_of(s, cut), pilot)["pilot_review_load"] <= 0.20


# =====
# BANDS
# =====
def snr_clips():
    # 200 clips, SNR 80 down to 1 dB; the noisiest 40 (SNR <= 16.5) are 75% usable.
    snr = np.linspace(80, 1, 200)
    usable = np.ones(200)
    usable[160:][::4] = 0
    return pd.DataFrame({"level_snr_db": snr, "usable": usable})


def test_bands_start_where_usability_drops_and_end_where_evidence_runs_out():
    sp = snr_clips()
    e = band_edges(sp, "level_snr_db", "low")
    assert e["noticeable_at"] == sp.level_snr_db[160]
    assert e["beyond_at"] == np.sort(sp.level_snr_db)[MIN_EVIDENCE - 1]
    bands = band_of(sp.level_snr_db, e)
    assert bands[0] == CLEAN and bands[170] == NOTICEABLE and bands[-1] == BEYOND
    assert (bands == BEYOND).sum() == MIN_EVIDENCE - 1


def test_bands_follow_the_direction_of_a_high_is_noisy_feature():
    sp = snr_clips().assign(noise_floor_dbfs=lambda f: -f.level_snr_db)
    e = band_edges(sp, "noise_floor_dbfs", "high")
    bands = band_of(sp.noise_floor_dbfs, e)
    assert bands[0] == CLEAN and bands[-1] == BEYOND
