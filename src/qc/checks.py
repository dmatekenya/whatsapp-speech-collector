"""QC checks from the calibration study: per-clip features in, score and zone per check out.

config/qc_checks.yaml holds, per check, the features, the model (a rule or a logistic model) with
its calibration to a probability, and the cut-offs; it is written by
scripts/labelling/qc_checks_round2.py (docs/studies/qc-calibration/feature-search-report.md).
Two kinds of check:

- zones: one score; flag if score >= flag_at, pass if score < pass_below, otherwise review
  (flag_at null = review-only);
- agreement: one score per component; flag if every component is at or above its cut-off, pass
  if every one is below, otherwise review.

Plus the combined unusable decision and descriptors (the noise band). Pure functions, no
database and no audio: signal features come from src/audio/features.py, speaker features from
src/audio/speakers.py, ASR features from asr_features() below (built on src/qc/metrics.py).

Measurement only for now: nothing in the bot, the worker or the ASR batch calls this.

    from src.qc.checks import load_checks, evaluate
    checks = load_checks()
    evaluate(features, checks)   # {"no_speech": {"zone": "flag", ...}, "noise_band": "clean", ...}
"""

import math
from pathlib import Path
from typing import Any

import yaml

from src.qc import metrics as m

DEFAULT_PATH = Path(__file__).resolve().parents[2] / "config" / "qc_checks.yaml"

FLAG, REVIEW, PASS = "flag", "review", "pass"


# ============
# ASR FEATURES
# ============
def asr_features(
    transcript: str | None,
    avg_logprob: float | None,
    active_seconds: float | None,
    task_type: str | None,
    prompt_text: str | None = None,
) -> dict[str, float | None]:
    """Transcript-based features of one clip, with the tier-2 metric functions.

    avg_logprob is missing for long-form decoding (clips over 30 s): logprob_missing says so.
    cer and wer only for sentences whose prompt has no digits (whisper_b writes numbers as
    words), else None. is_sentence is the only task information used.
    """
    words = m.word_count(transcript)
    sentence = task_type == "sentence"
    usable_prompt = sentence and prompt_text is not None and not m.has_digits(prompt_text)
    logprob = avg_logprob if avg_logprob is not None and math.isfinite(avg_logprob) else None
    return {
        "word_count": float(words),
        "words_per_second": m.words_per_second(words, active_seconds),
        "avg_logprob": logprob,
        "logprob_missing": float(logprob is None),
        "compression_ratio": m.compression_ratio(transcript),
        "empty_transcript": float(words == 0),
        "cer": m.cer(prompt_text, transcript) if usable_prompt else None,
        "wer": m.wer(prompt_text, transcript) if usable_prompt else None,
        "is_sentence": float(sentence),
    }


# ======
# CONFIG
# ======
def load_checks(path: Path = DEFAULT_PATH) -> dict[str, Any]:
    with open(path) as f:
        return yaml.safe_load(f)


# =======
# SCORING
# =======
def _value(features: dict[str, Any], name: str) -> float | None:
    value = features.get(name)
    if value is None:
        return None
    value = float(value)
    return value if math.isfinite(value) else None


def calibrate(raw: float, calibration: dict[str, float] | None) -> float:
    """Map a model's raw score to a probability (logistic on the standardised score), the scale
    the cut-offs are on. Without a calibration the raw score is returned."""
    if not calibration:
        return raw
    z = calibration["intercept"] + calibration["coef"] * (raw - calibration["mean"]) / calibration["std"]
    return 1.0 / (1.0 + math.exp(-z))


def score(features: dict[str, Any], model: dict[str, Any], calibration: dict[str, float] | None = None
          ) -> float | None:
    """A model's score: higher means more likely a problem. None if it cannot be computed.

    rule: the feature itself, negated when direction is "low" (a low value means a problem).
    logistic: the probability. Both replace a missing input with the stored training median
    (impute); a rule without one returns None. With a calibration, the calibrated probability.
    """
    if model["type"] == "rule":
        value = _value(features, model["feature"])
        if value is None:
            value = model.get("impute")
        if value is None:
            return None
        raw = value if model["direction"] == "high" else -value
    elif model["type"] == "logistic":
        z = model["intercept"]
        for name, coef, center, scale, fill in zip(
            model["features"], model["coef"], model["center"], model["scale"], model["impute"], strict=True
        ):
            value = _value(features, name)
            z += coef * ((fill if value is None else value) - center) / scale
        raw = 1.0 / (1.0 + math.exp(-z))
    else:
        raise ValueError(f"unknown model type {model['type']!r}")
    return calibrate(raw, calibration)


def zone(value: float | None, zones: dict[str, Any]) -> str:
    """flag if value >= flag_at, pass if value < pass_below, otherwise review. A missing score,
    or a missing cut-off (no flag zone, or no pass zone), means review."""
    if value is None:
        return REVIEW
    if zones.get("flag_at") is not None and value >= zones["flag_at"]:
        return FLAG
    if zones.get("pass_below") is not None and value < zones["pass_below"]:
        return PASS
    return REVIEW


def agreement_zone(scores: dict[str, float | None], cutoffs: dict[str, float]) -> str:
    """flag if every component is at or above its cut-off, pass if every one is below, otherwise
    review. A missing component score means review."""
    if any(scores[name] is None for name in cutoffs):
        return REVIEW
    above = [scores[name] >= at for name, at in cutoffs.items()]
    return FLAG if all(above) else PASS if not any(above) else REVIEW


def any_of(zones: list[str]) -> str:
    """flag if any is flagged, review if any is in review, otherwise pass."""
    return FLAG if FLAG in zones else REVIEW if REVIEW in zones else PASS


# ======
# CHECKS
# ======
def run_check(features: dict[str, Any], check: dict[str, Any]) -> dict[str, Any]:
    if check["kind"] == "zones":
        s = score(features, check["model"], check.get("calibration"))
        return {"score": s, "zone": zone(s, check["zones"])}
    if check["kind"] == "agreement":
        scores = {name: score(features, c["model"], c.get("calibration"))
                  for name, c in check["components"].items()}
        return {"scores": scores, "zone": agreement_zone(scores, check["cutoffs"])}
    raise ValueError(f"unknown check kind {check['kind']!r}")


def noise_band(features: dict[str, Any], band: dict[str, Any]) -> str | None:
    """clean, noticeable or beyond_validated (noisier than the labelled clips can vouch for);
    None if the feature is missing. direction "low": a low value is noisier."""
    value = _value(features, band["feature"])
    if value is None:
        return None
    sign = 1.0 if band["direction"] == "high" else -1.0
    if sign * value > sign * band["beyond_at"]:
        return "beyond_validated"
    if band.get("noticeable_at") is not None and sign * value >= sign * band["noticeable_at"]:
        return "noticeable"
    return "clean"


def evaluate(features: dict[str, Any], config: dict[str, Any]) -> dict[str, Any]:
    """Every check (and its alternative, as <name>_alternative), the combined unusable decision
    and the noise band."""
    out: dict[str, Any] = {}
    for name, check in config["checks"].items():
        out[name] = run_check(features, check)
        if check.get("alternative"):
            out[f"{name}_alternative"] = run_check(features, check["alternative"])
    unusable = config.get("unusable")
    if unusable:
        out["unusable"] = {"zone": any_of([out[name]["zone"] for name in unusable["checks"]])}
    band = config.get("descriptors", {}).get("noise_band")
    if band:
        out["noise_band"] = noise_band(features, band)
    return out
