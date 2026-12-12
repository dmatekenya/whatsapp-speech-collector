"""QC checks, round 2: one target at a time, cut-offs from out-of-fold scores of all clips.

Round 1 (scripts/labelling/qc_feature_search.py) fitted cut-offs on unanimous clips only and used
a pass-miss criterion; round 2 changes that (docs/studies/qc-calibration/feature-search-report.md):

- cut-offs are fitted on out-of-fold scores of all clips (5 folds grouped by participant):
  flag_at is the most permissive cut-off meeting the flag precision, pass_below comes from a
  recall criterion (share of real problems not auto-passed), clips in between go to review;
- the review zone may hold at most REVIEW_LIMIT of the pilot clips;
- clips where raters split (some yes, some no) are "ambiguous"; where they land is reported.

Evaluation is nested: in each outer fold the model is chosen and the cut-offs fitted on inner
out-of-fold scores of the training folds only, then applied unchanged to the held-out fold.
Intervals: 95% bootstrap over participants, resampled within fold.

    uv run python -m scripts.labelling.qc_checks_round2 --part 1 \
        --dataset data/labelling/dataset/qc-2026-11

Writes round2_part<N>.json (aggregate numbers) and round2_part<N>_clips.csv (clip-level zones;
private, stays in data/) into the dataset folder.
"""

import argparse
import json
import sys
from datetime import date
from pathlib import Path

import numpy as np
import pandas as pd
import yaml
from sklearn.linear_model import LogisticRegression

from scripts.labelling.qc_feature_search import (
    ASR,
    MAX_AUC_GAP,
    MIN_FLAGGED,
    NO_SPEECH,
    RATERS,
    SIGNAL,
    TASK,
    _auc,
    _clean,
    choose,
    fit_logistic,
    fit_rule,
    git_commit,
    load,
    make_folds,
    score_frame,
)
from src.audio.levels import measure, read_wav
from src.qc.checks import FLAG, PASS, REVIEW, evaluate
from src.tasks.config import load_collection_config

# ========
# SETTINGS
# ========
SEED = 20261207
N_FOLDS = 5
N_BOOT = 2000
REVIEW_LIMIT = 0.10        # review zone: at most this share of the pilot clips
GRID = 41                  # thresholds per component for the agreement rule

TIER1 = {"flag_precision": 0.98, "pilot_flags": 0}
TIER2 = {"flag_precision": 0.95, "recall": 0.95, "review_load": REVIEW_LIMIT}
SPEAKER_RECALL = 0.50      # decided after Part 2: the lower-load speaker setting (review-only)
MUSIC = {"recall": 0.80, "review_load": REVIEW_LIMIT}   # review-only: no flag zone


# ====
# DATA
# ====
def load_data(dataset: Path, seed: int) -> pd.DataFrame:
    d = load(dataset)
    d["fold"] = make_folds(d, N_FOLDS, seed)
    c = pd.read_csv(dataset / "clips.csv")
    answers = pd.concat([c[f"{r}_speaker"] for r in RATERS if f"{r}_speaker" in c], axis=1)
    yes = answers.isin(NO_SPEECH).where(answers.notna())
    d["no_speech_share"] = (yes.sum(axis=1) / yes.notna().sum(axis=1)).to_numpy()
    d["group"] = np.where(d.source == "pilot", "pilot", d.condition.fillna("pilot"))
    d["group4"] = np.select([d.condition == "C9", d.condition == "C10", d.source == "staged"],
                            ["C9", "C10", "other staged"], "pilot")
    if (dataset / "speaker_features.csv").exists():
        d = d.merge(pd.read_csv(dataset / "speaker_features.csv"), on="clip", how="left")
    return d


def rater_share(c: pd.DataFrame, yes) -> np.ndarray:
    """Share of raters whose own answers say yes (yes(rater_tag) -> boolean Series or NaN)."""
    votes = pd.concat([yes(r) for r in RATERS if f"{r}_speaker" in c], axis=1).astype(float)
    return (votes.sum(axis=1) / votes.notna().sum(axis=1)).to_numpy()


# ========
# BASELINE
# ========
def arrival_check(d: pd.DataFrame, audio_dir: Path) -> pd.Series:
    """The worker's arrival speech check, as the conversation engine applies it."""
    checks = load_collection_config().clip_checks
    out = []
    for clip in d["clip"]:
        wav = read_wav(audio_dir / f"{clip}.wav")
        levels = measure(wav, checks.frame_ms, checks.active_dbfs)
        out.append(checks.problem(levels.active_seconds, wav.duration_s) or "accepted")
    return pd.Series(out, index=d.index)


# ==================
# OUT-OF-FOLD SCORES
# ==================
def platt(train_scores: np.ndarray, y: np.ndarray) -> dict:
    """Map a model's score to a probability (logistic fit on the training scores). The chosen
    model can differ between folds (a rule in raw feature units, a logistic probability), so
    out-of-fold scores are only comparable, and poolable for cut-offs, on this common scale."""
    mean, std = float(np.mean(train_scores)), float(np.std(train_scores)) or 1.0
    lr = LogisticRegression(C=1e4, max_iter=5000).fit(((train_scores - mean) / std).reshape(-1, 1), y)
    return {"mean": mean, "std": std, "coef": float(lr.coef_[0][0]), "intercept": float(lr.intercept_[0])}


def calibrated(scores: np.ndarray, cal: dict) -> np.ndarray:
    return 1.0 / (1.0 + np.exp(-(cal["intercept"] + cal["coef"] * (scores - cal["mean"]) / cal["std"])))


def _fit_score(train: pd.DataFrame, test: pd.DataFrame, target: str, features: list[str], seed: int):
    y = train[target].astype(int).to_numpy()
    choice = choose(train[features], y, train.participant_id, features, seed, benchmark=False)
    cal = platt(score_frame(choice.model, train), y)
    return calibrated(score_frame(choice.model, test), cal), choice


def oof_scores(d: pd.DataFrame, target: str, features: list[str], seed: int) -> tuple[pd.Series, list]:
    """Out-of-fold scores over d's folds; the model is chosen on the other folds each time."""
    s, chosen = pd.Series(np.nan, index=d.index), []
    for f in sorted(d.fold.unique()):
        train, test = d[d.fold != f], d[d.fold == f]
        s[test.index], choice = _fit_score(train, test, target, features, seed + int(f))
        chosen.append({"fold": int(f), "kind": choice.kind,
                       "features": [choice.model["feature"]] if choice.model["type"] == "rule" else choice.model["features"]})
    return s, chosen


def nested(d: pd.DataFrame, target: str, features: list[str], seed: int) -> dict:
    """Per outer fold: inner out-of-fold scores of the training clips (for cut-offs) and the
    held-out scores of the model chosen on all training clips. Plus the outer OOF scores."""
    outer, inner = pd.Series(np.nan, index=d.index), {}
    chosen = []
    for f in sorted(d.fold.unique()):
        train, test = d[d.fold != f], d[d.fold == f]
        inner[int(f)], _ = oof_scores(train, target, features, seed + 100 * (int(f) + 1))
        outer[test.index], choice = _fit_score(train, test, target, features, seed + int(f))
        chosen.append({"fold": int(f), "kind": choice.kind,
                       "features": [choice.model["feature"]] if choice.model["type"] == "rule" else choice.model["features"]})
    return {"outer": outer, "inner": inner, "chosen": chosen}


