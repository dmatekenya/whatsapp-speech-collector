"""Supervisor (tier-3) verdicts against the round-2 QC checks and the labelled clips.

Input: the export from scripts/labelling/droplet/tier3_export.py (private, in
data/labelling/private/), the labelling key and clips.csv of the dataset, and config/qc_checks.yaml.
Writes tier3_analysis.json (aggregate numbers only) into the dataset folder:

- noise: where noise (and unclear) rejections fall in the noise bands, against accepted clips,
  with single-feature AUCs (95% bootstrap over clips: the export has no participant IDs);
- no_speech: how the ASR rule (b) and the ASR side of rule (c) score each group;
- arrival: verdicts on clips the arrival check rejected;
- labelled: tier-3 clips among the labelled clips, verdicts against the raters' usable majority.

    uv run python -m scripts.labelling.qc_tier3_analysis \
        --tier3 data/labelling/private/tier3_features.csv \
        --dataset data/labelling/dataset/qc-2026-11 --key data/labelling/keys/qc-2026-11-key.csv
"""

import argparse
import json
import sys
from pathlib import Path

import numpy as np
import pandas as pd

from scripts.labelling.qc_feature_search import _auc, _clean
from src.qc.checks import load_checks, noise_band, run_check, score

BANDS = ["clean", "noticeable", "beyond_validated"]
# Direction: "high" = a high value suggests the problem.
NOISE = {"level_snr_db": "low", "noise_floor_dbfs": "high", "wada_snr_db": "low", "flatness": "high",
         "speech_level_dbfs": "low"}
N_BOOT = 2000
SEED = 20261209


# ======
# GROUPS
# ======
def group(t: pd.DataFrame) -> pd.Series:
    return pd.Series(np.where(t.verdict == "accept", "accept", "reject:" + t.reason.fillna("")), index=t.index)


def auc_ci(y: np.ndarray, x: np.ndarray, seed: int) -> dict:
    rng = np.random.default_rng(seed)
    boots = []
    for _ in range(N_BOOT):
        i = rng.integers(0, len(y), len(y))
        if 0 < y[i].sum() < len(i):
            boots.append(_auc(y[i], x[i]))
    return {"auc": _auc(y, x), "ci": [float(np.percentile(boots, 2.5)), float(np.percentile(boots, 97.5))]}


# ========
# ANALYSES
# ========
def noise(t: pd.DataFrame, config: dict) -> dict:
    nb = config["descriptors"]["noise_band"]
    rows = t.to_dict("records")
    t = t.assign(band_level_snr=[noise_band(r, nb) for r in rows],
                 band_noise_floor=[noise_band(r, nb["alternative"]) for r in rows])
    out = {}
    for b in ("band_level_snr", "band_noise_floor"):
        out[b] = {"by_group": pd.crosstab(t.grp, t[b]).reindex(columns=BANDS, fill_value=0).to_dict("index"),
                  "noise_reject_rate": t.groupby(b).apply(lambda g: (g.reason == "noise").mean()).to_dict(),
                  "any_reject_rate": t.groupby(b).apply(lambda g: (g.verdict == "reject").mean()).to_dict(),
                  "clips": t[b].value_counts().to_dict()}
    out["medians"] = t.groupby("grp")[list(NOISE)].median().to_dict("index")
    accepted = t[t.verdict == "accept"]
    out["auc_vs_accepted"] = {}
    for reason in ("noise", "unclear"):
        s = pd.concat([accepted, t[t.reason == reason]])
        y = (s.reason == reason).astype(int).to_numpy()
        out["auc_vs_accepted"][reason] = {
            f: auc_ci(y, (s[f].fillna(s[f].median()) * (1 if d == "high" else -1)).to_numpy(), SEED)
            for f, d in NOISE.items()}
    return out


