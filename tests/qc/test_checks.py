"""QC checks (src/qc/checks.py): scoring, zones and ASR features."""

import math

import pytest

from src.qc.checks import (
    DEFAULT_PATH,
    FLAG,
    PASS,
    REVIEW,
    agreement_zone,
    any_of,
    asr_features,
    calibrate,
    evaluate,
    load_checks,
    noise_band,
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


def test_review_only_check_never_flags():
    assert zone(10.0, {"flag_at": None, "pass_below": 0.2}) == REVIEW
    assert zone(0.1, {"flag_at": None, "pass_below": 0.2}) == PASS


# ===========
# CALIBRATION
# ===========
def test_calibration_maps_the_raw_score_to_a_probability():
    cal = {"mean": 1.0, "std": 2.0, "coef": 3.0, "intercept": -1.0}
    assert calibrate(1.0, cal) == pytest.approx(1 / (1 + math.exp(1.0)))
    assert score({"vad_speech_ratio": 0.1}, RULE_LOW, cal) == pytest.approx(calibrate(-0.1, cal))
    assert calibrate(0.3, None) == 0.3


# =========
# AGREEMENT
# =========
@pytest.mark.parametrize(("a", "b", "expected"), [
    (0.9, 0.9, FLAG), (0.9, 0.1, REVIEW), (0.1, 0.9, REVIEW), (0.1, 0.1, PASS), (0.5, 0.5, FLAG), (None, 0.9, REVIEW),
])
def test_agreement_zone(a, b, expected):
    assert agreement_zone({"signal": a, "asr": b}, {"signal": 0.5, "asr": 0.5}) == expected


def test_any_of():
    assert any_of([PASS, REVIEW, FLAG]) == FLAG
    assert any_of([PASS, REVIEW]) == REVIEW
    assert any_of([PASS, PASS]) == PASS


# ==========
# NOISE BAND
# ==========
SNR_BAND = {"feature": "level_snr_db", "direction": "low", "noticeable_at": 29.5, "beyond_at": 16.2}


@pytest.mark.parametrize(("snr", "expected"), [
    (60.0, "clean"), (29.6, "clean"), (29.5, "noticeable"), (16.2, "noticeable"), (16.1, "beyond_validated"), (None, None),
])
def test_noise_band_low_direction(snr, expected):
    assert noise_band({"level_snr_db": snr}, SNR_BAND) == expected


def test_noise_band_high_direction():
    floor = {"feature": "noise_floor_dbfs", "direction": "high", "noticeable_at": -44.0, "beyond_at": -31.8}
    assert noise_band({"noise_floor_dbfs": -70.0}, floor) == "clean"
    assert noise_band({"noise_floor_dbfs": -40.0}, floor) == "noticeable"
    assert noise_band({"noise_floor_dbfs": -25.0}, floor) == "beyond_validated"


# ========
# EVALUATE
# ========
def test_evaluate_checks_alternative_unusable_and_band():
    config = {
        "checks": {
            "no_speech": {
                "kind": "agreement",
                "components": {"signal": {"model": RULE_LOW}, "asr": {"model": {
                    "type": "rule", "feature": "compression_ratio", "direction": "low", "impute": 1.6}}},
                "cutoffs": {"signal": -0.3, "asr": -1.0},
                "alternative": {"kind": "zones", "model": RULE_LOW, "zones": {"flag_at": -0.05, "pass_below": -0.3}},
            },
            "speaker": {"kind": "zones", "model": {"type": "rule", "feature": "spk_second_s", "direction": "high",
                                                   "impute": 0.0}, "zones": {"flag_at": None, "pass_below": 1.0}},
        },
        "unusable": {"checks": ["no_speech", "speaker"]},
        "descriptors": {"noise_band": SNR_BAND},
    }
    silent = evaluate({"vad_speech_ratio": 0.0, "compression_ratio": 0.5, "level_snr_db": 10.0}, config)
    assert silent["no_speech"]["zone"] == FLAG and silent["no_speech_alternative"]["zone"] == FLAG
    assert silent["unusable"]["zone"] == FLAG and silent["noise_band"] == "beyond_validated"
    two_voices = evaluate({"vad_speech_ratio": 0.9, "compression_ratio": 1.8, "spk_second_s": 3.0}, config)
    assert two_voices["no_speech"]["zone"] == PASS and two_voices["speaker"]["zone"] == REVIEW
    assert two_voices["unusable"]["zone"] == REVIEW and two_voices["noise_band"] is None
    good = evaluate({"vad_speech_ratio": 0.9, "compression_ratio": 1.8, "level_snr_db": 50.0}, config)
    assert good["unusable"]["zone"] == PASS and good["noise_band"] == "clean"


def test_unknown_check_kind():
    with pytest.raises(ValueError):
        evaluate({}, {"checks": {"x": {"kind": "vote"}}})


def test_shipped_config_loads_and_scores():
    config = load_checks(DEFAULT_PATH)
    names = set()
    for check in config["checks"].values():
        for part in [check, *check.get("components", {}).values(), check.get("alternative") or {}]:
            names.update(part.get("features", []))
    result = evaluate({name: 0.5 for name in names} | {"level_snr_db": 40.0}, config)
    assert {"no_speech", "no_speech_alternative", "speaker", "unusable", "noise_band"} <= set(result)
    assert all(result[k]["zone"] in (FLAG, REVIEW, PASS) for k in ("no_speech", "speaker", "unusable"))
    assert config["checks"]["speaker"]["zones"]["flag_at"] is None
    assert "music" in config["dropped"]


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
