"""Build prompt-bank import files from SC's approved-only review exports.

Reads the two `manifest_with_labels.csv` exports (sentences, conversation
starters), keeps the final annotated text, maps the long domain names to the
domain keys, and writes one import CSV per type:

    text, source, domain, topic, review_id, text_change

Usage (from the repo root):
    uv run --with pandas python scripts/prompt_generation/reviewed_prompts_import_files.py
"""

import argparse
import sys
from pathlib import Path

import pandas as pd

# ========
# SETTINGS
# ========
SENTENCES_IN = Path("data/prompts/text/2026-11-sentence-review-12k/manifest_with_labels.csv")
STARTERS_IN = Path("data/prompts/conversation-starters/2026-11-starters-v1/manifest_with_labels.csv")
SENTENCES_OUT = Path("data/prompts/text/sentences-2026-11-reviewed-b01.csv")
STARTERS_OUT = Path("data/prompts/conversation-starters/conversation-starters-2026-11-reviewed-b01.csv")
SOURCE = "reviewed-2026-11"

DOMAIN_KEYS = {
    "family_relationships_and_community_life": "family",
    "food_cooking_and_nutrition": "food",
    "health_hygiene_and_wellbeing": "health",
    "agriculture_livestock_and_fishing": "agriculture",
    "work_trade_and_personal_finance": "work-trade",
    "education_and_learning": "education",
    "transport_and_travel": "transport",
    "sport_recreation_and_entertainment": "sport-leisure",
    "nature_weather_and_environment": "nature",
    "technology_and_communication": "technology",
    "culture_traditions_and_celebrations": "culture",
    "public_services_and_civic_life": "public-services",
}

OUT_COLUMNS = ["text", "source", "domain", "topic", "review_id", "text_change"]


# ==============
# BUILD ONE FILE
# ==============
def build(path_in: Path, path_out: Path, id_col: str, label: str) -> None:
    df = pd.read_csv(path_in, dtype=str)

    not_approved = df["status"].ne("approved").sum()
    if not_approved:
        print(f"{label}: dropping {not_approved} rows not marked approved")
    df = df[df["status"].eq("approved")].copy()

    unknown = sorted(set(df["domain"]) - set(DOMAIN_KEYS))
    if unknown:
        sys.exit(f"{label}: unknown domain names {unknown}; add them to DOMAIN_KEYS")

    df["text"] = df["final_annotated_text"].str.strip()
    empty = df["text"].isna() | df["text"].eq("")
    if empty.any():
        print(f"{label}: dropping {empty.sum()} rows with empty final text")
        df = df[~empty]

    # Same final text approved twice (e.g. two originals edited to one wording)
    dupes = df["text"].str.lower().duplicated()
    if dupes.any():
        print(f"{label}: dropping {dupes.sum()} duplicate final texts")
        df = df[~dupes]

    out = pd.DataFrame({
        "text": df["text"],
        "source": SOURCE,
        "domain": df["domain"].map(DOMAIN_KEYS),
        "topic": df["topic"],
        "review_id": df[id_col],
        "text_change": df["text_change"].str.lower(),
    })[OUT_COLUMNS].sort_values(["domain", "topic", "review_id"])

    words = out["text"].str.split().str.len()
    print(f"\n{label}: {len(out)} approved -> {path_out}")
    print(f"  edited: {(out['text_change'] == 'edited').sum()}")
    print(f"  words: min {words.min()}, median {int(words.median())}, max {words.max()}")
    print(f"  containing digits (importer may reject): {out['text'].str.contains(r'[0-9]').sum()}")
    print(out["domain"].value_counts().to_string())

    path_out.parent.mkdir(parents=True, exist_ok=True)
    out.to_csv(path_out, index=False)


# ====
# MAIN
# ====
def main() -> None:
    ap = argparse.ArgumentParser(description=__doc__.splitlines()[0])
    ap.add_argument("--sentences-in", type=Path, default=SENTENCES_IN)
    ap.add_argument("--starters-in", type=Path, default=STARTERS_IN)
    ap.add_argument("--sentences-out", type=Path, default=SENTENCES_OUT)
    ap.add_argument("--starters-out", type=Path, default=STARTERS_OUT)
    args = ap.parse_args()

    build(args.sentences_in, args.sentences_out, "sentence_id", "sentences")
    build(args.starters_in, args.starters_out, "starter_id", "conversation starters")


if __name__ == "__main__":
    main()