def no_speech(t: pd.DataFrame, config: dict) -> dict:
    ns = config["checks"]["no_speech"]
    asr = ns["components"]["asr"]
    rows = t.to_dict("records")
    b = [run_check(r, ns["alternative"])["zone"] if r["has_whisper_b"] else "no_transcript" for r in rows]
    c_asr = ["no_transcript" if not r["has_whisper_b"] else
             "at_or_above" if score(r, asr["model"], asr["calibration"]) >= ns["cutoffs"]["asr"] else "below"
             for r in rows]
    t = t.assign(b=b, c_asr=c_asr)
    return {"rule_b": pd.crosstab(t.grp, t.b).to_dict("index"),
            "rule_c_asr_component": pd.crosstab(t.grp, t.c_asr).to_dict("index"),
            "accepted_rule_b_by_source": pd.crosstab(t[t.verdict == "accept"].source,
                                                     t[t.verdict == "accept"].b).to_dict("index"),
            "no_speech_rejections_qc_status": t[t.reason == "no_speech"].qc_status.value_counts().to_dict()}


def arrival(t: pd.DataFrame) -> dict:
    r = t[t.qc_status == "rejected"]
    return {"clips": len(r), "by_group": r.grp.value_counts().to_dict(),
            "accepted_over_30s": int(((r.verdict == "accept") & (r.duration_s > 30)).sum()),
            "accepted_under_5s": int(((r.verdict == "accept") & (r.duration_s < 5)).sum())}


def labelled(t: pd.DataFrame, dataset: Path, key: Path) -> dict:
    k = pd.read_csv(key)[["clip", "recording_id"]]
    c = pd.read_csv(dataset / "clips.csv")[["clip", "usable_majority", "usable_unanimous", "n_background_noise",
                                             "transcribability_majority"]]
    m = t.merge(k, on="recording_id").merge(c, on="clip")
    usable = m.usable_majority.map({1: "usable", 0: "unusable"}).fillna("tie")
    a = m.dropna(subset=["usable_majority"])
    agree = float(((a.verdict == "accept") == (a.usable_majority == 1)).mean())
    return {"clips": len(m), "by_source": m.source.value_counts().to_dict(),
            "verdict_vs_usable_majority": pd.crosstab(m.grp, usable).to_dict("index"),
            "rejected_usable_unanimous": int(((m.verdict == "reject") & (m.usable_unanimous == 1)).sum()),
            "rejected_all_words_clear": int(((m.verdict == "reject")
                                             & (m.transcribability_majority == "All: every word clear")).sum()),
            "noise_votes": m.groupby("grp").agg(
                clips=("clip", "size"), two_or_more=("n_background_noise", lambda v: float((v >= 2).mean())),
                one_or_more=("n_background_noise", lambda v: float((v >= 1).mean())),
                median_level_snr_db=("level_snr_db", "median")).to_dict("index"),
            "agreement": agree}


def main(argv: list[str] | None = None) -> int:
    p = argparse.ArgumentParser(description=__doc__.split("\n")[0])
    p.add_argument("--tier3", type=Path, required=True)
    p.add_argument("--dataset", type=Path, required=True)
    p.add_argument("--key", type=Path, required=True)
    p.add_argument("--config", type=Path, default=Path("config/qc_checks.yaml"))
    args = p.parse_args(argv)
    t = pd.read_csv(args.tier3)
    t["grp"] = group(t)
    config = load_checks(args.config)
    res = {"recordings": len(t), "verdicts": t.grp.value_counts().to_dict(),
           "reversed": int(t.reversed.sum()), "by_source": pd.crosstab(t.source, t.verdict).to_dict("index"),
           "has_whisper_b": int(t.has_whisper_b.sum()),
           "noise": noise(t, config), "no_speech": no_speech(t, config), "arrival": arrival(t),
           "labelled": labelled(t, args.dataset, args.key)}
    out = args.dataset / "tier3_analysis.json"
    out.write_text(json.dumps(_clean(res), indent=1, default=str))
    print(f"wrote {out}")
    return 0


if __name__ == "__main__":
    sys.exit(main())
