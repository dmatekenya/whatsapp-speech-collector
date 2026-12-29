"""Blind listening page for supervisor-reviewed clips (tier 3), for checking the noise standard.

Two steps:

  select  Pick the clips to listen to from tier3_features.csv and write selection.csv plus
          ids.txt (recording IDs, one per line) for copying the WAVs from the droplet.
  page    Once the WAVs are in <dir>/audio/<recording_id>.wav, write <dir>/listen.html.

The page is blind: it shows only an anonymous number per clip until you press "Reveal", so
the supervisor verdict doesn't steer what you hear. Your answers are kept in the browser as
you go and can be downloaded as a CSV.

Usage (from the repo root on your laptop):
  python make_review_page.py select --tier3 data/labelling/private/tier3_features.csv \
      --out data/review/noise-2026-12
  # copy the WAVs into data/review/noise-2026-12/audio/ (see the chat for the droplet steps)
  python make_review_page.py page --dir data/review/noise-2026-12

Standard library only. Everything stays in data/ (git-ignored); delete the audio when done.
"""

import argparse
import csv
import json
import random
import sys
from pathlib import Path

SEED = 20261209
CLEAN_ABOVE_DB = 29.5      # level SNR band edges from the round-2 report
NOTICEABLE_ABOVE_DB = 16.2


# =======
# COLUMNS
# =======
def pick(row_keys, *candidates):
    """First candidate column name present in the CSV, or None."""
    for name in candidates:
        if name in row_keys:
            return name
    return None


def to_float(value):
    try:
        return float(value)
    except (TypeError, ValueError):
        return None


def band_for(snr):
    if snr is None:
        return ""
    if snr > CLEAN_ABOVE_DB:
        return "clean"
    if snr >= NOTICEABLE_ABOVE_DB:
        return "noticeable"
    return "beyond"


# ======
# SELECT
# ======
def select(args):
    with open(args.tier3, newline="") as f:
        rows = list(csv.DictReader(f))
    if not rows:
        sys.exit("tier3 CSV is empty")
    keys = rows[0].keys()
    col_id = pick(keys, "recording_id", "id")
    col_verdict = pick(keys, "verdict", "qc_tier3", "decision")
    col_reason = pick(keys, "reason", "qc_tier3_reason", "reason_code")
    col_snr = pick(keys, "level_snr_db")
    col_band = pick(keys, "noise_band", "band")
    col_task = pick(keys, "task_type", "task")
    col_source = pick(keys, "source", "study")
    missing = [n for n, c in [("recording id", col_id), ("verdict", col_verdict), ("reason", col_reason)] if not c]
    if missing:
        sys.exit(f"can't find columns for: {', '.join(missing)}. Columns are: {', '.join(keys)}")

    clips = []
    for r in rows:
        snr = to_float(r.get(col_snr)) if col_snr else None
        clips.append({
            "recording_id": r[col_id],
            "verdict": r[col_verdict],
            "reason": r[col_reason] or "",
            "level_snr_db": snr,
            "band": (r.get(col_band) if col_band else "") or band_for(snr),
            "task_type": r.get(col_task, "") if col_task else "",
            "source": r.get(col_source, "") if col_source else "",
        })

    rng = random.Random(SEED)
    rejected = [c for c in clips if c["verdict"] == "reject"]
    accepted = [c for c in clips if c["verdict"] == "accept"]
    chosen = []

    # All rejections, grouped by reason
    for c in rejected:
        if c["reason"] == "noise":
            c["group"] = "reject_noise"
        elif c["reason"] == "unclear":
            c["group"] = "reject_unclear"
        elif args.include_other:
            c["group"] = "reject_other"
        else:
            continue
        chosen.append(c)

    # Accepted clips with the same noise level as each noise rejection (closest level SNR)
    pool = [c for c in accepted if c["level_snr_db"] is not None]
    for c in [c for c in chosen if c["group"] == "reject_noise" and c["level_snr_db"] is not None]:
        if not pool:
            break
        match = min(pool, key=lambda a: abs(a["level_snr_db"] - c["level_snr_db"]))
        pool.remove(match)
        match["group"] = "accept_matched"
        chosen.append(match)

    # A few accepted clips from the noisier bands, for contrast
    noisy = [c for c in pool if c["band"] in ("noticeable", "beyond")]
    for c in rng.sample(noisy, min(args.accepted_noisy, len(noisy))):
        c["group"] = "accept_noisy"
        chosen.append(c)

    rng.shuffle(chosen)
    for i, c in enumerate(chosen, 1):
        c["listen_no"] = i

    out = Path(args.out)
    out.mkdir(parents=True, exist_ok=True)
    fields = ["listen_no", "recording_id", "group", "verdict", "reason", "level_snr_db", "band", "task_type", "source"]
    with open(out / "selection.csv", "w", newline="") as f:
        w = csv.DictWriter(f, fieldnames=fields, extrasaction="ignore")
        w.writeheader()
        w.writerows(chosen)
    (out / "ids.txt").write_text("\n".join(c["recording_id"] for c in chosen) + "\n")

    counts = {}
    for c in chosen:
        counts[c["group"]] = counts.get(c["group"], 0) + 1
    print(f"{len(chosen)} clips selected: " + ", ".join(f"{k} {v}" for k, v in sorted(counts.items())))
    print(f"wrote {out / 'selection.csv'} and {out / 'ids.txt'}")


