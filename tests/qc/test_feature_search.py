"""Cut-off fitting and models of scripts/labelling/qc_feature_search.py (needs the analysis extra)."""

import numpy as np
import pytest

pd = pytest.importorskip("pandas")
pytest.importorskip("sklearn")

from scripts.labelling.qc_feature_search import (
    fit_logistic,
    fit_rule,
    fit_zones,
    score_frame,
)
from src.qc.checks import score


# ========
# CUT-OFFS
# ========
def test_fit_zones_meets_criteria_on_separable_scores():
    s = np.array([0.1] * 20 + [0.9] * 10)
    y = np.array([0] * 20 + [1] * 10)
    z = fit_zones(s, y, precision=0.95, miss=0.05)
    assert z["flag_at"] <= 0.9 and z["pass_below"] > 0.1
    assert z["pass_below"] <= z["flag_at"]


def test_fit_zones_leaves_flag_empty_when_precision_unreachable():
    rng = np.random.default_rng(0)
    s = rng.random(200)
    y = (rng.random(200) < 0.3).astype(int)   # scores carry no information
    z = fit_zones(s, y, precision=0.95, miss=0.05)
    assert z["flag_at"] is None


def test_fit_zones_needs_enough_flagged_clips():
    s = np.array([0.1] * 30 + [0.9] * 3)
    y = np.array([0] * 30 + [1] * 3)
    assert fit_zones(s, y, precision=0.95, miss=0.05)["flag_at"] is None


# ==========================
# SEARCH MODELS MATCH CHECKS
# ==========================
def test_fitted_models_score_the_same_in_checks_and_the_search():
    rng = np.random.default_rng(1)
    X = pd.DataFrame({"a": rng.normal(size=60), "b": rng.normal(size=60)})
    X.loc[3, "b"] = np.nan
    y = (X.a + rng.normal(scale=0.5, size=60) > 0).astype(int).to_numpy()
    for model in (fit_rule(X, y, "a"), fit_logistic(X, y, ["a", "b"])):
        vectorised = score_frame(model, X)
        one_by_one = [score(row, model) for row in X.to_dict("records")]
        assert np.allclose(vectorised, one_by_one)
