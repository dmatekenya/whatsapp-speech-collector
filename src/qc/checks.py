"""QC checks from the calibration study: per-clip features in, score and zone per target out.

config/qc_checks.yaml holds, per target, the features, the rule or logistic model, the
three-zone cut-offs (flag / review / pass) and the go/no-go criteria; it is written by
scripts/labelling/qc_feature_search.py (docs/studies/qc-calibration/feature-search-report.md).
Pure functions, no database and no audio: signal features come from src/audio/features.py,
ASR features from asr_features() below (built on src/qc/metrics.py, as tier 2 computes them).

Measurement only for now: nothing in the bot, the worker or the ASR batch calls this.

    from src.qc.checks import load_checks, evaluate
    checks = load_checks()
    evaluate(features, checks)   # {"no_speech": {"score": 0.97, "zone": "flag"}, ...}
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


def score(features: dict[str, Any], model: dict[str, Any]) -> float | None:
    """The target's score: higher means more likely a problem. None if it cannot be computed.

    rule: the feature itself, negated when direction is "low" (a low value means a problem), so
    its cut-offs are negated too. logistic: the probability. Both replace a missing input with
    the stored training median (impute); a rule without one returns None.
    """
    if model["type"] == "rule":
        value = _value(features, model["feature"])
        if value is None:
            value = model.get("impute")
        if value is None:
            return None
        return value if model["direction"] == "high" else -value
    if model["type"] == "logistic":
        z = model["intercept"]
        for name, coef, center, scale, fill in zip(
            model["features"], model["coef"], model["center"], model["scale"], model["impute"], strict=True
        ):
            value = _value(features, name)
            z += coef * ((fill if value is None else value) - center) / scale
        return 1.0 / (1.0 + math.exp(-z))
    raise ValueError(f"unknown model type {model['type']!r}")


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


def evaluate(features: dict[str, Any], checks: dict[str, Any]) -> dict[str, dict[str, Any]]:
    """Score and zone per target, plus the combined drop decision.

    Combined drop (information only): flag if any of its targets is flagged, pass if all of them
    pass, review otherwise; its score is the highest of theirs.
    """
    out = {}
    for name, target in checks["targets"].items():
        s = score(features, target["model"])
        out[name] = {"score": s, "zone": zone(s, target["zones"])}
    combined = checks.get("combined_drop")
    if combined:
        parts = [out[t] for t in combined["targets"]]
        zones = {p["zone"] for p in parts}
        scores = [p["score"] for p in parts if p["score"] is not None]
        out["combined_drop"] = {
            "score": max(scores) if scores else None,
            "zone": FLAG if FLAG in zones else PASS if zones == {PASS} else REVIEW,
        }
    return out