# ====
# PAGE
# ====
PAGE = r"""<!DOCTYPE html>
<html lang="en"><head><meta charset="utf-8">
<title>Noise listening check</title>
<style>
 body{font-family:-apple-system,Segoe UI,Arial,sans-serif;margin:0;background:#f6f5f1;color:#1c2430}
 header{position:sticky;top:0;background:#14213d;color:#f7f6f2;padding:12px 20px;display:flex;gap:16px;align-items:center;flex-wrap:wrap;z-index:2}
 header h1{font-size:17px;margin:0} header .sp{flex:1}
 button,select{font:inherit;border-radius:6px;border:1px solid #c9cfd8;background:#fff;padding:5px 10px;cursor:pointer}
 header button{background:#f2a65a;border:none;color:#14213d;font-weight:600}
 main{max-width:980px;margin:16px auto;padding:0 16px}
 .help{font-size:14px;color:#4a5566;margin-bottom:12px}
 .card{background:#fff;border:1px solid #e2e5ea;border-radius:10px;padding:14px 16px;margin-bottom:12px}
 .card.done{border-left:6px solid #1f7a75} .card.current{box-shadow:0 0 0 3px #f2a65a}
 .top{display:flex;gap:12px;align-items:center;flex-wrap:wrap} .no{font-weight:700;font-size:16px;min-width:70px}
 audio{height:36px;flex:1;min-width:260px}
 .row{display:flex;gap:6px;flex-wrap:wrap;margin-top:10px;align-items:center}
 .opt.sel{background:#1f7a75;color:#fff;border-color:#1f7a75}
 .tag.sel{background:#d7e6e4;border-color:#1f7a75}
 .lbl{font-size:13px;color:#4a5566;margin-right:4px}
 input.note{flex:1;min-width:240px;padding:5px 8px;border:1px solid #c9cfd8;border-radius:6px}
 .reveal{margin-top:8px;font-size:14px;background:#f6f5f1;border-radius:6px;padding:6px 10px;display:none}
 .reveal.show{display:block} .bad{color:#b23a3a;font-weight:600} .good{color:#1f7a75;font-weight:600}
 table{border-collapse:collapse;margin-top:8px;font-size:14px} td,th{border:1px solid #e2e5ea;padding:4px 8px;text-align:right}
 th:first-child,td:first-child{text-align:left}
</style></head><body>
<header><h1>Noise listening check</h1><span id="prog"></span><span class="sp"></span>
 <label style="font-size:14px"><input type="checkbox" id="onlyOpen"> only unanswered</label>
 <button id="summaryBtn">Summary</button><button id="dl">Download CSV</button></header>
<main>
<div class="help">Listen blind and decide as if you were the supervisor: <b>1</b> keep · <b>2</b> keep, noisy but clear ·
<b>3</b> reject, noise makes words hard · <b>4</b> reject, other reason. Optionally tag what you hear. <b>Space</b> play/pause,
<b>N</b> next. Press <b>Reveal</b> after answering to see the supervisor verdict and measured noise.</div>
<div id="summary" class="card" style="display:none"></div>
<div id="list"></div></main>
<script>
const CLIPS = __DATA__;
const KEY = "noise-listen-__KEYSUFFIX__";
const DECISIONS = [["keep","1 Keep"],["keep_noisy","2 Keep, noisy but clear"],["reject_noise","3 Reject: noise"],["reject_other","4 Reject: other"]];
const TAGS = ["no/little noise","steady noise","brief bursts/knocks","handling","crackle/distortion","background voices","music/TV","wind","echo","quiet/far"];
let answers = {}; try { answers = JSON.parse(localStorage.getItem(KEY) || "{}"); } catch (e) {}
let current = 0;
const cards = [], audios = [];
function el(t, a = {}, ...kids){ const e = document.createElement(t); Object.assign(e, a); kids.forEach(k => e.append(k)); return e; }
function persist(){ try { localStorage.setItem(KEY, JSON.stringify(answers)); } catch (e) {} }
function setAnswer(i, patch){ const no = CLIPS[i].listen_no; answers[no] = {...(answers[no] || {}), ...patch}; persist(); update(i); progress(); }
function progress(){ const done = CLIPS.filter(c => (answers[c.listen_no] || {}).decision).length;
  document.getElementById("prog").textContent = done + " / " + CLIPS.length + " answered"; }
function setCurrent(i){ if (cards[current]) cards[current].classList.remove("current"); current = i; cards[i].classList.add("current"); }
// Update one card in place: never rebuild the list, so audio keeps playing
function update(i){
  const a = answers[CLIPS[i].listen_no] || {}, card = cards[i];
  card.classList.toggle("done", !!a.decision);
  card.querySelectorAll(".opt").forEach(b => b.classList.toggle("sel", b.dataset.v === a.decision));
  card.querySelectorAll(".tag").forEach(b => b.classList.toggle("sel", (a.tags || []).includes(b.dataset.v)));
  card.querySelector(".reveal").classList.toggle("show", !!a.revealed);
  applyFilter();
}
function applyFilter(){ const only = document.getElementById("onlyOpen").checked;
  cards.forEach((card, i) => { const a = answers[CLIPS[i].listen_no] || {};
    card.style.display = (only && a.decision && i !== current) ? "none" : ""; }); }
function build(){
  const list = document.getElementById("list");
  CLIPS.forEach((c, i) => {
    const a = answers[c.listen_no] || {};
    const card = el("div", {className: "card"});
    const audio = el("audio", {controls: true, preload: "metadata", src: "audio/" + c.recording_id + ".wav"});
    audio.addEventListener("play", () => { setCurrent(i); audios.forEach(x => { if (x !== audio) x.pause(); }); });
    card.append(el("div", {className: "top"}, el("span", {className: "no", textContent: "#" + c.listen_no}), audio));
    const r1 = el("div", {className: "row"});
    DECISIONS.forEach(([v, t]) => { const b = el("button", {className: "opt", textContent: t, onclick: () => { setCurrent(i); setAnswer(i, {decision: v}); }});
      b.dataset.v = v; r1.append(b); });
    card.append(r1);
    const r2 = el("div", {className: "row"}, el("span", {className: "lbl", textContent: "What you hear:"}));
    TAGS.forEach(t => { const b = el("button", {className: "tag", textContent: t, onclick: () => {
        const tags = new Set((answers[c.listen_no] || {}).tags || []); tags.has(t) ? tags.delete(t) : tags.add(t);
        setAnswer(i, {tags: [...tags]}); }});
      b.dataset.v = t; r2.append(b); });
    card.append(r2);
    const note = el("input", {className: "note", placeholder: "Note (optional)", value: a.note || ""});
    note.onchange = () => setAnswer(i, {note: note.value});
    const rev = el("div", {className: "reveal"});
    const v = c.verdict === "reject" ? el("span", {className: "bad", textContent: "Supervisor: reject (" + c.reason + ")"})
                                     : el("span", {className: "good", textContent: "Supervisor: accept"});
    rev.append(v, " · level SNR " + (c.level_snr_db === "" ? "n/a" : Number(c.level_snr_db).toFixed(1) + " dB") +
      " (" + (c.band || "n/a") + ") · " + [c.task_type, c.source].filter(Boolean).join(" · "));
    card.append(el("div", {className: "row"}, note, el("button", {textContent: "Reveal", onclick: () => setAnswer(i, {revealed: true})})), rev);
    list.append(card); cards.push(card); audios.push(audio);
  });
  cards.forEach((_, i) => update(i)); setCurrent(0); progress();
}
document.addEventListener("keydown", e => {
  if (e.target.tagName === "INPUT") return;
  if (e.key === " ") { e.preventDefault(); const a = audios[current]; a.paused ? a.play() : a.pause(); }
  else if (["1","2","3","4"].includes(e.key)) setAnswer(current, {decision: DECISIONS[+e.key - 1][0]});
  else if (e.key.toLowerCase() === "n") { audios[current].pause(); setCurrent(Math.min(current + 1, CLIPS.length - 1)); applyFilter();
    cards[current].scrollIntoView({block: "center"}); }
});
document.getElementById("onlyOpen").onchange = applyFilter;
document.getElementById("dl").onclick = () => {
  const head = ["listen_no","recording_id","group","supervisor_verdict","supervisor_reason","level_snr_db","band","my_decision","my_tags","my_note"];
  const q = s => '"' + String(s ?? "").replace(/"/g, '""') + '"';
  const lines = [head.join(",")].concat(CLIPS.map(c => { const a = answers[c.listen_no] || {};
    return [c.listen_no, c.recording_id, c.group, c.verdict, c.reason, c.level_snr_db, c.band, a.decision, (a.tags || []).join(";"), a.note].map(q).join(","); }));
  const blob = new Blob([lines.join("\n")], {type: "text/csv"});
  const link = el("a", {href: URL.createObjectURL(blob), download: "noise-listening-answers.csv"}); link.click();
};
document.getElementById("summaryBtn").onclick = () => {
  const box = document.getElementById("summary"); box.style.display = box.style.display === "none" ? "block" : "none";
  const groups = [...new Set(CLIPS.map(c => c.group))].sort();
  let html = "<b>Your decisions by group</b> (answered clips only)<table><tr><th>Group</th>" + DECISIONS.map(d => "<th>" + d[1].slice(2) + "</th>").join("") + "</tr>";
  groups.forEach(g => { const cs = CLIPS.filter(c => c.group === g);
    html += "<tr><td>" + g + " (" + cs.length + ")</td>" + DECISIONS.map(d => "<td>" + cs.filter(c => (answers[c.listen_no] || {}).decision === d[0]).length + "</td>").join("") + "</tr>"; });
  box.innerHTML = html + "</table>";
};
build();
</script></body></html>
"""


