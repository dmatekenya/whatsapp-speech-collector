"""Feature search for the QC checks: grouped cross-validation by participant, then a final fit.

For each target (docs/studies/qc-calibration/feature-search-report.md):

1. Participants are dealt into folds (split.csv: clip, fold). Each outer fold is held out once.
2. On the other folds only: rank single features, compare a one-feature rule, the best
   two-feature logistic model, an L1 logistic model cut to its top features, and a shallow
   gradient-boosted model (a benchmark: not stored in the config) by inner grouped CV, and take
   the simplest deployable one within max_auc_gap of the best. Cut-offs (flag / review / pass)
   are fitted on the training clips where all raters agreed, against the criteria.
3. The held-out fold is scored with src/qc/checks.py, the function that will be used later.
4. Out-of-fold results are pooled: flag precision and pass miss rate with 95% intervals from a
   bootstrap over participants (resampled within fold); AUC per fold and their mean.
5. The same procedure on all clips gives the rules written to config/qc_checks.yaml.

Writes split.csv, oof.csv (clip-level scores and zones; private, stays in data/) and
search_results.json (aggregate numbers only) into the dataset folder, and the config.

    uv run python -m scripts.labelling.qc_feature_search \
        --dataset data/labelling/dataset/qc-2026-11 --config config/qc_checks.yaml
"""

import argparse
import itertools
import json
import subprocess
import sys
import warnings
from dataclasses import dataclass
from datetime import date
from pathlib import Path

import numpy as np
import pandas as pd
import yaml
from sklearn.ensemble import GradientBoostingClassifier
from sklearn.inspection import permutation_importance
from sklearn.linear_model import LogisticRegression
from sklearn.metrics import roc_auc_score

from src.qc.checks import FLAG, PASS, REVIEW, score, zone

# ========
# SETTINGS
# ========
SEED = 20261207
N_FOLDS = 5
INNER_FOLDS = 4
N_BOOT = 2000
MAX_FEATURES = 5
MAX_AUC_GAP = 0.02
PAIR_POOL = 6               # pairs are tried among this many best single features
MIN_FLAGGED = 5             # a flag zone needs at least this many unanimous training clips
L1_C_GRID = [0.01, 0.03, 0.1, 0.3, 1.0]

SIGNAL = ["duration_s", "mean_dbfs", "peak_dbfs", "active_ratio", "noise_floor_dbfs",
          "speech_level_dbfs", "level_snr_db", "relative_active_ratio", "wada_snr_db", "hf_ratio",
          "rolloff_hz", "flatness", "clipped_ratio", "vad_speech_ratio"]
ASR = ["word_count", "words_per_second", "avg_logprob", "logprob_missing", "compression_ratio",
       "empty_transcript", "cer", "wer"]
TASK = ["is_sentence"]

NO_SPEECH = {"Nobody is speaking", "Only background voices (no main speaker)", "Only music (no one speaking)"}
RATERS = ["R1", "R2", "R3"]

# Provisional go/no-go criteria; written to the config, where they can be changed.
CRITERIA = {
    "no_speech": {"flag_precision": 0.95, "pass_miss_rate": 0.05},
    "no_speech_asr": {"flag_precision": 0.95, "pass_miss_rate": 0.05},
    "unusable_speech": {"flag_precision": 0.90, "pass_miss_rate": 0.03},
    "music": {"flag_precision": 0.80, "pass_miss_rate": 0.10},
    "combined_drop": {"flag_precision": 0.90, "pass_miss_rate": 0.03},
}
STATUS = {"no_speech": "main", "no_speech_asr": "exploratory", "unusable_speech": "exploratory",
          "music": "exploratory"}
