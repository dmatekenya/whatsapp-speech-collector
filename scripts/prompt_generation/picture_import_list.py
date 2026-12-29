"""Build the import list for a reviewed picture batch.

Joins the dashboard labels export to the review manifest, keeps one final
label per picture (adjudication wins), keeps usable pictures with a real
domain, and writes the import list (also the batch's provenance record).

Usage (from the repo root):
    uv run python scripts/prompt_generation/picture_import_list.py
    uv run python scripts/prompt_generation/picture_import_list.py \
        --labels path/to/labels.csv --manifest path/to/manifest.csv
"""

import argparse
import sys
from pathlib import Path

import pandas as pd

# ========
# SETTINGS
# ========
BATCH = "2026-11-labelling-1"
REVIEW_DIR = Path("data/prompts/images/review") / BATCH
DEFAULT_LABELS = REVIEW_DIR / "masakhane-picture-r1-labels.csv"
DEFAULT_MANIFEST = REVIEW_DIR / "manifest.csv"
DEFAULT_OUT = REVIEW_DIR / f"{BATCH}-import-list.csv"

OUT_COLUMNS = [
    "candidate_id", "file_name", "domain", "topic", "topic_other_text", "title",
    "source", "source_category", "licence", "licence_url", "creator", "source_url",
    "n_labels", "label_role", "supervisor_status",
]


# =====================
# ONE LABEL PER PICTURE
# =====================
def final_labels(labels: pd.DataFrame) -> pd.DataFrame:
    """Adjudicated label wins; otherwise the latest annotator label.
    (Double-labelled pictures without adjudication all agree.)"""
    labels = labels.copy()
    labels["labelled_at"] = pd.to_datetime(labels["labelled_at"], utc=True, format="mixed")
    labels = labels.sort_values("labelled_at")

    adj = labels[labels["label_role"] == "adjudication"].groupby("candidate_id").tail(1)
    rest = labels[~labels["candidate_id"].isin(adj["candidate_id"])].groupby("candidate_id").tail(1)
    final = pd.concat([adj, rest], ignore_index=True)
    final["n_labels"] = final["candidate_id"].map(labels["candidate_id"].value_counts())

    assert final["candidate_id"].is_unique
    return final


# ==================
# JOIN WITH MANIFEST
# ==================
def join_manifest(final: pd.DataFrame, manifest: pd.DataFrame) -> pd.DataFrame:
    if not manifest["candidate_id"].is_unique:
        sys.exit("manifest has duplicate candidate_id values; stopping")

    pics = final.merge(manifest, on="candidate_id", how="left", indicator=True)
    unmatched = pics[pics["_merge"] == "left_only"]
    if len(unmatched):
        print(f"WARNING: {len(unmatched)} labelled pictures not in manifest, e.g.",
              unmatched["candidate_id"].head(5).tolist())
    return pics[pics["_merge"] == "both"].drop(columns="_merge")


# ======
# FILTER
# ======
def to_import(pics: pd.DataFrame) -> pd.DataFrame:
    keep = (
        pics["usable"].eq("yes")
        & pics["domain"].notna()
        & pics["domain"].ne("none-fits")      # no domain folder for these
    )
    return pics[keep]


# ====
# MAIN
# ====
def main() -> None:
    ap = argparse.ArgumentParser(description=__doc__.splitlines()[0])
    ap.add_argument("--labels", type=Path, default=DEFAULT_LABELS)
    ap.add_argument("--manifest", type=Path, default=DEFAULT_MANIFEST)
    ap.add_argument("--out", type=Path, default=DEFAULT_OUT)
    args = ap.parse_args()

    labels = pd.read_csv(args.labels, dtype=str)
    manifest = pd.read_csv(args.manifest, dtype=str)

    final = final_labels(labels)
    pics = join_manifest(final, manifest)
    selected = to_import(pics)

    missing_cols = [c for c in OUT_COLUMNS if c not in selected.columns]
    if missing_cols:
        sys.exit(f"missing columns: {missing_cols}")

    print(f"label rows:        {len(labels)}")
    print(f"pictures:          {len(final)}")
    print(f"  usable yes / no: {(final['usable'] == 'yes').sum()} / {(final['usable'] == 'no').sum()}")
    print(f"matched manifest:  {len(pics)}")
    print(f"to import:         {len(selected)}")
    print("\nper domain:")
    print(selected["domain"].value_counts().to_string())
    print("\nlicence (check: no All Rights Reserved):")
    print(selected["licence"].value_counts(dropna=False).to_string())

    args.out.parent.mkdir(parents=True, exist_ok=True)
    selected[OUT_COLUMNS].sort_values(["domain", "candidate_id"]).to_csv(args.out, index=False)
    print(f"\nwritten: {args.out}")


if __name__ == "__main__":
    main()
