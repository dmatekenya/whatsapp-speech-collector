"""Inspect Survey Solutions export metadata without displaying survey records."""

import re
import sys
import warnings
from pathlib import Path
from xml.etree import ElementTree

import pandas as pd


DATA = Path(
    "/Users/dmatekenya/Library/CloudStorage/OneDrive-WBG/"
    "Gates-Foundation-Grant/low-resource-language-library/data/malawi-nso-HFPS/"
    "RF_Phone_AI_1_STATA_All_20250909T1009Z"
)
TERMS = re.compile(
    r"district|region|(?<![a-z])ta(?![a-z])|traditional\s+authority|"
    r"(?<![a-z])ea(?![a-z])|enumeration\s+area|cluster|strata|"
    r"village|phone|number|mobile",
    re.IGNORECASE,
)
SENSITIVE = re.compile(
    r"phone|mobile|telephone|number|(?<![a-z])name(?![a-z])|"
    r"respondent|interviewer|responsible|person",
    re.IGNORECASE,
)
KEY = re.compile(
    r"^interview__(?:key|id)$|^case_?id$|^hh_?id$|^y\d+_hhid$",
    re.IGNORECASE,
)
SAFE_RESPONSE_FIELDS = {
    "s7q1", "nbrbst", "clb_cfmnum", "clb_clltms", "clb_cllday",
    "s1q3", "s1q6", "s1q15b", "s10q4",
}


def safe_text(value):
    text = str(value).replace("\n", " ").replace("\r", " ")
    text = re.sub(r"\b[\w.+-]+@[\w.-]+\.\w+\b", "[redacted]", text)
    return re.sub(r"(?<!\d)\+?\d[\d ()+.-]{6,}\d(?!\d)", "[redacted]", text)


def read_data(path):
    with warnings.catch_warnings():
        warnings.simplefilter("ignore")
        try:
            return pd.read_stata(path, convert_categoricals=True), "labeled"
        except (ValueError, KeyError):
            return pd.read_stata(path, convert_categoricals=False), "raw fallback"


def main():
    readme = (DATA / "export__readme.txt").read_text(
        encoding="utf-8-sig", errors="replace"
    )
    print("README: read successfully; structural term presence:")
    for term in ("interview__key", "interview__id", "roster", "assignment", "label"):
        print(f"  {term}: {term.casefold() in readme.casefold()}")

    ddi = ElementTree.parse(DATA / "Questionnaire" / "ddi.xml")
    tags = {}
    for element in ddi.iter():
        tag = element.tag.rsplit("}", 1)[-1]
        tags[tag] = tags.get(tag, 0) + 1
    print("QUESTIONNAIRE DDI: read successfully; element counts:")
    for tag in ("var", "labl", "catgry", "qstn", "varGrp"):
        print(f"  {tag}: {tags.get(tag, 0)}")
    for element in ddi.iter():
        if element.tag.rsplit("}", 1)[-1] != "var":
            continue
        name = element.attrib.get("name", "")
        if name not in {"a01", "a02b", "ea_id", "s1q12a", "s1q3"}:
            continue
        for child in element.iter():
            if child.tag.rsplit("}", 1)[-1] not in {"labl", "qstnLit"}:
                continue
            text = " ".join(child.itertext()).strip()
            if text:
                print(f"  DDI {name}: {safe_text(text)}")

    frames = {}
    metadata = {}
    failures = 0
    for path in sorted(DATA.glob("*.dta")):
        try:
            with pd.io.stata.StataReader(path) as reader:
                variable_labels = reader.variable_labels()
                value_labels = reader.value_labels()
                label_names = dict(zip(reader._varlist, reader._lbllist))
            frame, mode = read_data(path)
        except Exception as exc:
            print(f"\n{path.name}: FAILED ({type(exc).__name__})")
            failures += 1
            continue
        frames[path.name] = frame
        metadata[path.name] = (variable_labels, value_labels, label_names)
        print(f"\n{path.name}: rows={len(frame)}, read={mode}")
        keys = [name for name in frame.columns if KEY.search(name)]
        print("  keys:", ", ".join(keys) or "(none)")
        for name in frame.columns:
            label = variable_labels.get(name, "")
            if not TERMS.search(name + " " + label):
                continue
            print(f"  {name} | {safe_text(label) or '(no variable label)'}")
            value_label_name = label_names.get(name)
            labels = value_labels.get(value_label_name, {})
            if labels and SENSITIVE.search(name + " " + label) and name not in SAFE_RESPONSE_FIELDS:
                allowed = re.compile(
                    r"(?:yes|no|don't know|do not know|refused|other|"
                    r"not applicable|not available|unknown)",
                    re.IGNORECASE,
                )
                entries = "; ".join(
                    f"{safe_text(key)}={safe_text(value) if allowed.fullmatch(str(value).strip()) else '[withheld]'}"
                    for key, value in labels.items()
                )
                print(f"    value labels: {entries}")
            elif labels:
                entries = "; ".join(
                    f"{safe_text(key)}={safe_text(value)}"
                    for key, value in labels.items()
                )
                print(f"    value labels: {entries}")
            else:
                print("    value labels: none")

    print("\nADDITIONAL SCHEMA:")
    for filename in (
        "Current_Database.dta",
        "numbers.dta",
        "attempts.dta",
        "assignment__actions.dta",
    ):
        if filename not in frames:
            continue
        variable_labels, _, _ = metadata[filename]
        print(f"  {filename}:")
        for name in frames[filename].columns:
            print(f"    {name} | {safe_text(variable_labels.get(name, ''))}")

    if "RF_Phone_AI.dta" in frames:
        main_data = frames["RF_Phone_AI.dta"]
        database = frames.get("Current_Database.dta")
        if database is not None and "hhid" in database and "hhid" in main_data:
            left = main_data["hhid"].dropna().astype(str)
            right = database["hhid"].dropna().astype(str)
            print(
                "\nHHID JOIN: "
                f"main populated={len(left)}, main distinct={left.nunique()}, "
                f"database populated={len(right)}, database distinct={right.nunique()}, "
                f"matched main rows={int(left.isin(set(right)).sum())}"
            )

    print("\nJOIN COVERAGE (aggregate counts only):")
    main_frame = frames.get("RF_Phone_AI.dta")
    if main_frame is None:
        print("  main file unavailable")
        return 1
    for key in ("interview__key", "interview__id"):
        if key in main_frame:
            values = main_frame[key].dropna()
            print(
                f"  main {key}: populated={len(values)}, "
                f"distinct={values.nunique()}, duplicate rows={values.duplicated().sum()}"
            )
    for filename, frame in frames.items():
        if filename == "RF_Phone_AI.dta":
            continue
        for key in ("interview__key", "interview__id"):
            if key not in frame or key not in main_frame:
                continue
            values = frame[key].dropna()
            main_keys = set(main_frame[key].dropna().astype(str))
            matched = values.astype(str).isin(main_keys)
            print(
                f"  {filename} on {key}: populated rows={len(values)}, "
                f"distinct keys={values.nunique()}, matched rows={int(matched.sum())}, "
                f"unmatched rows={int((~matched).sum())}"
            )
    return int(failures > 0)


if __name__ == "__main__":
    sys.exit(main())