# ========
# CUT-OFFS
# ========
def _mids(s: np.ndarray) -> np.ndarray:
    v = np.unique(s[np.isfinite(s)])
    return np.concatenate([[v[0] - 1e-9], (v[:-1] + v[1:]) / 2, [v[-1] + 1e-9]])


def fit_flag(s, y, precision, forbid=None) -> float | None:
    """Most permissive flag_at: flagged clips reach the precision (at least MIN_FLAGGED of them)
    and, with forbid, none of the forbidden clips (e.g. pilot clips) is flagged."""
    for t in _mids(s):
        flagged = s >= t
        if flagged.sum() >= MIN_FLAGGED and y[flagged].mean() >= precision and (
                forbid is None or not (flagged & forbid).any()):
            return float(t)
    return None


def fit_pass(s, y, recall) -> float | None:
    """Highest pass_below that leaves at most (1 - recall) of the problems auto-passed."""
    allowed = (1 - recall) * y.sum()
    for t in _mids(s)[::-1]:
        if y[s < t].sum() <= allowed + 1e-9:
            return float(t)
    return None


def fit_three(s, y, pilot, precision, recall, limit) -> dict:
    """flag / review / pass cut-offs. If the review zone holds more than limit of the pilot clips,
    pass_below is raised until it fits, and recall_limited says the recall target gave way."""
    flag_at, pass_below = fit_flag(s, y, precision), fit_pass(s, y, recall)
    top = np.inf if flag_at is None else flag_at
    if pass_below is None or pass_below > top:
        pass_below = None if flag_at is None else flag_at
    limited = False
    if pass_below is not None and pilot.any():
        for t in [m for m in _mids(s) if m >= pass_below] + [top]:
            if ((s >= t) & (s < top) & pilot).sum() / pilot.sum() <= limit:
                limited = t > pass_below
                pass_below = float(t)
                break
    return {"flag_at": flag_at, "pass_below": pass_below, "recall_limited": limited}


def zones_of(s, z: dict) -> np.ndarray:
    out = np.full(len(s), REVIEW, dtype=object)
    if z.get("pass_below") is not None:
        out[s < z["pass_below"]] = PASS
    if z.get("flag_at") is not None:
        out[s >= z["flag_at"]] = FLAG
    return out


def fold_zones(d: pd.DataFrame, run: dict, fit) -> tuple[np.ndarray, dict]:
    """Nested zones: per outer fold, fit(inner scores, training rows) gives the cut-offs, which
    are applied unchanged to the held-out fold's scores."""
    z, cuts = np.full(len(d), REVIEW, dtype=object), {}
    for f, inner in run["inner"].items():
        train, test = (d.fold != f).to_numpy(), (d.fold == f).to_numpy()
        cuts[f] = fit(inner.to_numpy(), train)
        z[test] = zones_of(run["outer"].to_numpy()[test], cuts[f])
    return z, cuts


def fit_agreement(a, b, y, pilot, precision, recall, limit, objective: str = "least_review") -> dict:
    """One threshold per component: both at or above -> flag, both below -> pass, else review.
    least_review: among pairs meeting precision, recall and the review limit, the least review.
    max_recall: among pairs meeting precision and the limit, the highest recall (then least
    review), using the review budget for a margin on recall. Either way, if no pair meets all
    three, the highest recall among those meeting precision and the limit."""
    qa = np.unique(np.quantile(a, np.linspace(0, 1, GRID)))
    qb = np.unique(np.quantile(b, np.linspace(0, 1, GRID)))
    best, fallback = None, None
    for ta in qa:
        for tb in qb:
            flag, pas = (a >= ta) & (b >= tb), (a < ta) & (b < tb)
            if flag.sum() < MIN_FLAGGED or y[flag].mean() < precision:
                continue
            rec = 1 - y[pas].sum() / y.sum()
            load_ = (~flag & ~pas & pilot).sum() / pilot.sum()
            if load_ > limit:
                continue
            key = (load_, -flag.sum())
            if objective == "max_recall":
                key = (-rec, load_, -flag.sum())
            if rec >= recall and (best is None or key < best[0]):
                best = (key, ta, tb)
            if fallback is None or (rec, -load_) > fallback[0]:
                fallback = ((rec, -load_), ta, tb)
    pick = best or fallback
    if pick is None:
        return {"a_at": None, "b_at": None, "criteria_met": False}
    return {"a_at": float(pick[1]), "b_at": float(pick[2]), "criteria_met": best is not None}


def agreement_zones(a, b, z: dict) -> np.ndarray:
    if z["a_at"] is None:
        return np.full(len(a), REVIEW, dtype=object)
    flag, pas = (a >= z["a_at"]) & (b >= z["b_at"]), (a < z["a_at"]) & (b < z["b_at"])
    return np.where(flag, FLAG, np.where(pas, PASS, REVIEW))


# =======
# METRICS
# =======
def metrics(y, z, pilot) -> dict:
    flag, pas, rev = z == FLAG, z == PASS, z == REVIEW
    pos = y.sum()
    return {"n": len(y), "positives": int(pos), "flag": int(flag.sum()), "review": int(rev.sum()),
            "pass": int(pas.sum()), "flag_true": int(y[flag].sum()), "pass_missed": int(y[pas].sum()),
            "flag_precision": float(y[flag].mean()) if flag.any() else None,
            "recall": float(1 - y[pas].sum() / pos) if pos else None,
            "flag_recall": float(y[flag].sum() / pos) if pos else None,
            "pass_miss_rate": float(y[pas].mean()) if pas.any() else None,
            "pilot_review_load": float((rev & pilot).sum() / pilot.sum()) if pilot.any() else None,
            "pilot_flags": int((flag & pilot).sum())}


def boot(frame: pd.DataFrame, y_col: str, seed: int, score_col: str | None = None) -> dict:
    """95% intervals of precision, recall, pilot review load (and mean fold AUC)."""
    rng = np.random.default_rng(seed)
    pieces = {f: {p: g for p, g in fg.groupby("participant_id")} for f, fg in frame.groupby("fold")}
    vals = {"flag_precision": [], "recall": [], "pilot_review_load": [], "auc": []}
    for _ in range(N_BOOT):
        sample, aucs = [], []
        for parts in pieces.values():
            keys = list(parts)
            drawn = pd.concat([parts[keys[i]] for i in rng.integers(0, len(keys), len(keys))])
            sample.append(drawn)
            if score_col:
                aucs.append(_auc(drawn[y_col].to_numpy(), drawn[score_col].to_numpy()))
        b = pd.concat(sample)
        m = metrics(b[y_col].to_numpy(), b["zone"].to_numpy(), (b.source == "pilot").to_numpy())
        for k in ("flag_precision", "recall", "pilot_review_load"):
            if m[k] is not None:
                vals[k].append(m[k])
        if score_col:
            vals["auc"].append(np.nanmean(aucs))
    return {k: [float(np.percentile(v, 2.5)), float(np.percentile(v, 97.5))] if v else None for k, v in vals.items()}