TARGETS = ["no_speech", "no_speech_asr", "unusable_speech", "music"]
# Candidate features per target. no_speech is the tier-1 check, so signal and task only;
# no_speech_asr is the same target with the ASR features as well, for comparison.
TIER1_ONLY = {"no_speech"}
DEFINITIONS = {
    "no_speech": "speaker_majority is Nobody is speaking, Only background voices or Only music",
    "no_speech_asr": "as no_speech; signal and ASR features allowed (comparison)",
    "unusable_speech": "usable_majority == 0, among clips with no_speech == 0 (includes unclear)",
    "music": "n_background_music >= 2",
    "combined_drop": "no_speech or usable_majority == 0 (information only)",
}


# =======
# TARGETS
# =======
def _rater_values(c: pd.DataFrame, column: str) -> list[pd.Series]:
    return [c[f"{r}_{column}"] for r in RATERS if f"{r}_{column}" in c]


def targets(c: pd.DataFrame) -> pd.DataFrame:
    """Per clip: target value (NaN outside its population) and unanimity (1 = all raters agree)."""
    t = pd.DataFrame({"clip": c["clip"]})
    ns = c.speaker_majority.isin(NO_SPEECH).astype(int)
    votes = pd.concat([v.isin(NO_SPEECH).where(v.notna()) for v in _rater_values(c, "speaker")], axis=1)
    t["no_speech"] = ns
    t["no_speech_unanimous"] = (votes.nunique(axis=1) == 1).astype(int)
    t["no_speech_asr"], t["no_speech_asr_unanimous"] = t["no_speech"], t["no_speech_unanimous"]

    unusable = (c.usable_majority == 0).astype(int)
    t["unusable_speech"] = unusable.where(ns == 0)
    t["unusable_speech_unanimous"] = c.usable_unanimous.fillna(0).astype(int)

    t["music"] = (c.n_background_music >= 2).astype(int)
    t["music_unanimous"] = ((c.n_background_music == 0) | (c.n_background_music == c.n_raters)).astype(int)

    t["combined_drop"] = ((ns == 1) | (unusable == 1)).astype(int)
    return t


# =====
# FOLDS
# =====
def make_folds(c: pd.DataFrame, n_folds: int, seed: int) -> pd.Series:
    """Fold per clip, by participant. Participants are grouped (staged only, both sources, pilot
    only), shuffled within each group and dealt round-robin, so every fold gets staged ones."""
    rng = np.random.default_rng(seed)
    sources = c.groupby("participant_id").source.agg(lambda s: "both" if s.nunique() > 1 else s.iloc[0])
    fold_of, position = {}, 0
    for group in ["staged", "both", "pilot"]:
        people = sorted(sources[sources == group].index)
        for p in rng.permutation(people):
            fold_of[p] = position % n_folds
            position += 1
    return c.participant_id.map(fold_of)


def inner_folds(groups: pd.Series, k: int, seed: int) -> list[np.ndarray]:
    """Grouped folds (participant), as boolean test masks over the given rows."""
    people = np.array(sorted(groups.unique()))
    order = np.random.default_rng(seed).permutation(people)
    assign = {p: i % k for i, p in enumerate(order)}
    f = groups.map(assign).to_numpy()
    return [f == i for i in range(k)]


# ======
# MODELS
# ======
# Deployable models are dicts in the config's format, scored by score_frame (vectorised) and
# by src/qc/checks.score (one clip): the two are checked to agree on every clip.
def fit_rule(X: pd.DataFrame, y: np.ndarray, feature: str) -> dict:
    impute = float(X[feature].median())
    x = X[feature].fillna(impute).to_numpy()
    direction = "high" if _auc(y, x) >= 0.5 else "low"
    return {"type": "rule", "feature": feature, "direction": direction, "impute": impute}


