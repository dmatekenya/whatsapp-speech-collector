# Recording Targets and Collection Runs

- **One fixed target per participant per run**, set as recorded minutes in the configuration
  (`per_participant`), with a fixed **split** across task types. Current split: 30% sentences, 25%
  pictures, 25% conversation starters, 20% free speech (20 min → 6 / 5 / 5 / 4), so 70% of the
  recorded minutes are spontaneous speech. Each type's target is rounded to the nearest 0.5 minute,
  and the total shown to participants is the sum of the type targets. The split must cover every
  task type and add up to 1, or the bot refuses to start. Rare individual exceptions are set per
  participant (a different total, or explicit minutes per type).
- **Effort:** participants spend roughly 3–4 times the recorded minutes (reading, retakes, waiting).
- **Pilot:** 15 participants × 20 recorded minutes over 3 days (≈20–25 minutes of effort a day).
- **Minutes per speaker: at most 40 (from the next cohort).** The Masakhane sub-grant agreement
  (clause 19.2(d)) asks for 20–40 minutes of recorded speech per speaker, alongside at least 500
  speakers (target 1,000) and 500 hours in total. At 40 minutes, 500 hours needs at least about 750
  speakers, so the 40-minute cap, not the 500-speaker minimum, sets the number of speakers.
  - `per_participant` is set to **38 minutes**, leaving headroom because the last clip of a session
    can take a speaker slightly over the target. Rejections only lower a speaker's total.
  - **Earlier speakers** recorded more (about 75 hours from about 60 speakers, roughly 75 minutes
    each). Their recordings are kept, but the dataset export includes **at most 40 minutes per
    speaker**, choosing their best clips by the QC results, unless Masakhane agrees to accept the
    extra minutes as an exception (to be confirmed with them, together with whether the 20–40
    minutes counts recorded or delivered minutes).
  - **Speakers needed:** roughly 690–750 in total, depending on how the earlier speakers' minutes
    are counted, plus a margin for drop-outs and QC losses. The recruitment plan (Speaker Targeting
    and Allocation) currently works with 724 speakers, allowing 5% of recorded audio to be lost
    to QC.
- **Collection runs:** about 20 hours per weekly run (the pace needed for 500 hours over the
  recording months), i.e. about 30–32 speakers per run at up to 40 minutes each. Recruit extra to
  absorb drop-outs; any shortfall rolls into the next run. Cohort size and the drop-out buffer are
  set in the recruitment plan (currently cohorts of 100 speakers and a 5% buffer, replacing the
  earlier 20%).
- **Prompt supply:** run the task-bank simulation with the planned participants and content before
  each run; e.g. for the pilot, 24 images × 5 speakers ran out, so images use 7 speakers per
  prompt with ~50 images.