def report(frame: pd.DataFrame, y_col: str, seed: int, score_col: str | None = None,
           ambiguous: pd.Series | None = None) -> dict:
    y, z, pilot = frame[y_col].to_numpy(), frame["zone"].to_numpy(), (frame.source == "pilot").to_numpy()
    out = {"all": metrics(y, z, pilot), "ci": boot(frame, y_col, seed, score_col)}
    if score_col:
        out["fold_auc"] = {int(f): _auc(g[y_col].to_numpy(), g[score_col].to_numpy()) for f, g in frame.groupby("fold")}
        out["mean_auc"] = float(np.nanmean(list(out["fold_auc"].values())))
    for col in ("group4", "group"):
        out[f"by_{col}"] = {}
        for k, g in frame.groupby(col):
            m = metrics(g[y_col].to_numpy(), g["zone"].to_numpy(), (g.source == "pilot").to_numpy())
            m["ci"] = boot(g, y_col, seed) if g[y_col].sum() or col == "group4" else None
            out[f"by_{col}"][k] = m
    if "logprob_missing" in frame:
        out["by_long_form"] = {int(k): metrics(g[y_col].to_numpy(), g["zone"].to_numpy(), (g.source == "pilot").to_numpy())
                               for k, g in frame.groupby("logprob_missing")}
    if ambiguous is not None:
        a = frame[ambiguous.loc[frame.index]]
        out["ambiguous"] = {"n": len(a), "zones": a["zone"].value_counts().to_dict(),
                            "by_majority": {int(k): g["zone"].value_counts().to_dict() for k, g in a.groupby(y_col)}}
    return out


# ======
# PART 1
# ======
def part1(d: pd.DataFrame, dataset: Path, seed: int) -> dict:
    target = "no_speech"
    y = d[target].to_numpy().astype(int)
    pilot = (d.source == "pilot").to_numpy()
    ambiguous = (d.no_speech_share > 0) & (d.no_speech_share < 1)
    res = {"n_ambiguous": int(ambiguous.sum()),
           "ambiguous_by_majority": d[ambiguous][target].value_counts().to_dict()}

    # Baseline: the worker's arrival check.
    d["arrival"] = arrival_check(d, dataset / "audio")
    res["baseline"] = {g: pd.crosstab(gd.arrival, gd[target]).to_dict() for g, gd in d.groupby("group4")}
    res["baseline_all"] = pd.crosstab(d.arrival, d[target]).to_dict()

    sets = {"signal": SIGNAL + TASK, "asr": ASR + TASK, "combined": SIGNAL + ASR + TASK}
    runs = {name: nested(d, target, feats, seed) for name, feats in sets.items()}
    res["chosen"] = {name: r["chosen"] for name, r in runs.items()}
    clips = d[["clip", "participant_id", "source", "fold", "group", "group4", "condition", target,
               "no_speech_share", "arrival", "logprob_missing"]].copy()

    def per_fold(name, fit):
        z = np.full(len(d), REVIEW, dtype=object)
        cut = {}
        for f, inner in runs[name]["inner"].items():
            train = d.fold != f
            cut[f] = fit(inner.to_numpy(), y[train.to_numpy()], pilot[train.to_numpy()])
            test = (d.fold == f).to_numpy()
            z[test] = zones_of(runs[name]["outer"].to_numpy()[test], cut[f])
        return z, cut

    # Tier 1: signal only, flag at precision >= 0.98 with no pilot flags; no review zone.
    def tier1_fit(s, yy, pp):
        flag_at = fit_flag(s, yy, TIER1["flag_precision"], forbid=pp)
        # No review zone at tier 1: without a flag zone, everything passes.
        return {"flag_at": flag_at, "pass_below": np.inf if flag_at is None else flag_at}
    z, cut = per_fold("signal", tier1_fit)
    clips["tier1"], clips["signal_score"] = z, runs["signal"]["outer"]
    res["tier1"] = {"cutoffs": cut, **report(clips.assign(zone=z), target, seed, "signal_score", ambiguous)}
    caught = (z == FLAG) & (y == 1) & (clips.arrival != "no_speech").to_numpy()
    res["tier1"]["caught_beyond_baseline"] = clips[caught].groupby("group").size().to_dict()
    res["tier1"]["caught_beyond_baseline_by_arrival"] = clips[caught].groupby("arrival").size().to_dict()

    # Tier 2: (a) ASR alone, (b) combined model, (c) agreement of the signal and ASR checks.
    def tier2_fit(s, yy, pp):
        return fit_three(s, yy, pp, TIER2["flag_precision"], TIER2["recall"], TIER2["review_load"])
    for name, label in (("asr", "tier2_asr"), ("combined", "tier2_combined"), ("signal", "tier2_signal")):
        z, cut = per_fold(name, tier2_fit)
        clips[label], clips[f"{name}_score"] = z, runs[name]["outer"]
        res[label] = {"cutoffs": cut, **report(clips.assign(zone=z), target, seed, f"{name}_score", ambiguous)}

    for objective, label in (("least_review", "tier2_agreement"), ("max_recall", "tier2_agreement_max_recall")):
        z = np.full(len(d), REVIEW, dtype=object)
        cut = {}
        for f in runs["signal"]["inner"]:
            train = (d.fold != f).to_numpy()
            a_in, b_in = runs["signal"]["inner"][f].to_numpy(), runs["asr"]["inner"][f].to_numpy()
            cut[f] = fit_agreement(a_in, b_in, y[train], pilot[train], TIER2["flag_precision"],
                                   TIER2["recall"], TIER2["review_load"], objective)
            test = (d.fold == f).to_numpy()
            z[test] = agreement_zones(runs["signal"]["outer"].to_numpy()[test],
                                      runs["asr"]["outer"].to_numpy()[test], cut[f])
        clips[label] = z
        res[label] = {"cutoffs": cut, **report(clips.assign(zone=z), target, seed, None, ambiguous)}

    # Trade-off: recall reachable within the review limit, and review load needed for recall 0.95.
    res["tradeoff"] = {}
    for name in ("asr", "combined", "signal"):
        s = runs[name]["outer"].to_numpy()
        rows = []
        for rec in (0.80, 0.85, 0.90, 0.95, 0.98):
            zz = fit_three(s, y, pilot, TIER2["flag_precision"], rec, 1.0)
            m = metrics(y, zones_of(s, zz), pilot)
            rows.append({"recall_target": rec, "pilot_review_load": m["pilot_review_load"],
                         "review": m["review"], "flag": m["flag"], "recall": m["recall"]})
        res["tradeoff"][name] = rows

    # Final cut-offs (for the config later): from the outer out-of-fold scores of all clips.
    res["final_cutoffs"] = {
        "tier1": tier1_fit(runs["signal"]["outer"].to_numpy(), y, pilot),
        "tier2_asr": tier2_fit(runs["asr"]["outer"].to_numpy(), y, pilot),
        "tier2_combined": tier2_fit(runs["combined"]["outer"].to_numpy(), y, pilot),
        **{label: fit_agreement(runs["signal"]["outer"].to_numpy(), runs["asr"]["outer"].to_numpy(),
                                y, pilot, TIER2["flag_precision"], TIER2["recall"], TIER2["review_load"], objective)
           for objective, label in (("least_review", "tier2_agreement"), ("max_recall", "tier2_agreement_max_recall"))},
    }
    clips.to_csv(dataset / "round2_part1_clips.csv", index=False)
    return res


# ======
# PART 2
# ======
TWO_PLUS = "Two or more main speakers"
RADIO = "Only speech from a radio, TV or phone (no live speaker)"
SPEAKERS = ["spk_count", "spk_count_1s", "spk_dominant_share", "spk_second_s", "spk_overlap_s",
            "spk_overlap_ratio"]