def fit_logistic(X: pd.DataFrame, y: np.ndarray, features: list[str], C: float = 1.0) -> dict:
    impute = X[features].median()
    Z = X[features].fillna(impute)
    center, scale = Z.mean(), Z.std(ddof=0).replace(0, 1.0)
    model = LogisticRegression(C=C, max_iter=5000).fit(((Z - center) / scale).to_numpy(), y)
    return {"type": "logistic", "features": list(features),
            "coef": [float(v) for v in model.coef_[0]], "intercept": float(model.intercept_[0]),
            "center": [float(center[f]) for f in features], "scale": [float(scale[f]) for f in features],
            "impute": [float(impute[f]) for f in features]}


def score_frame(model: dict, X: pd.DataFrame) -> np.ndarray:
    if model["type"] == "rule":
        x = X[model["feature"]].astype(float).fillna(model["impute"]).to_numpy()
        return x if model["direction"] == "high" else -x
    Z = X[model["features"]].astype(float).fillna(pd.Series(model["impute"], index=model["features"]))
    z = model["intercept"] + ((Z - model["center"]) / model["scale"]).to_numpy() @ np.array(model["coef"])
    return 1.0 / (1.0 + np.exp(-z))


def _auc(y: np.ndarray, s: np.ndarray) -> float:
    y = np.asarray(y)
    return float(roc_auc_score(y, s)) if 0 < y.sum() < len(y) else float("nan")


def _impute(X: pd.DataFrame, ref: pd.DataFrame) -> pd.DataFrame:
    return X.fillna(ref.median()).fillna(0.0)


def inner_auc(X: pd.DataFrame, y: np.ndarray, groups: pd.Series, fit, seed: int) -> float:
    """Pooled inner out-of-fold AUC of fit(X_train, y_train) -> scorer(X_test)."""
    s = np.full(len(y), np.nan)
    for test in inner_folds(groups, INNER_FOLDS, seed):
        train = ~test
        if y[train].sum() == 0 or y[train].sum() == train.sum():
            return float("nan")
        s[test] = fit(X[train], y[train])(X[test])
    return _auc(y, s)


@dataclass
class Choice:
    model: dict
    kind: str
    auc: dict            # inner-CV AUC of each candidate
    gbm_top: list        # the GBM's top features (permutation importance)
    singles: dict        # single-feature AUC (training rows, direction-free: max(AUC, 1-AUC))


