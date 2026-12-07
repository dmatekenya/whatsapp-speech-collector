"""QC checks (src/qc/checks.py) and the cut-off fitting in scripts/labelling/qc_feature_search.py."""

import math

import numpy as np
import pandas as pd
import pytest

from scripts.labelling.qc_feature_search import (
    fit_logistic,
    fit_rule,
    fit_zones,
    score_frame,
)
from src.qc.checks import (
    DEFAULT_PATH,
    FLAG,
    PASS,
    REVIEW,
    asr_features,
    evaluate,
    load_checks,
    score,
    zone,
)

RULE_LOW = {"type": "rule", "feature": "vad_speech_ratio", "direction": "low", "impute": 0.7}
LOGISTIC = {"type": "logistic", "features": ["a", "b"], "coef": [2.0, -1.0], "intercept": -0.5,
            "center": [1.0, 0.0], "scale": [2.0, 1.0], "impute": [1.0, 3.0]}


# =======
# SCORING
# =======
def test_rule_low_negates_the_feature():
    assert score({"vad_speech_ratio": 0.1}, RULE_LOW) == -0.1


def test_rule_imputes_missing_and_non_finite_values():
    assert score({}, RULE_LOW) == -0.7
    assert score({"vad_speech_ratio": float("nan")}, RULE_LOW) == -0.7


def test_rule_without_impute_gives_no_score():
    assert score({}, {"type": "rule", "feature": "x", "direction": "high"}) is None


def test_logistic_standardises_and_imputes():
    z = -0.5 + 2.0 * (3.0 - 1.0) / 2.0 - 1.0 * (3.0 - 0.0) / 1.0   # b missing -> impute 3.0
    assert score({"a": 3.0}, LOGISTIC) == pytest.approx(1 / (1 + math.exp(-z)))


def test_unknown_model_type():
    with pytest.raises(ValueError):
        score({}, {"type": "forest"})


# =====
# ZONES
# =====
@pytest.mark.parametrize(("value", "expected"), [(0.9, FLAG), (0.8, FLAG), (0.5, REVIEW), (0.2, REVIEW), (0.1, PASS)])
def test_zone_boundaries(value, expected):
    assert zone(value, {"flag_at": 0.8, "pass_below": 0.2}) == expected


def test_missing_cut_offs_and_scores_mean_review():
    assert zone(0.99, {"flag_at": None, "pass_below": 0.2}) == REVIEW
    assert zone(0.01, {"flag_at": 0.8, "pass_below": None}) == REVIEW
    assert zone(None, {"flag_at": 0.8, "pass_below": 0.2}) == REVIEW


def test_evaluate_combined_drop():
    checks = {
        "targets": {
            "no_speech": {"model": RULE_LOW, "zones": {"flag_at": -0.05, "pass_below": -0.3}},
            "unusable_speech": {"model": {"type": "rule", "feature": "cer", "direction": "high", "impute": 0.1},
                                "zones": {"flag_at": 0.8, "pass_below": 0.3}},
        },
        "combined_drop": {"targets": ["no_speech", "unusable_speech"]},
    }
    silent = evaluate({"vad_speech_ratio": 0.0, "cer": 0.1}, checks)
    assert silent["no_speech"]["zone"] == FLAG and silent["combined_drop"]["zone"] == FLAG
    good = evaluate({"vad_speech_ratio": 0.9, "cer": 0.1}, checks)
    assert good["combined_drop"]["zone"] == PASS
    unsure = evaluate({"vad_speech_ratio": 0.9, "cer": 0.5}, checks)
    assert unsure["combined_drop"]["zone"] == REVIEW
    assert unsure["combined_drop"]["score"] == 0.5


def test_shipped_config_loads_and_scores():
    checks = load_checks(DEFAULT_PATH)
    features = {name: 0.5 for t in checks["targets"].values() for name in t["features"]}
    result = evaluate(features, checks)
    assert set(result) == set(checks["targets"]) | {"combined_drop"}
    assert all(r["zone"] in (FLAG, REVIEW, PASS) for r in result.values())


# ============
# ASR FEATURES
# ============
def test_asr_features_sentence():
    f = asr_features("Moni, muli bwanji?", -0.3, 2.0, "sentence", "Moni muli bwanji")
    assert f["word_count"] == 3 and f["words_per_second"] == 1.5
    assert f["cer"] == 0 and f["wer"] == 0 and f["is_sentence"] == 1
    assert f["logprob_missing"] == 0 and f["empty_transcript"] == 0


def test_asr_features_long_form_and_empty():
    f = asr_features("", None, 10.0, "free_speech")
    assert f["logprob_missing"] == 1 and f["avg_logprob"] is None
    assert f["empty_transcript"] == 1 and f["compression_ratio"] is None
    assert f["cer"] is None and f["is_sentence"] == 0


def test_asr_features_skip_cer_for_prompts_with_digits():
    f = asr_features("zaka makumi awiri", -0.2, 2.0, "sentence", "zaka 20")
    assert f["cer"] is None and f["wer"] is None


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