# Pre-specified direction of each feature: "high" = a high value suggests the problem.
CUT_OFF_FEATURES = {"edge_start_db": "high", "edge_end_db": "high", "edge_max_db": "high",
                    "vad_start_gap_s": "low", "vad_end_gap_s": "low", "vad_min_gap_s": "low"}
SPEAKER_DIRECTIONS = {"spk_count": "high", "spk_count_1s": "high", "spk_dominant_share": "low",
                      "spk_second_s": "high", "spk_overlap_s": "high", "spk_overlap_ratio": "high"}


def single_auc(d: pd.DataFrame, target: str, feature: str, direction: str, seed: int) -> dict:
    """AUC of one feature in its pre-specified direction (nothing fitted), with a participant
    bootstrap interval."""
    x = d[feature].astype(float)
    x = x.fillna(x.median())
    s = x if direction == "high" else -x
    y = d[target].astype(int)
    rng = np.random.default_rng(seed)
    people = d.participant_id.unique()
    idx = {p: np.flatnonzero(d.participant_id.to_numpy() == p) for p in people}
    boots = []
    for _ in range(N_BOOT):
        rows = np.concatenate([idx[p] for p in rng.choice(people, len(people))])
        a = _auc(y.to_numpy()[rows], s.to_numpy()[rows])
        if np.isfinite(a):
            boots.append(a)
    return {"auc": _auc(y.to_numpy(), s.to_numpy()), "direction": direction,
            "ci": [float(np.percentile(boots, 2.5)), float(np.percentile(boots, 97.5))] if boots else None,
            "positives_median": float(x[y == 1].median()) if y.sum() else None,
            "others_median": float(x[y == 0].median())}


def part2(d: pd.DataFrame, dataset: Path, seed: int) -> dict:
    c = pd.read_csv(dataset / "clips.csv")
    d["vad_min_gap_s"] = d[["vad_start_gap_s", "vad_end_gap_s"]].min(axis=1)
    d["cut_off"] = (c.n_cut_off >= 2).astype(int).to_numpy()
    d["competing"] = (c.n_competing_speech >= 2).astype(int).to_numpy()
    d["two_plus"] = (c.speaker_majority == TWO_PLUS).astype(int).to_numpy()
    d["radio"] = (c.speaker_majority == RADIO).astype(int).to_numpy()
    d["who"] = d[["competing", "two_plus", "radio"]].max(axis=1)
    d["unusable"] = (c.usable_majority == 0).astype(int).to_numpy()
    d["who_share"] = rater_share(c, lambda r: (
        c[f"{r}_issues"].fillna("").str.contains("competing_speech") | c[f"{r}_speaker"].isin([TWO_PLUS, RADIO])
    ).where(c[f"{r}_speaker"].notna()))
    ambiguous_who = pd.Series((d.who_share > 0) & (d.who_share < 1), index=d.index)
    pilot = (d.source == "pilot").to_numpy()
    res = {"counts": {t: {"positives": int(d[t].sum()), "unusable": int((d[t] & d.unusable).sum()),
                          "by_group": d[d[t] == 1].group.value_counts().to_dict()}
                      for t in ["cut_off", "competing", "two_plus", "radio", "who"]},
           "n_ambiguous_who": int(ambiguous_who.sum())}

    # Single features against each component (pre-specified directions, nothing fitted).
    res["single"] = {}
    for t, feats in [("cut_off", CUT_OFF_FEATURES)] + [(t, SPEAKER_DIRECTIONS) for t in
                                                         ["competing", "two_plus", "radio", "who"]]:
        res["single"][t] = {f: single_auc(d, t, f, direction, seed) for f, direction in feats.items()}
    res["speaker_by_group"] = d.groupby("group")[SPEAKERS].median().round(3).to_dict("index")

    # Speaker check: nested out-of-fold model on the speaker features, tier-2 cut-offs.
    run = nested(d, "who", SPEAKERS, seed)
    res["speaker_chosen"] = run["chosen"]
    y = d.who.to_numpy()
    z, cuts = fold_zones(d, run, lambda s, tr: fit_three(
        s, y[tr], pilot[tr], TIER2["flag_precision"], TIER2["recall"], TIER2["review_load"]))
    clips = d[["clip", "participant_id", "source", "fold", "group", "group4", "condition",
               "who", "competing", "two_plus", "radio", "cut_off", "unusable", "no_speech"]].copy()
    clips["speaker_score"], clips["speaker_zone"] = run["outer"], z
    res["speaker_check"] = {"cutoffs": cuts, **report(clips.assign(zone=z), "who", seed, "speaker_score", ambiguous_who)}
    res["speaker_check"]["by_component"] = {t: clips[clips[t] == 1].assign(zone=z[clips[t] == 1]).zone.value_counts().to_dict()
                                            for t in ["competing", "two_plus", "radio"]}
    s = run["outer"].to_numpy()
    res["speaker_tradeoff"] = []
    for rec in (0.5, 0.6, 0.7, 0.8, 0.9, 0.95):
        m = metrics(y, zones_of(s, fit_three(s, y, pilot, TIER2["flag_precision"], rec, 1.0)), pilot)
        res["speaker_tradeoff"].append({"recall_target": rec, "recall": m["recall"],
                                        "pilot_review_load": m["pilot_review_load"], "flag": m["flag"]})
    res["speaker_final_cutoffs"] = fit_three(s, y, pilot, TIER2["flag_precision"], TIER2["recall"], TIER2["review_load"])

    # Decided after Part 2: the lower-load setting (recall target SPEAKER_RECALL), review-only.
    z_low, cuts_low = fold_zones(d, run, lambda s_, tr: fit_three(
        s_, y[tr], pilot[tr], TIER2["flag_precision"], SPEAKER_RECALL, TIER2["review_load"]))
    clips["speaker_zone_low"] = z_low
    res["speaker_check_low"] = {"cutoffs": cuts_low,
                                **report(clips.assign(zone=z_low), "who", seed, "speaker_score", ambiguous_who)}
    res["speaker_check_low"]["by_component"] = {
        t: pd.Series(z_low[clips[t] == 1]).value_counts().to_dict() for t in ["competing", "two_plus", "radio"]}
    res["speaker_low_final_cutoffs"] = fit_three(s, y, pilot, TIER2["flag_precision"], SPEAKER_RECALL,
                                                 TIER2["review_load"])

    # Cut-off check: 3 examples, so no cross-validation; an in-sample review-only rule on the
    # best pre-specified feature, set to catch all three unless that breaks the review limit.
    best = max(res["single"]["cut_off"], key=lambda f: np.nan_to_num(res["single"]["cut_off"][f]["auc"]))
    direction = CUT_OFF_FEATURES[best]
    x = d[best].astype(float).fillna(d[best].median())
    sx = (x if direction == "high" else -x).to_numpy()
    t = sx[d.cut_off.to_numpy() == 1].min()
    if (sx[pilot] >= t).mean() > REVIEW_LIMIT:
        t = float(np.quantile(sx[pilot], 1 - REVIEW_LIMIT))
    clips["cut_off_zone"] = np.where(sx >= t, REVIEW, PASS)
    res["cut_off_check"] = {"feature": best, "direction": direction,
                            "review_if": f"{best} {'>=' if direction == 'high' else '<='} {t if direction == 'high' else -t:.3f}",
                            **metrics(d.cut_off.to_numpy(), clips.cut_off_zone.to_numpy(), pilot),
                            "by_group": clips[clips.cut_off_zone == REVIEW].group.value_counts().to_dict()}

    # Combined unusable: no speech (arrival check, then agreement rule (c)), cut off, speaker.
    p1 = pd.read_csv(dataset / "round2_part1_clips.csv")[["clip", "arrival", "tier2_agreement_max_recall"]]
    clips = clips.merge(p1, on="clip", how="left")
    clips["no_speech_zone"] = np.where(clips.arrival == "no_speech", FLAG, clips.tier2_agreement_max_recall)
    parts = clips[["no_speech_zone", "cut_off_zone", "speaker_zone"]]
    clips["zone"] = np.where((parts == FLAG).any(axis=1), FLAG, np.where((parts == REVIEW).any(axis=1), REVIEW, PASS))
    amb_unusable = pd.Series(c.usable_unanimous.eq(0).to_numpy(), index=clips.index)
    res["combined"] = {"all": report(clips, "unusable", seed, None, amb_unusable)}
    speech = clips[clips.no_speech == 0]
    res["combined"]["speech_only"] = report(speech, "unusable", seed, None, amb_unusable)
    caught = clips[clips.unusable == 1]
    res["combined"]["components_on_unusable"] = {
        "no_speech": caught.no_speech_zone.value_counts().to_dict(),
        "cut_off": caught.cut_off_zone.value_counts().to_dict(),
        "speaker": caught.speaker_zone.value_counts().to_dict(),
        "none_catches": int((caught.zone == PASS).sum()),
        "none_catches_by_group": caught[caught.zone == PASS].group.value_counts().to_dict(),
        "by_label": {lab: g.zone.value_counts().to_dict() for lab, g in caught.assign(
            lab=np.select([caught.no_speech == 1, caught.who == 1, caught.cut_off == 1],
                          ["no_speech", "who_is_speaking", "cut_off"], "other (tie / unclear)")).groupby("lab")},
    }
    res["combined"]["review_sources_on_pilot"] = {
        k: int(((clips[k] == REVIEW) & (clips.source == "pilot")).sum()) for k in ["no_speech_zone", "cut_off_zone", "speaker_zone"]}

    # Decided combined unusable: no speech and the lower-load speaker check; no cut-off component.
    parts = clips[["no_speech_zone", "speaker_zone_low"]]
    clips["zone_decided"] = np.where((parts == FLAG).any(axis=1), FLAG,
                                     np.where((parts == REVIEW).any(axis=1), REVIEW, PASS))
    dec = clips.assign(zone=clips.zone_decided)
    res["combined_decided"] = {"all": report(dec, "unusable", seed, None, amb_unusable),
                               "speech_only": report(dec[dec.no_speech == 0], "unusable", seed, None, amb_unusable)}
    caught = dec[dec.unusable == 1]
    res["combined_decided"]["none_catches_by_group"] = caught[caught.zone == PASS].group.value_counts().to_dict()
    res["combined_decided"]["review_sources_on_pilot"] = {
        k: int(((dec[k] == REVIEW) & (dec.source == "pilot")).sum()) for k in ["no_speech_zone", "speaker_zone_low"]}
    clips.to_csv(dataset / "round2_part2_clips.csv", index=False)
    return res