def choose(X: pd.DataFrame, y: np.ndarray, groups: pd.Series, features: list[str], seed: int,
           benchmark: bool = True) -> Choice:
    """Pick the simplest deployable model within MAX_AUC_GAP of the best, by inner grouped CV.

    benchmark=False skips the GBM (slow; used only as a yardstick), e.g. inside nested CV."""
    usable = [f for f in features if X[f].notna().any() and X[f].nunique() > 1]
    singles = {}
    for f in usable:
        a = _auc(y, X[f].fillna(X[f].median()).to_numpy())
        singles[f] = max(a, 1 - a)
    ranked = sorted(singles, key=singles.get, reverse=True)

    def rule_fit(f):
        def fit(Xt, yt):
            m = fit_rule(Xt, yt, f)
            return lambda Xs: score_frame(m, Xs)
        return fit

    def logit_fit(fs, C=1.0):
        def fit(Xt, yt):
            m = fit_logistic(Xt, yt, fs, C)
            return lambda Xs: score_frame(m, Xs)
        return fit

    cand = {}
    rule_auc = {f: inner_auc(X, y, groups, rule_fit(f), seed) for f in ranked}
    best_rule = max(rule_auc, key=lambda f: np.nan_to_num(rule_auc[f], nan=-1))
    cand["rule"] = (rule_auc[best_rule], 1, lambda: fit_rule(X, y, best_rule))

    pairs = list(itertools.combinations(ranked[:PAIR_POOL], 2))
    pair_auc = {p: inner_auc(X, y, groups, logit_fit(list(p)), seed) for p in pairs}
    if pair_auc:
        best_pair = max(pair_auc, key=lambda p: np.nan_to_num(pair_auc[p], nan=-1))
        cand["pair"] = (pair_auc[best_pair], 2, lambda: fit_logistic(X, y, list(best_pair)))

    # L1: choose C by inner CV on all features, keep the top MAX_FEATURES by |coef|, refit.
    Xi = _impute(X[usable], X[usable])
    Zs = (Xi - Xi.mean()) / Xi.std(ddof=0).replace(0, 1.0)

    def l1_fit(C):
        def fit(Xt, yt):
            m = LogisticRegression(C=C, l1_ratio=1.0, solver="saga", max_iter=20000).fit(Xt.to_numpy(), yt)
            return lambda Xs: m.decision_function(Xs.to_numpy())
        return fit

    with warnings.catch_warnings():
        warnings.simplefilter("ignore")
        c_auc = {C: inner_auc(Zs, y, groups, l1_fit(C), seed) for C in L1_C_GRID}
        best_c = max(c_auc, key=lambda C: np.nan_to_num(c_auc[C], nan=-1))
        l1 = LogisticRegression(C=best_c, l1_ratio=1.0, solver="saga", max_iter=20000).fit(Zs.to_numpy(), y)
    coefs = pd.Series(np.abs(l1.coef_[0]), index=usable)
    l1_top = list(coefs[coefs > 0].sort_values(ascending=False).index[:MAX_FEATURES])
    if len(l1_top) > 2:
        cand["l1"] = (inner_auc(X, y, groups, logit_fit(l1_top), seed), len(l1_top),
                      lambda: fit_logistic(X, y, l1_top))

    # Shallow GBM: a benchmark of how much signal a flexible model finds (not deployable here).
    def gbm_fit(fs):
        def fit(Xt, yt):
            m = GradientBoostingClassifier(max_depth=2, n_estimators=100, learning_rate=0.1,
                                           subsample=0.8, random_state=seed)
            ref = Xt[fs]
            m.fit(_impute(ref, ref).to_numpy(), yt)
            return lambda Xs: m.predict_proba(_impute(Xs[fs], ref).to_numpy())[:, 1]
        return fit

    if not benchmark:
        aucs = {k: v[0] for k, v in cand.items()}
        best = np.nanmax(list(aucs.values()))
        chosen = next(k for k in ["rule", "pair", "l1"] if k in cand and cand[k][0] >= best - MAX_AUC_GAP)
        return Choice(cand[chosen][2](), chosen, aucs, [], singles)

    gbm = GradientBoostingClassifier(max_depth=2, n_estimators=100, learning_rate=0.1,
                                     subsample=0.8, random_state=seed).fit(Xi.to_numpy(), y)
    imp = permutation_importance(gbm, Xi.to_numpy(), y, scoring="roc_auc", n_repeats=10, random_state=seed)
    gbm_top = list(pd.Series(imp.importances_mean, index=usable).sort_values(ascending=False).index[:MAX_FEATURES])
    gbm_auc = inner_auc(X, y, groups, gbm_fit(gbm_top), seed)

    aucs = {k: v[0] for k, v in cand.items()} | {"gbm": gbm_auc}
    best = np.nanmax(list(aucs.values()))
    # Simplest deployable candidate within the gap of the best; else the best deployable one.
    for kind in ["rule", "pair", "l1"]:
        if kind in cand and cand[kind][0] >= best - MAX_AUC_GAP:
            chosen = kind
            break
    else:
        chosen = max(cand, key=lambda k: np.nan_to_num(cand[k][0], nan=-1))
    return Choice(cand[chosen][2](), chosen, aucs, gbm_top, singles)