def page(args):
    folder = Path(args.dir)
    with open(folder / "selection.csv", newline="") as f:
        clips = list(csv.DictReader(f))
    audio = folder / "audio"
    missing = [c["recording_id"] for c in clips if not (audio / f"{c['recording_id']}.wav").exists()]
    for c in clips:
        c["listen_no"] = int(c["listen_no"])
    html = PAGE.replace("__DATA__", json.dumps(clips)).replace("__KEYSUFFIX__", folder.name)
    (folder / "listen.html").write_text(html)
    print(f"wrote {folder / 'listen.html'} with {len(clips)} clips; audio missing for {len(missing)}")
    if missing:
        print("  missing: " + ", ".join(missing[:20]) + (" ..." if len(missing) > 20 else ""))


# ====
# MAIN
# ====
def main():
    p = argparse.ArgumentParser(description=__doc__.split("\n")[0])
    sub = p.add_subparsers(dest="cmd", required=True)
    s = sub.add_parser("select", help="pick clips and write selection.csv and ids.txt")
    s.add_argument("--tier3", required=True)
    s.add_argument("--out", required=True)
    s.add_argument("--accepted-noisy", type=int, default=10, help="accepted clips from noisier bands (default 10)")
    s.add_argument("--no-other", dest="include_other", action="store_false",
                   help="leave out rejections other than noise and unclear")
    g = sub.add_parser("page", help="write listen.html once the audio is in <dir>/audio/")
    g.add_argument("--dir", required=True)
    args = p.parse_args()
    select(args) if args.cmd == "select" else page(args)


if __name__ == "__main__":
    main()