# ======
# PART 3
# ======
def fit_review_only(s, y, pilot, recall, limit) -> dict:
    """No flag zone: pass_below from the recall target, raised until the review zone holds at
    most limit of the pilot clips; everything at or above it goes to review."""
    return fit_three(s, y, pilot, np.inf, recall, limit)


def review_contents(clips: pd.DataFrame, c: pd.DataFrame, zone: str) -> dict:
    """What lands in the review zone besides music: by group, and the other labels the
    non-music clips carry (several can apply to one clip)."""
    rev = clips[clips[zone] == REVIEW]
    other = rev[rev.music == 0]
    cc = c.set_index("clip").loc[other["clip"]]
    labels = {
        "no_speech": other.no_speech.to_numpy() == 1,
        "unusable": (cc.usable_majority == 0).to_numpy(),
        "one_music_vote": (cc.n_background_music == 1).to_numpy(),
        "background_noise": (cc.n_background_noise >= 2).to_numpy(),
        "background_voices": (cc.n_background_voices >= 2).to_numpy(),
        "competing_speech": (cc.n_competing_speech >= 2).to_numpy(),
        "wind": (cc.n_wind >= 2).to_numpy(),
        "echo": (cc.n_echo >= 2).to_numpy(),
        "distortion": (cc.n_distortion >= 2).to_numpy(),
    }
    any_label = np.any(np.column_stack(list(labels.values())), axis=1)
    return {"n": len(rev), "music": int(rev.music.sum()), "not_music": len(other),
            "by_group": rev.groupby("group").music.agg(["size", "sum"]).rename(
                columns={"size": "review", "sum": "music"}).to_dict("index"),
            "not_music_labels": {k: int(v.sum()) for k, v in labels.items()},
            "not_music_no_label": int((~any_label).sum()),
            "not_music_no_label_by_group": other[~any_label].group.value_counts().to_dict(),
            "pilot": {"review": int((rev.source == "pilot").sum()),
                      "with_one_music_vote": int(((other.source == "pilot").to_numpy() & labels["one_music_vote"]).sum())}}


def part3(d: pd.DataFrame, dataset: Path, seed: int) -> dict:
    c = pd.read_csv(dataset / "clips.csv")
    target = "music"
    y = d[target].to_numpy().astype(int)
    pilot = (d.source == "pilot").to_numpy()
    ambiguous = pd.Series(((c.n_background_music > 0) & (c.n_background_music < c.n_raters)).to_numpy(),
                          index=d.index)
    res = {"counts": {"positives": int(y.sum()), "by_group": d[y == 1].group.value_counts().to_dict(),
                      "one_vote_by_group": d[(c.n_background_music == 1).to_numpy()].group.value_counts().to_dict(),
                      "n_ambiguous": int(ambiguous.sum()),
                      "ambiguous_by_majority": d[ambiguous][target].value_counts().to_dict()},
           "criteria": {"flag_zone": None, **MUSIC}}
    clips = d[["clip", "participant_id", "source", "fold", "group", "group4", "condition", target,
               "no_speech"]].copy()

    def fit(s, tr):
        return fit_review_only(s, y[tr], pilot[tr], MUSIC["recall"], MUSIC["review_load"])

    sets = {"signal": SIGNAL + TASK, "combined": SIGNAL + ASR + TASK}
    not_c5 = (d.condition != "C5").to_numpy()
    for name, feats in sets.items():
        run = nested(d, target, feats, seed)
        z, cuts = fold_zones(d, run, fit)
        clips[f"{name}_score"], clips[f"{name}_zone"] = run["outer"], z
        out = {"chosen": run["chosen"], "cutoffs": cuts,
               **report(clips.assign(zone=z), target, seed, f"{name}_score", ambiguous)}
        sc = run["outer"].to_numpy()
        # 34 of the 39 music clips are C5 (music played on purpose); without C5 the check has
        # to find music it was not staged for.
        out["auc_without_C5"] = _auc(y[not_c5], sc[not_c5])
        out["review_contents"] = review_contents(clips, c, f"{name}_zone")
        out["tradeoff"] = []
        for rec in (0.6, 0.7, 0.8, 0.9, 0.95):
            m = metrics(y, zones_of(sc, fit_review_only(sc, y, pilot, rec, 1.0)), pilot)
            out["tradeoff"].append({"recall_target": rec, "recall": m["recall"], "review": m["review"],
                                    "pilot_review_load": m["pilot_review_load"]})
        out["final_cutoffs"] = fit_review_only(sc, y, pilot, MUSIC["recall"], MUSIC["review_load"])
        res[name] = out
    clips.to_csv(dataset / "round2_part3_clips.csv", index=False)
    return res