# ========
# CUT-OFFS
# ========
def fit_zones(s: np.ndarray, y: np.ndarray, precision: float, miss: float) -> dict:
    """flag_at: the lowest cut-off whose flagged clips (score >= flag_at) reach the precision,
    with at least MIN_FLAGGED of them; pass_below: the highest cut-off whose passed clips
    (score < pass_below) stay within the miss rate. Cut-offs sit midway between scores.
    None when no cut-off meets the criterion. pass_below never exceeds flag_at."""
    order = np.argsort(s)
    s, y = s[order], y[order]
    values = np.unique(s)
    mids = np.concatenate([[values[0] - 1e-9], (values[:-1] + values[1:]) / 2, [values[-1] + 1e-9]])
    flag_at = pass_below = None
    for t in mids:  # ascending: the first that works flags the most
        flagged = s >= t
        n = flagged.sum()
        if n >= MIN_FLAGGED and y[flagged].mean() >= precision:
            flag_at = float(t)
            break
    for t in mids[::-1]:  # descending: the first that works passes the most
        passed = s < t
        if passed.sum() and y[passed].mean() <= miss:
            pass_below = float(t)
            break
    if flag_at is not None and pass_below is not None and pass_below > flag_at:
        pass_below = flag_at
    return {"flag_at": flag_at, "pass_below": pass_below}


# =======
# FIT ONE
# =======
def features_for(target: str) -> list[str]:
    return SIGNAL + TASK + ([] if target in TIER1_ONLY else ASR)


def fit_target(data: pd.DataFrame, target: str, seed: int) -> dict:
    """Choose the model and fit the cut-offs for one target on the given (training) clips."""
    pop = data[data[target].notna()]
    X, y = pop[features_for(target)], pop[target].astype(int).to_numpy()
    choice = choose(X, y, pop.participant_id, features_for(target), seed)
    s = score_frame(choice.model, X)
    unanimous = pop[f"{target}_unanimous"].to_numpy() == 1
    crit = CRITERIA[target]
    zones = fit_zones(s[unanimous], y[unanimous], crit["flag_precision"], crit["pass_miss_rate"])
    used = [choice.model["feature"]] if choice.model["type"] == "rule" else choice.model["features"]
    return {"model": choice.model, "zones": zones, "kind": choice.kind, "inner_auc": choice.auc,
            "gbm_top": choice.gbm_top, "singles": choice.singles,
            "tier": 2 if any(f in ASR for f in used) else 1, "features": used}


def checks_config(fits: dict) -> dict:
    return {"targets": {t: {"model": f["model"], "zones": f["zones"]} for t, f in fits.items()},
            "combined_drop": {"targets": ["no_speech", "unusable_speech"]}}


def evaluate(features: dict, config: dict) -> dict:
    """Score and zone per round-1 target, plus the combined drop (information only): flag if any
    of its targets is flagged, pass if all pass, review otherwise; its score the highest."""
    out = {}
    for t, target in config["targets"].items():
        s = score(features, target["model"])
        out[t] = {"score": s, "zone": zone(s, target["zones"])}
    parts = [out[t] for t in config["combined_drop"]["targets"]]
    zones = {p["zone"] for p in parts}
    scores = [p["score"] for p in parts if p["score"] is not None]
    out["combined_drop"] = {"score": max(scores) if scores else None,
                            "zone": FLAG if FLAG in zones else PASS if zones == {PASS} else REVIEW}
    return out


# ==========
# EVALUATION
# ==========
def zone_stats(y: np.ndarray, z: np.ndarray) -> dict:
    flagged, passed = z == FLAG, z == PASS
    return {"n": len(y), "positives": int(y.sum()),
            "flag": int(flagged.sum()), "review": int((z == REVIEW).sum()), "pass": int(passed.sum()),
            "flag_true": int(y[flagged].sum()), "pass_missed": int(y[passed].sum()),
            "flag_precision": float(y[flagged].mean()) if flagged.any() else None,
            "pass_miss_rate": float(y[passed].mean()) if passed.any() else None,
            # Share of problems that are flagged or sent to review (not auto-passed). The pass miss
            # rate alone is met by passing everything when problems are rarer than its limit.
            "recall": float(1 - y[passed].sum() / y.sum()) if y.sum() else None,
            "flag_recall": float(y[flagged].sum() / y.sum()) if y.sum() else None}


