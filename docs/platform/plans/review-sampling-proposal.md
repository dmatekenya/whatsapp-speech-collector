# Review sampling: proposal for discussion

From: Dunstan Matekenya. For: Stewart Chikomola. 2026-12-31. Status: for discussion, nothing in
the dashboard changes yet.

## Why

Stewart's spot-check sampling in the dashboard has worked well so far. This proposal adds three
things on top of it:

- **Every speaker and every task type gets checked.** Random sampling can miss a speaker or a
  task type, especially speakers who record little.
- **QC flags are followed up.** Clips that the automatic checks flag (arrival checks, ASR) reach
  supervisors first.
- **The selection is documented with the rest of the QC data.** For the dataset documentation we
  need to say exactly how clips were chosen for review, and show it is reproducible.

To do this, the choice of which clips to review is made on the droplet, next to the QC data.
The dashboard stays the place where supervisors listen and decide.

## What is already on the droplet

A new table, `review_items`, is filled by a job (`scripts/sample_for_review.py`) that runs after
every ASR batch, twice a day. It queues clips for three reasons:

| Reason | What it means |
|---|---|
| `baseline` | Every speaker gets 3 clips per task type reviewed (sentences, pictures, conversation starters, free speech), about 12 per speaker, drawn from their first clips so problems show up while they are still recording. Clips a supervisor has already reviewed count toward the 3. |
| `flag` | Clips with a QC signal: arrival `needs_review`, and tier-2 CER above 0.40 on sentences. More tier-2 flags (no speech, extreme noise, stopped early) are coming. |
| `escalation` | If 2 or more of a speaker's baseline clips are rejected, more of their clips are queued. |

Only clips that count toward a speaker's minutes are eligible: linked to a prompt, not rejected
on arrival, not a duplicate, not a test participant, not yet reviewed.

Each row has: `recording_id`, `participant_id`, `task_type`, `reason` (baseline / flag /
escalation / manual), `rule` (which check queued it), `priority` (1 = review first), `details`
(JSON), `status` (open / reviewed / cancelled) and `created_at`. A clip can have more than one
row, for example baseline and flagged. Items become `reviewed` automatically once a decision
reaches `qc_human_reviews` through the gateway, as now.

The first run (31 December) queued about 300 clips: about 260 baseline clips across cohort 1 and
the cohort-2 speakers who have started, and about 40 sentence flags.

Settings are in `config/supervision.yaml`. More detail: `docs/speech-recordings/quality-assurance.md`
and `docs/platform/database.md`.

## What does not change for now

- The dashboard, the gateway and Stewart's sampling keep running exactly as they are.
- Decisions are written back through the gateway as now.

## For Stewart before we meet

1. Look through the table and the rules above. Note anything that doesn't fit how supervisors
   actually work, or anything your current sampling does that this misses.
2. Push the current live dashboard and gateway code to the `supervisor-dashboard` branch, so the
   repository matches what runs on Hostinger (the branch is from 15 November).
3. Write a few lines on how your spot-check sampling picks clips, so we can compare the two.

## To agree in the meeting

- How the gateway passes the review information on (for example the open rules, reasons and
  lowest priority per recording, from `review_items`).
- How the review queue shows it: for example flags first by priority, then escalations, then
  baseline.
- How long to run both kinds of sampling side by side, and when to switch the dashboard's own
  sampling off.
- Whether supervisors' daily capacity fits the volume (about 12 baseline clips per speaker, plus
  flags).