# ======
# PART 4
# ======
# Noise as a descriptor, not a check: how measured noise relates to "All words clear" and usable
# among speech clips, and three bands for the dataset. Direction: "high" = a high value is noisier.
NOISE = {"level_snr_db": "low", "noise_floor_dbfs": "high", "wada_snr_db": "low", "flatness": "high"}
BAND_FEATURE = "level_snr_db"      # the band feature; noise_floor_dbfs is reported alongside
BAND_USABLE = 0.95                 # noticeable: the noisiest run of ventiles with usable below this
MIN_EVIDENCE = 20                  # validated range ends where fewer labelled clips are noisier
CLEAR = "All: every word clear"
CLEAN, NOTICEABLE, BEYOND = "clean", "noticeable", "beyond_validated"


def boot_rates(frame: pd.DataFrame, cols: list[str], seed: int) -> dict:
    """Rates with 95% participant-bootstrap intervals."""
    rng = np.random.default_rng(seed)
    groups = [g for _, g in frame.groupby("participant_id")]
    draws = {k: [] for k in cols}
    for _ in range(N_BOOT):
        b = pd.concat([groups[i] for i in rng.integers(0, len(groups), len(groups))])
        for k in cols:
            draws[k].append(b[k].mean())
    return {k: {"rate": float(frame[k].mean()), "ci": [float(np.nanpercentile(v, 2.5)),
                                                        float(np.nanpercentile(v, 97.5))]}
            for k, v in draws.items()}


def noisiness(x: pd.Series, direction: str) -> pd.Series:
    """Higher = noisier, whatever the feature's units."""
    return x if direction == "high" else -x


def band_edges(sp: pd.DataFrame, feature: str, direction: str) -> dict:
    """noticeable_at: start of the noisiest run of ventiles whose usable rate is below
    BAND_USABLE; beyond_at: noisiness of the MIN_EVIDENCE-th noisiest labelled clip."""
    nz = noisiness(sp[feature], direction)
    v = pd.qcut(nz.rank(method="first"), 20, labels=False)
    rates = sp.usable.groupby(v).mean()
    start = 20
    for k in range(19, -1, -1):
        if rates[k] >= BAND_USABLE:
            break
        start = k
    noticeable = float(nz[v >= start].min()) if start < 20 else None
    beyond = float(np.sort(nz.to_numpy())[-MIN_EVIDENCE])
    back = (lambda t: t) if direction == "high" else (lambda t: -t)
    return {"noticeable_at": None if noticeable is None else back(noticeable), "beyond_at": back(beyond),
            "direction": direction, "rule": f"noticeable when {feature} {'>=' if direction == 'high' else '<='} "
            f"noticeable_at; beyond the validated range when {'>' if direction == 'high' else '<'} beyond_at"}


def band_of(x: pd.Series, edges: dict) -> np.ndarray:
    nz = noisiness(x, edges["direction"])
    to_nz = (lambda t: t) if edges["direction"] == "high" else (lambda t: -t)
    out = np.full(len(x), CLEAN, dtype=object)
    if edges["noticeable_at"] is not None:
        out[(nz >= to_nz(edges["noticeable_at"])).to_numpy()] = NOTICEABLE
    out[(nz > to_nz(edges["beyond_at"])).to_numpy()] = BEYOND
    return out


def noise_plot(tables: dict, edges: dict, path: Path) -> None:
    import matplotlib
    matplotlib.use("Agg")
    import matplotlib.pyplot as plt

    ink, ink2, grid = "#191919", "#666666", "#e7e7e7"
    colors = {"usable": "#257de0", "clear": "#f47230"}
    names = {"usable": "Usable", "clear": "All words clear"}
    fig, axes = plt.subplots(1, len(tables), figsize=(11, 4.2), sharey=True)
    for ax, (feature, rows) in zip(axes, tables.items()):
        x = np.arange(len(rows))
        for i, k in enumerate(("usable", "clear")):
            r = np.array([row[k]["rate"] for row in rows])
            lo = r - np.array([row[k]["ci"][0] for row in rows])
            hi = np.array([row[k]["ci"][1] for row in rows]) - r
            ax.errorbar(x + (i - 0.5) * 0.18, r, yerr=[lo, hi], color=colors[k], marker="o", ms=5,
                        lw=2, elinewidth=1, capsize=0, label=names[k])
            ax.annotate(names[k], (x[-1] + 0.25, r[-1]), color=ink2, fontsize=8, va="center")
        e = edges[feature]
        for key, label in (("noticeable_at", "noticeable"), ("beyond_at", "beyond validated")):
            if e[key] is None:
                continue
            # Position of the edge between the decile medians (deciles run clean -> noisy).
            sign = 1 if e["direction"] == "high" else -1
            mids = sign * np.array([row["mid"] for row in rows])
            pos = float(np.interp(sign * e[key], mids, x, right=len(rows) - 0.6))
            ax.axvline(pos, color=ink2, lw=1, ls=(0, (3, 3)))
            ax.text(pos + 0.08, 0.705, label, color=ink2, fontsize=8, rotation=90, va="bottom")
        ax.set_xticks(x, [f"{row['mid']:.0f}" for row in rows], fontsize=8, color=ink2)
        ax.set_xlabel(f"{feature} (decile median, clean → noisy)", color=ink2, fontsize=9)
        ax.set_xlim(-0.5, len(rows) + 0.6)
        ax.set_ylim(0.7, 1.01)
        ax.grid(axis="y", color=grid, lw=0.8)
        ax.set_axisbelow(True)
        for side in ("top", "right", "left"):
            ax.spines[side].set_visible(False)
        ax.spines["bottom"].set_color(grid)
        ax.tick_params(colors=ink2, length=0)
    axes[0].set_ylabel("Share of speech clips (rater majority)", color=ink2, fontsize=9)
    axes[0].legend(frameon=False, fontsize=8, loc="lower left", labelcolor=ink)
    fig.suptitle("Noise and listener judgements, speech clips (95% participant-bootstrap intervals)",
                 color=ink, fontsize=11, x=0.01, ha="left")
    fig.tight_layout()
    fig.savefig(path, dpi=150)
    plt.close(fig)