def bootstrap(frame: pd.DataFrame, target: str, seed: int, with_auc: bool) -> dict:
    """95% intervals: participants resampled with replacement within each fold."""
    rng = np.random.default_rng(seed)
    by_fold = {f: g for f, g in frame.groupby("fold")}
    people = {f: g.participant_id.unique() for f, g in by_fold.items()}
    parts = {f: {p: g[g.participant_id == p] for p in people[f]} for f, g in by_fold.items()}
    prec, miss, auc = [], [], []
    for _ in range(N_BOOT):
        sample, fold_aucs = [], []
        for f in by_fold:
            pick = rng.choice(people[f], size=len(people[f]), replace=True)
            fs = pd.concat([parts[f][p] for p in pick])
            sample.append(fs)
            if with_auc:
                fold_aucs.append(_auc(fs[target].to_numpy(), fs["score"].to_numpy()))
        b = pd.concat(sample)
        y, z = b[target].to_numpy(), b["zone"].to_numpy()
        if (z == FLAG).any():
            prec.append(y[z == FLAG].mean())
        if (z == PASS).any():
            miss.append(y[z == PASS].mean())
        if with_auc:
            auc.append(np.nanmean(fold_aucs))

    def ci(v):
        return [float(np.percentile(v, 2.5)), float(np.percentile(v, 97.5))] if len(v) else None

    return {"flag_precision": ci(prec), "pass_miss_rate": ci(miss), "auc": ci(auc) if with_auc else None}


def verdict(stats: dict, crit: dict) -> dict:
    p, m = stats["flag_precision"], stats["pass_miss_rate"]
    return {"flag_precision": None if p is None else bool(p >= crit["flag_precision"]),
            "pass_miss_rate": None if m is None else bool(m <= crit["pass_miss_rate"])}


def summarise(oof: pd.DataFrame, target: str, seed: int, with_auc: bool = True) -> dict:
    pop = oof[oof[target].notna()].copy()
    pop[target] = pop[target].astype(int)
    y, z = pop[target].to_numpy(), pop["zone"].to_numpy()
    out = {"all": zone_stats(y, z)}
    if with_auc:
        fold_auc = {int(f): _auc(g[target].to_numpy(), g["score"].to_numpy()) for f, g in pop.groupby("fold")}
        out["fold_auc"] = fold_auc
        out["mean_auc"] = float(np.nanmean(list(fold_auc.values())))
    out["ci"] = bootstrap(pop, target, seed, with_auc)
    out["verdict"] = verdict(out["all"], CRITERIA[target])
    uni = pop[pop[f"{target}_unanimous"] == 1] if f"{target}_unanimous" in pop else None
    if uni is not None:
        out["unanimous"] = zone_stats(uni[target].to_numpy(), uni["zone"].to_numpy())
    out["by_source"] = {s: zone_stats(g[target].to_numpy(), g["zone"].to_numpy()) for s, g in pop.groupby("source")}
    out["by_condition"] = {str(cnd): zone_stats(g[target].to_numpy(), g["zone"].to_numpy())
                           for cnd, g in pop.groupby(pop.condition.fillna("pilot"))}
    return out


# ===
# RUN
# ===
def load(dataset: Path) -> pd.DataFrame:
    c = pd.read_csv(dataset / "clips.csv")
    sig = pd.read_csv(dataset / "signal_features.csv")
    asr = pd.read_csv(dataset / "asr_features.csv").drop(columns=["is_sentence"], errors="ignore")
    t = targets(c)
    d = c[["clip", "source", "participant_id", "condition", "task"]].merge(t, on="clip")
    d = d.merge(sig, on="clip").merge(asr, on="clip", how="left")
    d["is_sentence"] = (d.task == "sentence").astype(float)
    return d


def git_commit() -> str:
    try:
        return subprocess.check_output(["git", "rev-parse", "--short=12", "HEAD"], text=True).strip()
    except (OSError, subprocess.CalledProcessError):
        return "unknown"