def part4(d: pd.DataFrame, dataset: Path, seed: int) -> dict:
    c = pd.read_csv(dataset / "clips.csv")
    d["clear"] = (c.transcribability_majority == CLEAR).astype(float).where(
        c.transcribability_majority.notna()).to_numpy()
    d["usable"] = (c.usable_majority == 1).astype(float).to_numpy()
    d["not_clear"], d["unusable"] = 1 - d.clear, 1 - d.usable
    p2 = pd.read_csv(dataset / "round2_part2_clips.csv")[["clip", "who"]]
    d = d.merge(p2, on="clip", how="left")
    sp = d[d.no_speech == 0].copy()
    res = {"n_speech": len(sp), "rates": boot_rates(sp, ["clear", "usable"], seed)}

    # Single features, pre-specified directions; usable also without "who is speaking" clips,
    # whose low SNR comes from the other voice rather than noise.
    res["single"] = {}
    for f, direction in NOISE.items():
        res["single"][f] = {
            "not_clear": single_auc(sp[sp.clear.notna()], "not_clear", f, direction, seed),
            "unusable": single_auc(sp, "unusable", f, direction, seed),
            "unusable_without_who": single_auc(sp[sp.who == 0], "unusable", f, direction, seed)}

    # Deciles (clean -> noisy) of the band feature and the noise floor.
    tables, edges = {}, {}
    for f in (BAND_FEATURE, "noise_floor_dbfs"):
        direction = NOISE[f]
        dec = pd.qcut(noisiness(sp[f], direction).rank(method="first"), 10, labels=False)
        rows = []
        for k, g in sp.groupby(dec):
            rows.append({"decile": int(k), "lo": float(g[f].min()), "hi": float(g[f].max()),
                         "mid": float(g[f].median()), "n": len(g), "pilot": int((g.source == "pilot").sum()),
                         "who": int(g.who.sum()),
                         **boot_rates(g.dropna(subset=["clear"]), ["clear"], seed),
                         **boot_rates(g, ["usable"], seed),
                         "usable_without_who": float(g[g.who == 0].usable.mean())})
        tables[f], edges[f] = rows, band_edges(sp, f, direction)
        sp[f"band_{f}"] = band_of(sp[f], edges[f])
    res["deciles"], res["edges"] = tables, edges

    # Bands: outcome rates, by group, and the labelled real (pilot) clips per band.
    res["bands"] = {}
    for f in (BAND_FEATURE, "noise_floor_dbfs"):
        col = f"band_{f}"
        res["bands"][f] = {
            "rates": {b: {"n": len(g), **boot_rates(g.dropna(subset=["clear"]), ["clear"], seed),
                          **boot_rates(g, ["usable"], seed),
                          "usable_without_who": float(g[g.who == 0].usable.mean())}
                      for b, g in sp.groupby(col)},
            "by_group": pd.crosstab(sp.group, sp[col]).to_dict("index"),
            "labelled_pilot": sp[sp.source == "pilot"][col].value_counts().to_dict()}
    res["agreement_between_features"] = pd.crosstab(sp[f"band_{BAND_FEATURE}"], sp["band_noise_floor_dbfs"]).to_dict()
    res["labelled_range"] = {f: [float(sp[f].min()), float(sp[f].max())] for f in NOISE}
    noise_plot(tables, edges, dataset / "round2_part4_noise.png")
    sp[["clip", "source", "group", "clear", "usable", "who", *[f"band_{f}" for f in (BAND_FEATURE, "noise_floor_dbfs")]]
       ].to_csv(dataset / "round2_part4_clips.csv", index=False)
    return res


# =====
# FINAL
# =====
# The checks as decided after Parts 1-4, fitted on all clips and written to config/qc_checks.yaml.
# Each model is chosen on all clips; its calibration and cut-offs come from out-of-fold scores
# of that fixed model (refitted per fold), so the cut-offs sit on the scale they were fitted on.
# The evaluation numbers stored with each check are the nested ones from Parts 1-4.
CONFIG_HEADER = """\
# config/qc_checks.yaml: the QC checks from the calibration study (round 2). Read by
# src/qc/checks.py; written by scripts/labelling/qc_checks_round2.py --part final; see
# docs/studies/qc-calibration/feature-search-report.md. Measurement only: nothing in the bot,
# the worker or the ASR batch uses it yet.
#
# Scores: a rule scores its feature (negated when direction is "low"); a logistic model scores
# z = intercept + sum(coef * (x - center) / scale), missing inputs replaced by impute. Either is
# then calibrated to a probability, p = 1 / (1 + exp(-(intercept + coef * (raw - mean) / std))),
# and the cut-offs are on that probability.
# kind zones: flag if p >= flag_at, pass if p < pass_below, otherwise review (flag_at null =
# review-only). kind agreement: flag if every component is at or above its cut-off, pass if
# every one is below, otherwise review. Criteria are provisional and can be changed here.
"""


def refit(train: pd.DataFrame, y: np.ndarray, model: dict) -> dict:
    if model["type"] == "rule":
        return fit_rule(train, y, model["feature"])
    return fit_logistic(train, y, model["features"])


def final_component(d: pd.DataFrame, target: str, features: list[str], seed: int) -> tuple[dict, np.ndarray]:
    y = d[target].astype(int).to_numpy()
    choice = choose(d[features], y, d.participant_id, features, seed, benchmark=False)
    raw = np.full(len(d), np.nan)
    for f in sorted(d.fold.unique()):
        tr, te = (d.fold != f).to_numpy(), (d.fold == f).to_numpy()
        raw[te] = score_frame(refit(d[tr], y[tr], choice.model), d[te])
    cal = platt(raw, y)
    model = choice.model
    used = [model["feature"]] if model["type"] == "rule" else model["features"]
    comp = {"features": used, "model": model, "calibration": cal,
            "selection": {"kind": choice.kind, "inner_auc": choice.auc,
                          "rule": f"simplest candidate within {MAX_AUC_GAP} AUC of the best"}}
    return comp, calibrated(raw, cal)


def _evaluation(block: dict, ambiguous: bool = True) -> dict:
    a = block["all"]
    out = {k: a[k] for k in ("n", "positives", "flag", "review", "pass", "flag_precision", "recall",
                             "pilot_review_load")}
    out["ci"] = {k: v for k, v in block["ci"].items() if v is not None}
    if block.get("mean_auc") is not None:
        out["mean_fold_auc"] = block["mean_auc"]
    if ambiguous and block.get("ambiguous"):
        out["rater_split_clips"] = block["ambiguous"]["zones"]
    return out


def final(d: pd.DataFrame, dataset: Path, seed: int, config_path: Path) -> dict:
    p1, p2, p3, p4 = (json.loads((dataset / f"round2_part{i}.json").read_text()) for i in (1, 2, 3, 4))
    who = pd.read_csv(dataset / "round2_part2_clips.csv")[["clip", "who"]]
    d = d.merge(who, on="clip", how="left")
    pilot = (d.source == "pilot").to_numpy()
    y_ns, y_who = d.no_speech.to_numpy().astype(int), d.who.to_numpy().astype(int)

    sig, s_sig = final_component(d, "no_speech", SIGNAL + TASK, seed)
    asr, s_asr = final_component(d, "no_speech", ASR + TASK, seed)
    comb, s_comb = final_component(d, "no_speech", SIGNAL + ASR + TASK, seed)
    spk, s_spk = final_component(d, "who", SPEAKERS, seed)
    ag = fit_agreement(s_sig, s_asr, y_ns, pilot, TIER2["flag_precision"], TIER2["recall"],
                       TIER2["review_load"], "max_recall")
    comb_z = fit_three(s_comb, y_ns, pilot, TIER2["flag_precision"], TIER2["recall"], TIER2["review_load"])
    spk_z = fit_three(s_spk, y_who, pilot, TIER2["flag_precision"], SPEAKER_RECALL, TIER2["review_load"])

    no_speech_def = "speaker_majority is Nobody is speaking, Only background voices or Only music"
    config = {"checks": {
        "no_speech": {
            "definition": no_speech_def, "status": "working", "tier": 2, "kind": "agreement",
            "applies_to": "clips accepted on arrival: the arrival check (config clip_checks) already "
                          "rejects clear silence, so there is no separate tier-1 signal check",
            "choice": "(c) agreement of the signal and ASR checks, highest recall within the review limit",
            "components": {"signal": sig, "asr": asr},
            "cutoffs": {"signal": ag["a_at"], "asr": ag["b_at"]},
            "criteria": TIER2, "criteria_met": bool(ag["criteria_met"]),
            "evaluation": _evaluation(p1["tier2_agreement_max_recall"]),
            "alternative": {
                "choice": "(b) one model on signal and ASR features together; kept scored so phase 5 "
                          "can compare it with (c) on clips where they disagree",
                "kind": "zones", **comb, "zones": {k: comb_z[k] for k in ("flag_at", "pass_below")},
                "recall_limited": bool(comb_z["recall_limited"]),
                "evaluation": _evaluation(p1["tier2_combined"])},
        },
        "speaker": {
            "definition": "who is speaking: n_competing_speech >= 2, or speaker_majority is Two or more "
                          "main speakers or Only speech from a radio, TV or phone",
            "status": "working", "tier": 2, "kind": "zones", "review_only": True,
            "choice": "review-only at the lower-load setting (recall target 0.50) so the combined "
                      "unusable review load stays within the limit; no cut-off reaches 0.95 precision",
            **spk, "zones": {"flag_at": None, "pass_below": spk_z["pass_below"]},
            "criteria": {"recall": SPEAKER_RECALL, "review_load": TIER2["review_load"]},
            "evaluation": {**_evaluation(p2["speaker_check_low"]),
                           "by_component": p2["speaker_check_low"]["by_component"]},
        }},
        "unusable": {
            "definition": "usable_majority == 0",
            "checks": ["no_speech", "speaker"],
            "rule": "flag if any check flags, review if any is in review, otherwise pass; clips "
                    "rejected on arrival count as flagged",
            "evaluation": {"all_clips": _evaluation(p2["combined_decided"]["all"]),
                           "speech_clips": _evaluation(p2["combined_decided"]["speech_only"], False),
                           "auto_passed_unusable_by_group": p2["combined_decided"]["none_catches_by_group"]},
        },
        "descriptors": {
            "noise_band": {
                "feature": BAND_FEATURE, "direction": NOISE[BAND_FEATURE],
                "noticeable_at": p4["edges"][BAND_FEATURE]["noticeable_at"],
                "beyond_at": p4["edges"][BAND_FEATURE]["beyond_at"],
                "bands": "clean; noticeable (usable drops about 10 points, all words clear barely "
                         "moves); beyond_validated (noisier than the labelled clips can vouch for)",
                "validated_range": [p4["edges"][BAND_FEATURE]["beyond_at"], p4["labelled_range"][BAND_FEATURE][1]],
                "rule": f"noticeable: the noisiest run of ventiles with usable below {BAND_USABLE}; "
                        f"beyond_validated: past the {MIN_EVIDENCE}th noisiest labelled speech clip",
                "alternative": {"feature": "noise_floor_dbfs", "direction": "high",
                                "noticeable_at": p4["edges"]["noise_floor_dbfs"]["noticeable_at"],
                                "beyond_at": p4["edges"]["noise_floor_dbfs"]["beyond_at"]},
                "evaluation": {b: {"clips": v["n"], "all_words_clear": v["clear"], "usable": v["usable"]}
                               for b, v in p4["bands"][BAND_FEATURE]["rates"].items()},
                "use": "describes the dataset (and covers loud backgrounds such as music); not a check",
            },
            "speaker": {"features": ["spk_second_s", "spk_dominant_share", "spk_count", "spk_overlap_s"],
                        "use": "reported per clip as descriptors as well as feeding the speaker check"},
        },
        "dropped": {
            "no_speech_tier1_signal": "the arrival check already rejects clear silence; the strict "
                                      "signal check added 1 clip beyond it",
            "cut_off": "3 labelled examples; the best edge feature caught 1 of 3 at 10% pilot review "
                       "load. Phase 5 samples clips with high edge levels to look for real cut-offs",
            "music": f"raters tagged music in {p3['counts']['positives']} clips and judged none with a main "
                     "speaker unusable; the check found loud background rather than music (one noise-"
                     "floor rule; quiet music missed, noisy non-music clips in review). Loud backgrounds "
                     "are covered by the noise band. Evidence: round2_part3.json",
            "radio_tv_only": "3 staged examples (C10); no separate check, real cases come from verification",
            "too_quiet": "C2 (too quiet) clips got no too-quiet votes, probably because WhatsApp's gain "
                         "control raises quiet speech; nothing to calibrate",
        },
        "provenance": {"dataset": dataset.name, "clips": len(d), "folds": N_FOLDS, "seed": seed,
                       "bootstrap": N_BOOT, "date": date.today().isoformat(), "git_commit": git_commit(),
                       "script": "scripts/labelling/qc_checks_round2.py --part final",
                       "report": "docs/studies/qc-calibration/feature-search-report.md"},
    }
    config = _clean(config)

    # The config, read back through src/qc/checks.py, must score the clips as fitted here.
    rows = d.to_dict("records")
    res = [evaluate(r, config) for r in rows]
    for name, comp in config["checks"]["no_speech"]["components"].items():
        mine = calibrated(score_frame(comp["model"], d), comp["calibration"])
        theirs = np.array([r["no_speech"]["scores"][name] for r in res], dtype=float)
        assert np.allclose(mine, theirs), name
    title = "QC CHECKS"
    config_path.write_text(f"# {'=' * len(title)}\n# {title}\n# {'=' * len(title)}\n" + CONFIG_HEADER
                           + yaml.safe_dump(config, sort_keys=False, width=100))
    zones = pd.DataFrame({k: [r[k]["zone"] if isinstance(r[k], dict) else r[k] for r in res]
                          for k in ("no_speech", "no_speech_alternative", "speaker", "unusable", "noise_band")})
    zones.insert(0, "clip", d["clip"].to_numpy())
    zones.insert(1, "source", d.source.to_numpy())
    zones.to_csv(dataset / "round2_final_clips.csv", index=False)
    return {"final_fit_zones_all_clips_in_sample": {k: zones[k].value_counts().to_dict() for k in zones.columns[2:]},
            "cutoffs": {"agreement": ag, "combined": comb_z, "speaker": spk_z},
            "components": {k: {"kind": v["selection"]["kind"], "features": v["features"]}
                           for k, v in {"signal": sig, "asr": asr, "combined": comb, "speaker": spk}.items()}}


# ===
# RUN
# ===
def main(argv: list[str] | None = None) -> int:
    p = argparse.ArgumentParser(description=__doc__.split("\n")[0])
    p.add_argument("--dataset", type=Path, required=True)
    p.add_argument("--part", choices=["1", "2", "3", "4", "final"], required=True)
    p.add_argument("--config", type=Path, default=Path("config/qc_checks.yaml"), help="written by --part final")
    p.add_argument("--seed", type=int, default=SEED)
    args = p.parse_args(argv)
    d = load_data(args.dataset, args.seed)
    if args.part == "final":
        res = final(d, args.dataset, args.seed, args.config)
        print(f"wrote {args.config}")
    else:
        res = {"1": part1, "2": part2, "3": part3, "4": part4}[args.part](d, args.dataset, args.seed)
    out = args.dataset / f"round2_part{args.part}.json"
    out.write_text(json.dumps(_clean(res), indent=1, default=str))
    print(f"wrote {out}")
    return 0


if __name__ == "__main__":
    sys.exit(main())