def _clean(o):
    if isinstance(o, dict):
        return {str(k): _clean(v) for k, v in o.items()}
    if isinstance(o, list | tuple):
        return [_clean(v) for v in o]
    if isinstance(o, float | np.floating):
        return None if not np.isfinite(o) else round(float(o), 6)
    if isinstance(o, np.integer):
        return int(o)
    return o


def main(argv: list[str] | None = None) -> int:
    p = argparse.ArgumentParser(description=__doc__.split("\n")[0])
    p.add_argument("--dataset", type=Path, required=True)
    # Round 1 wrote config/qc_checks.yaml; round 2 (qc_checks_round2.py --part final) now does.
    p.add_argument("--config", type=Path, required=True)
    p.add_argument("--seed", type=int, default=SEED)
    args = p.parse_args(argv)

    d = load(args.dataset)
    d["fold"] = make_folds(d, N_FOLDS, args.seed)
    d[["clip", "fold"]].to_csv(args.dataset / "split.csv", index=False)

    results = {"folds": {}, "targets": {}}
    for f, g in d.groupby("fold"):
        results["folds"][int(f)] = {"participants": int(g.participant_id.nunique()), "clips": len(g),
                                    "by_source": g.source.value_counts().to_dict(),
                                    "positives": {t: int(g[t].fillna(0).sum()) for t in TARGETS + ["combined_drop"]}}

    # Outer cross-validation: choose and fit on the other folds, score the held-out fold.
    oof_rows, per_fold = [], {t: [] for t in TARGETS}
    for f in sorted(d.fold.unique()):
        train, test = d[d.fold != f], d[d.fold == f]
        fits = {t: fit_target(train, t, args.seed + int(f)) for t in TARGETS}
        for t in TARGETS:
            per_fold[t].append({"fold": int(f), "kind": fits[t]["kind"], "features": fits[t]["features"],
                                "zones": fits[t]["zones"], "inner_auc": fits[t]["inner_auc"],
                                "gbm_top": fits[t]["gbm_top"]})
        config = checks_config(fits)
        for row in test.to_dict("records"):
            res = evaluate(row, config)
            oof_rows.append({"clip": row["clip"], "fold": int(f),
                             **{f"{t}_score": res[t]["score"] for t in res},
                             **{f"{t}_zone": res[t]["zone"] for t in res}})
        print(f"fold {f}: " + ", ".join(f"{t} {fits[t]['kind']} {fits[t]['features']}" for t in TARGETS), file=sys.stderr)
    oof = d.merge(pd.DataFrame(oof_rows), on=["clip", "fold"])
    oof.drop(columns=SIGNAL + ASR + TASK).to_csv(args.dataset / "oof.csv", index=False)

    # Single features, out of fold: direction from the training folds, raw value as the score.
    single_oof = {}
    for t in TARGETS:
        pop = d[d[t].notna()]
        rows = []
        for feat in features_for(t):
            scores = pd.Series(np.nan, index=pop.index)
            for f in sorted(pop.fold.unique()):
                tr, te = pop[pop.fold != f], pop[pop.fold == f]
                if tr[feat].notna().sum() == 0:
                    continue
                m = fit_rule(tr, tr[t].astype(int).to_numpy(), feat)
                scores[te.index] = score_frame(m, te)
            frame = pop.assign(score=scores)[["participant_id", "fold", t, "score"]].dropna().assign(zone=REVIEW)
            frame[t] = frame[t].astype(int)
            fold_auc = [_auc(g[t].to_numpy(), g.score.to_numpy()) for _, g in frame.groupby("fold")]
            ci = bootstrap(frame, t, args.seed, True)["auc"]
            rows.append({"feature": feat, "mean_fold_auc": float(np.nanmean(fold_auc)), "ci": ci,
                         "coverage": float(pop[feat].notna().mean())})
        single_oof[t] = sorted(rows, key=lambda r: -np.nan_to_num(r["mean_fold_auc"]))

    for t in TARGETS:
        frame = oof.rename(columns={f"{t}_score": "score", f"{t}_zone": "zone"})
        results["targets"][t] = {"definition": DEFINITIONS[t], "criteria": CRITERIA[t],
                                 "per_fold": per_fold[t], "oof": summarise(frame, t, args.seed),
                                 "single_features": single_oof[t]}
    frame = oof.rename(columns={"combined_drop_score": "score", "combined_drop_zone": "zone"})
    results["targets"]["combined_drop"] = {"definition": DEFINITIONS["combined_drop"],
                                           "criteria": CRITERIA["combined_drop"],
                                           "oof": summarise(frame, "combined_drop", args.seed, with_auc=False)}

    # Final fit on all clips, written to the config.
    final = {t: fit_target(d, t, args.seed) for t in TARGETS}
    config = checks_config(final)
    for t in TARGETS:
        f = final[t]
        config["targets"][t] = {
            "definition": DEFINITIONS[t], "status": STATUS[t], "tier": f["tier"], "features": f["features"],
            "model": f["model"], "zones": f["zones"], "criteria": CRITERIA[t],
            "selection": {"kind": f["kind"], "inner_auc": f["inner_auc"], "gbm_top_features": f["gbm_top"]},
        }
    config["combined_drop"] = {"targets": ["no_speech", "unusable_speech"], "criteria": CRITERIA["combined_drop"],
                               "note": "information only"}
    config["provenance"] = {"dataset": args.dataset.name, "clips": len(d), "folds": N_FOLDS, "seed": args.seed,
                            "date": date.today().isoformat(), "git_commit": git_commit(),
                            "script": "scripts/labelling/qc_feature_search.py",
                            "report": "docs/studies/qc-calibration/feature-search-report.md"}
    results["final"] = {t: {k: final[t][k] for k in ("kind", "features", "tier", "zones", "inner_auc", "gbm_top")}
                        for t in TARGETS}
    final_zones = {}
    for t in TARGETS:
        res = [evaluate(r, config)[t]["zone"] for r in d.to_dict("records")]
        s1 = np.array([evaluate(r, config)[t]["score"] for r in d.to_dict("records")], dtype=float)
        s2 = score_frame(final[t]["model"], d)
        assert np.allclose(s1, s2), f"{t}: checks.score and score_frame disagree"
        final_zones[t] = pd.Series(res).value_counts().to_dict()
    results["final_zones_all_clips"] = final_zones
    (args.dataset / "search_results.json").write_text(json.dumps(_clean(results), indent=1))
    write_config(args.config, _clean(config))
    print(json.dumps(_clean({t: results["targets"][t]["oof"]["all"] for t in results["targets"]}), indent=1))
    return 0


def write_config(path: Path, config: dict) -> None:
    title = "QC CHECKS"
    header = f"# {'=' * len(title)}\n# {title}\n# {'=' * len(title)}\n"
    header += """# config/qc_checks.yaml: per target, the features, the rule or logistic model, the three
# zones and the go/no-go criteria. Read by src/qc/checks.py. Written by
# scripts/labelling/qc_feature_search.py from the QC calibration study; see
# docs/studies/qc-calibration/feature-search-report.md. Measurement only: nothing in the bot,
# the worker or the ASR batch uses it yet.
#
# Zones: flag if score >= flag_at, pass if score < pass_below, otherwise review (null = no such
# zone). Rules score the feature itself, negated when direction is "low" (so their cut-offs are
# negated too). Logistic models score a probability: z = intercept + sum(coef * (x - center) /
# scale), missing inputs replaced by impute. Criteria are provisional and can be changed here.
"""
    path.write_text(header + yaml.safe_dump(config, sort_keys=False, width=100))


if __name__ == "__main__":
    sys.exit(main())
