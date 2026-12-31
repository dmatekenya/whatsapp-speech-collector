# Recording Quality Assurance

## Quality-control protocol

Each clip passes through up to three tiers of checks. Each tier records its own result in its own
column, and a fourth column combines them into one final label. No tier changes another tier's
column.

| Tier | When | Who | Recorded in | Values |
|---|---|---|---|---|
| 1. Arrival checks | on arrival | the bot | `recordings.qc_status`, `qc_reason` | `accepted`, `needs_review` (accepted, flagged for a supervisor), `rejected`; `pending` only until the bot has finished its turn (see Arrival checks below) |
| 2. ASR batch checks | after each transcription batch (twice a day in the pilot) | scoring on the server | `qc_results` (history), `recordings.qc_tier2` | sentences: 1 (probably unusable) to 4 (all signals good), from CER; empty = not scored, or not applicable (other task types) |
| 3. Human review | a baseline of every speaker's early clips, and flagged clips | supervisors, in the dashboard | `qc_human_reviews` (history), `recordings.qc_tier3`, `qc_tier3_reason` | `accept`, `reject`; empty = no human decision |
| Final label | whenever a tier changes | database triggers | `recordings.qc_final` | `bronze`, `silver`, `gold`, `rejected` |

- **Only tier 1 and humans reject.** Tier 2 never rejects a clip on its own; low levels send it to
  a supervisor.
- **Tier 1 is never overwritten.** `qc_status` drives the bot's retakes and progress counts, so
  later tiers write only their own columns.
- **Rules live in one place:** the final label is set by database triggers from the tier columns
  (see Final label below), not by the bot or the dashboard.
- **Labels follow the data-lake convention of increasing trust:** Bronze → Silver → Gold. Here Gold
  means checked by a human, not aggregated as in a data warehouse.

## Arrival checks

- **On arrival (worker and conversation engine):** the worker measures duration and speech levels
  on the WAV and applies the default audio-origin rule and long flag; once the clip is matched to
  a prompt, the engine applies the task type's rules: audio origin, empty audio, duplicates,
  duration limits (see the recording methodology), speech check; retake requests.
- **Outcome (`qc_status`, since 2026-11-11):** the engine's turn always ends in one of three values,
  with the reason in `qc_reason`:

  | Value | Meaning | Reasons | Counted toward progress |
  |---|---|---|---|
  | `accepted` | Passed the arrival checks; also clips sent outside a session (never counted, as they answer no prompt) | none | yes |
  | `needs_review` | Passed, but flagged for a supervisor | `low_speech`, `speaker_check_pending` | yes |
  | `rejected` | Failed | `empty`, `too_short`, `too_long`, `no_speech`, `not_recorded`, `duplicate` | no |

  `pending` is the value while the turn runs: the worker stores the clip, then the engine checks it
  in a separate step, normally within a second. A clip still `pending` afterwards means the turn
  failed; the job is retried, and until then the clip is visibly unchecked (Bronze, 8.5).
- **Speech check (energy-based):** the worker measures each voice note on its 16 kHz WAV and
  stores `active_seconds` (time in 30 ms frames louder than −45 dBFS) and `mean_dbfs` (overall
  level). After the duration check, for all task types:
  - under 1.5 s of active audio: rejected as `no_speech`; the participant is asked to hold the
    microphone button and speak clearly, and the same prompt is sent again. This uses up a retake,
    like a too-short clip.
  - a clip over 30 s with active audio under 20% of it: also rejected as `no_speech` (same reply,
    uses a retake). Without this a long, mostly silent clip would count in full toward the target
    (e.g. 2 s of speech in a 2-minute clip).
  - otherwise, active audio under 20% of the clip: accepted and counted, but flagged for review
    (`needs_review`, `low_speech`). A clip already flagged for a speaker check keeps that flag.
    The long flag is separate and doesn't affect this.
  - Settings are in `config/assignment_settings.yaml` (`clip_checks`); `scripts/check_silence.py`
    shows the measurements and verdicts for a folder of WAVs, for calibration. Recordings stored
    before the check are measured by `scripts/backfill_speech_levels.py`, without changing their
    QC status. The energy check can't tell speech from other loud sound (traffic, music); voice
    activity detection and ASR come later.
  - **Calibration:** thresholds were set from pre-pilot test recordings (two speakers, two phones):
    deliberately silent clips had 0.0–0.5 s of active audio, while the shortest real speech clip of
    5 s or more had 2.4 s; listening confirmed both groups. WebRTC voice activity detection was
    also tried and rejected for this check, because it reported ~2 s of "speech" in a near-silent
    clip. Thresholds are to be recalibrated on pilot data.
- **Duration monitoring (planned, daily during collection):** a report of the clip-length
  distribution per task type (median, p10/p90, % under the minimum, % over the maximum); per
  sentence (median duration, seconds per character, outliers); and per participant (median
  duration, % too short or too long, retake rate, forwarded attempts). Participants who
  consistently rush, cut off or run long are followed up by a supervisor; automatic nudges from the
  bot may come later.

## Human review

- **Dashboard.** Supervisors log in to a web dashboard (PHP/MySQL, hosted on Hostinger) that shows
  their assigned contributors' recordings and plays the audio. It reads from the server through a
  token-protected gateway (`/v1/supervision/*`), using a read-only database account and the audio
  folder mounted read-only. Only participant IDs, status and batch leave the server, never names or
  phone numbers; audio is passed through on playback and not stored on Hostinger. Live for viewing
  and testing during the pilot.
- **What supervisors review:** the clips queued in `review_items`. The selection is made on the
  droplet; see "Which clips are reviewed" below.
- **Decisions:** `accept` or `reject`. A rejection needs a reason from a fixed list:
  `wrong_sentence` (not the sentence shown), `no_speech` (silence or no voice), `noise`
  (background noise drowns the speech), `unclear` (mumbled, cut off, distorted), `not_own_voice`
  (another speaker, or a forwarded clip of someone else), `not_chichewa` (another language), or
  `other` (with a note). Escalations and follow-ups with contributors are kept in the dashboard;
  they are not QC decisions.
- **Where decisions are recorded:** `qc_human_reviews`, one row per decision:
  - **Columns:** recording, decision, reason, note (required for `other`; at most 500 characters),
    reviewer ID and name, time, a unique operation key, and `notified_at` (when the contributor
    was told). The operation key means a retried request is never saved twice.
  - **Rules:** checked by the database, which refuses a rejection without a reason, a reason on an
    acceptance, `other` without a note, and unknown decisions or reasons.
  - **Append-only:** rows are only added. A database trigger refuses any change or deletion,
    whoever tries it (error code `QC405`). The one exception is setting `notified_at` once, from
    empty to a time. A reversal, or an administrator's correction, is a new row, and the latest
    row (`created_at`, then `id`) is the current verdict.
  - **Copied to the recording:** a trigger copies each new decision to `recordings.qc_tier3` and
    `qc_tier3_reason` in the same transaction, which in turn sets `qc_final` (8.5) and
    `updated_at`. `qc_status` is never changed.
  - **No overwriting each other:** the trigger locks the recording first. If the dashboard says
    which decision it expects to replace (the transaction setting `masakhane.expected_qc_tier3`:
    `accept`, `reject`, or `__NULL__` for none), a different current decision refuses the new one
    (error code `QC409`). Of two supervisors deciding the same clip at once, only the first is
    saved; the second is told to refresh.
  - **Rights:** the dashboard's database account may only add rows to this table (and read them);
    it has no rights on `recordings`. The trigger runs with the table owner's rights, which is
    what lets a decision reach `recordings`.
- **Status (2026-11-11):** the table and triggers are in place (migration `d9f4b2c8e631`). The
  dashboard's write-back stays off until it has been tested against them on a copy of the data.
  The dashboard's first version wrote decisions directly into `qc_status`; this was switched off
  on 2026-11-10 before any decision was written.
- **Contributors are told about rejections:** a daily digest per contributor (which clips, why,
  minutes left), within WhatsApp's 24-hour window or as an approved template (planned). A clip
  rejected by a supervisor stops counting toward the contributor's minutes only once they have been
  told (`notified_at`), so minutes never drop without explanation. Rejected clips are not
  re-recorded; spare prompts cover the shortfall.

### Which clips are reviewed

Since 2026-12-30 the droplet decides which clips supervisors review, next to the rest of the QC
logic, so that the selection can be documented and repeated. `scripts/sample_for_review.py` runs
after every scheduled ASR batch and queues clips in the table `review_items`. The dashboard will
read that queue through the gateway; until it does, it keeps drawing its own random spot checks.

- **Baseline:** every speaker gets a fixed number of reviewed clips per task type (3 × 4 types = 12),
  drawn at random from their first 10 eligible clips of that type, so problems surface while they
  are still recording. Clips a supervisor has already decided count toward it. A speaker with
  too few clips so far is topped up in later runs.
- **Flags:** every clip with a concrete signal: `needs_review` on arrival (rule
  `arrival_needs_review`), and tier-2 level 1 (rule `tier2_level`; sentences only today,
  CER above 0.40). Level 2 clips are not queued by this rule (`max_level: 1`).
- **Escalation:** once at least 6 of a speaker's baseline clips are decided and at least 2 of them
  are rejected, 3 more clips per task type are queued, from any point in their recordings. This
  happens once per speaker.
- **Eligible:** stored main-study clips that answer an assignment and have passed the arrival checks (not `rejected`, and
  not still `pending`), aren't duplicates, aren't from test participants and have no supervisor
  decision yet. Voice notes sent outside a session answer no assignment, so they are never
  queued and never count toward the baseline, like the targets and exports.
- **Order and limit:** priority 1 is reviewed first (arrival flags, level 1), then 2
  (baseline, escalation). A run queues at most 400 new items: flags first, then baseline, then
  escalation. The rest waits for the next run.
- **Queued once:** a clip is queued at most once per rule. A clip can have several rules (e.g. a
  baseline clip flagged later), and still counts once toward the baseline. An item becomes
  `reviewed` when a decision arrives; it stays open if the clip's level later improves.
- **Repeatable draws:** the draw depends only on the configured seed, the date in Malawi, the
  speaker, the task type and the clips available at the time. Each item stores the seed and run ID.

The settings are in `config/supervision.yaml` (`review_sampling`): `baseline_per_type`,
`baseline_from_first`, `task_types`, `flag_rules`, `escalation` (`min_baseline_reviewed`,
`reject_threshold`, `extra_per_type`), `daily_cap` and `seed`. Each flag rule has a `kind`, which
picks its check in `src/qc/review_rules.py`: a new rule of an existing kind needs only a config
entry, and a new kind needs one function. When a tier-2 metric is switched on, or levels are
extended to spontaneous clips, their flags arrive through `tier2_level` with no change here.

`scripts/review_coverage.py` reports, per speaker and task type, how many clips are eligible,
queued, reviewed, accepted and rejected.

**Reading the results:** baseline clips are a random sample of *early* clips, so their rejection rate
describes how speakers start, not the whole collection. Flagged and escalated clips are chosen
because they look bad, so their rejection rates must not be used as an estimate of overall quality.

## Final label

`recordings.qc_final`, set by a database trigger whenever a tier column changes. Every clip has
exactly one label.

| Label | Meaning | Use in the dataset |
|---|---|---|
| **Bronze** | Stored and passed tier 1, not yet validated: waiting for scoring, or waiting for a supervisor | Not released until validated |
| **Silver** | Validated automatically (tier-2 level 3 or 4), not reviewed by a human | Training data |
| **Gold** | Validated by a human (`qc_tier3 = accept`) | Training data; the only source for dev and test sets |
| **Rejected** | Not usable, with the reason and the tier that decided | Not released; kept |

Rules, applied in order (the first that matches decides). They live in one database function,
`qc_final_label()`, used by the trigger on `recordings`. The task type comes from the clip's
assignment.

1. **A human decision wins** (the latest one): `accept` → Gold, `reject` → Rejected. This
   overrides tier 1 too.
2. **Tier 1 rejected** (`qc_status = rejected`) → Rejected.
3. **Tier 1 flagged or not finished** (`qc_status` `needs_review` or `pending`) → Bronze until a
   supervisor decides (e.g. forwarded clips waiting for a speaker check), even at tier-2 level 4.
4. **Sentences:** tier-2 level 3 or 4 → Silver; otherwise (level 1 or 2, or not yet scored) →
   Bronze.
5. **Image, conversation-starter and free-speech clips** (tier 2 not applicable) → Silver.
6. **Unassigned recordings** (no assignment) → Bronze: never counted, never exported.

- **What Silver means for spontaneous speech (decision 2026-11-11):** a spontaneous clip accepted
  on arrival is Silver. It has passed the arrival checks (duration, speech, audio origin) but no
  automatic check of its content, because tier 2 has no reliable signal for spontaneous speech
  yet. Its quality rests on the arrival checks and on supervisors' spot checks, which measure it.
  This is revisited when tier 2 has such a signal.
- **When it changes:** `qc_final` is recomputed whenever `qc_status`, `qc_tier2`, `qc_tier3` or the
  assignment changes, and `updated_at` moves with it, so the dashboard's incremental sync sees
  the change.
- **Movement:** clips only move up by automatic checks; only a human moves a clip to Gold, rejects
  a Silver or Gold clip, or overrides a tier-1 rejection.

- **Measuring Silver quality:** the share of Silver clips in the review baseline that supervisors
  reject, which covers speakers' early clips only,
  estimates how trustworthy Silver is (reported per round and per contributor, and in the dataset
  card), and shows whether tier-2 cut-offs need tightening.
- **Two minute counts:** *collected minutes* (contributor progress, the bot's rule: everything not
  rejected by tier 1, minus notified human rejections) and *usable minutes* (Gold + Silver).
- **Precedents:** the three outcomes mirror Common Voice's validated / invalidated / other; ASR-based
  automatic acceptance follows LibriSpeech (clean/other by ASR error) and GigaSpeech (WER caps for
  training subsets); human-checked dev/test sets follow GigaSpeech; random per-reviewer re-checks
  follow NaijaVoices. Unlike Common Voice's two crowd votes, one trained supervisor decides, as in
  NaijaVoices and WAXAL.

## Calibrating automatic checks against human labels

An automatic check is only trusted once it has been compared with what people hear. This section
describes how checks are built, tested and switched on, what the first round found, and how a
check's measured accuracy feeds the tier-2 levels and the final label. It was first applied in
December 2026, with the QC calibration study (`docs/studies/qc-calibration/`) as the labelled data;
the detailed results are in the study's feature-search report.

### Labelled data

- **Staged clips** (360, conditions C1–C10: quiet, distant, background voices, music, noise,
  silence and so on) teach what bad audio sounds like: problems that are rare in ordinary recordings
  appear in known numbers.
- **Ordinary pilot clips** (375) show how the checks treat real recordings, above all how often
  they wrongly flag clean ones. Almost none of them are problem clips (2 of 375 unusable), so the
  labelled data cannot measure how well a check catches *real* problems; that is measured in
  verification (below).
- Every clip was labelled blind by three raters (labelling methodology in the study). Labels are
  combined by majority. **Rater agreement** (Fleiss' κ, agreement beyond chance; above 0.6 is
  substantial) decides which labels can serve as targets:

  | Label | κ |
  |---|---|
  | All words clear (transcribability) | 0.84 |
  | No speech | 0.77 |
  | Usable (derived) | 0.74 |
  | Background music | 0.71 |
  | Too quiet | 0.69 (but given almost only to silent clips) |
  | Competing speech, background voices, echo, wind, far from phone | 0.33–0.42 |
  | Background noise | 0.21 |
  | Cut off, distortion, muffled, handling noise | about 0 |

- **Ambiguous clips** are those where the raters split (2–1). They are not a separate label but are
  derived from each rater's answers, and are used to check that a check's review zone catches them.

### Targets and decisions (December 2026)

A target is one yes/no problem a check tries to detect. Targets are kept as separate raw labels;
how each is used (feedback, review, exclusion) is decided separately.

| Target | Decision | Basis |
|---|---|---|
| **No speech** | **Kept: main check, tier 2** (arrival check stays tier 1) | The existing arrival check already catches complete silence with no false rejections (precision 1.00, recall 0.61). What it misses is mostly silence with background speech (C10). In tier 2, signal features (learned voice activity, spectral flatness) and ASR features (Whisper's compression ratio: on silence or noise Whisper invents repetitive text rather than leaving the transcript empty) together reach AUC about 0.97. Working choice: an **agreement rule** between the signal and ASR checks (both flag → flag, both pass → pass, otherwise review); a combined model is kept as the alternative, and verification decides between them. A separate signal-only tier-1 check added almost nothing and is not used. |
| **Unusable** | **Kept, built from components** | As one check it failed (AUC 0.70). Among clips with speech, unusable clips are mostly about **who is speaking** (competing speech, radio/TV only, two speakers), plus ambiguous clips and a few cut-off clips; noise almost never made a clip unusable. Combined rule: unusable if any component flags, review if any is in review. Automatic flags come only from no speech; unusable clips with speech remain largely a human-review job. |
| ↳ Speaker check (competing or multiple speakers) | **Kept: review-only** | Speaker-diarisation features (pyannote: speakers detected, second speaker's speech time, dominant speaker's share, overlap) separate these clips well (AUC about 0.90) but cannot flag at 0.95 precision. Run at a light setting (about 5% of real clips to review). Verification decides whether a second voice in real recordings makes a clip unusable; if not, it becomes a descriptor. Radio/TV-only clips are not detected by it and get no separate check. |
| ↳ Cut off | **Dropped** | No usable signal (best feature not distinguishable from chance) and only 3 examples. Verification looks for real cut-off clips. |
| ↳ Unclear speech | **Folded into unusable** | Almost all its positives were silence clips. |
| **Background music** | **Kept: review-only** | Ranks well (AUC 0.89) and has the best rater agreement of any audio problem, but cannot be told apart from other background sound reliably enough to flag automatically. |
| **Noise** | **Kept as a descriptor, not a reason for unusable** | 196 clips were tagged noisy by raters but only 3 judged unusable, and raters disagreed on the noise tag. Noise bands (clean / noticeable / beyond the validated range) are set from the *measured* noise level against the answers raters agreed on (clarity, usable). Clips noisier than any clip raters judged go to review. Verification oversamples the noisiest real clips to find where noise really breaks usability. |
| **Too quiet** | **Dropped** | Staged quiet clips (C2) received no too-quiet votes and were as loud as normal clips, consistent with WhatsApp's automatic gain control. |
| Echo, wind, far from phone, handling noise, muffled, distortion | **Not used as targets** | Low rater agreement and rarely a cause of unusable clips; at most descriptive. |

### How a check is measured

Each check gives every clip a score (one feature, or a small model's probability), and cut-offs turn
the score into a zone: **auto-flag**, **review** (a person listens) or **auto-pass**. A
**review-only** check has no auto-flag zone. Two numbers describe a check, each measured over many
labelled clips:

- **Flag precision:** of the clips the check flags, the share that really have the problem. Low
  precision means good audio is dropped or contributors are asked to re-record for nothing.
- **Recall:** of the clips that really have the problem, the share the check does not auto-pass
  (flagged or sent to review). Low recall lets bad audio into the training data.

The **pass miss rate** (share of passed clips that have the problem) is reported but not used as a
criterion: when problems are rare it is low even for a check that catches nothing. These are
evaluation measures: they decide the cut-offs and whether a check is switched on, but play no part
in scoring a clip once the check is live.

Criteria (provisional, set by the cost of each kind of mistake):

| Check | Flag precision (≥) | Recall (≥) |
|---|---|---|
| No speech | 0.95 | 0.95 |
| Speaker check | review-only | as high as the review-load limit allows |
| Background music | review-only | 0.80 |

The **review zone** may hold at most about 10% of ordinary recordings, so that review stays
affordable. When several checks are combined, misses are driven by the problems no check targets
well and false flags add up, so the combined decision is measured as a check of its own.

### Process

1. **Features.** Signal features from the audio (`src/audio/features.py`: noise floor, speech level,
   level SNR, active ratios, spectral balance and flatness, clipping; `src/audio/vad.py`: learned
   voice activity; `src/audio/speakers.py`: speaker diarisation) and ASR features from the tier-2
   transcript (word count, words per second, average log-probability, compression ratio; CER for
   read sentences). Task type may be used as "sentence or not"; staged-only details (the silence
   task, the study's fixed prompts) may not.
2. **Learning and internal testing.** Cross-validation grouped by participant (5 folds), so every
   labelled clip is scored by a check that never heard its speaker, with features and cut-offs
   chosen inside each fold. Cut-offs are fitted on all clips (not only those raters agreed on), so
   ambiguous clips shape the review zone. Simple rules are preferred (at most five features; a
   transparent rule when a model is barely better). Results carry bootstrap confidence intervals.
3. **Verification on new recordings.** Recent pilot and cohort01 recordings that are not in the
   labelled set are scored, and about 300 are labelled blind by one verifier in Label Studio, with
   the same form as the study:
   - mostly flagged and borderline clips per check (real problems are rare, so this is where
     precision is decided), including clips where the no-speech options disagree, clips the speaker
     check sends to review, the noisiest real clips and clips with sound at the very edges (to look
     for real cut-offs);
   - a random sample of about 60 passed clips, to confirm that few problems slip through;
   - 30 hidden labelled clips, to check the verifier's consistency, and a second listener on the
     flagged clips;
   - a sampling table with each clip's inclusion probability, so results can be weighted back to
     all recordings.
4. **Decision.** A check that meets its criteria on the verification sample runs in **shadow mode**
   (decisions logged, not acted on) for about a week with a short listening check, then is switched
   on. Otherwise it stays in shadow mode with adjusted cut-offs, or is dropped.
5. **Monitoring.** About monthly, a small sample of flagged and passed clips is listened to, to catch
   drift (new phones, changes in WhatsApp's audio processing); cut-offs are re-tuned when needed.

Each check's features, cut-offs, criteria and provenance (data, seeds, date, git commit) are kept in
`config/qc_checks.yaml`; changing a cut-off is a re-score, not a code change.

### From checks to tier-2 levels, final labels and datasets

- **Where checks run:** the arrival check (tier 1) keeps rejecting clear silence on arrival, with a
  retake; the calibrated checks run in tier 2 after ASR. Tier 2 still never rejects on its own.
- **Tier-2 levels (proposed, after verification):** auto-flag maps to level 1, review to level 2 and
  auto-pass to level 4, combined by the existing weakest-link rule, so the final-label rules need no
  change. This extends tier 2 from read sentences to spontaneous speech.
- **Silver for spontaneous speech:** spontaneous clips stay Silver after tier 1 (decision
  2026-11-11) until a verified tier-2 check covers them; the no-speech check is the first.
- **Dropping happens at export:** clips are left out of a dataset by rules and thresholds in the
  export config, not deleted or relabelled in the database, so drops are reversible and each dataset
  records the config it was built with.
- **Quality profile:** each verified check's flag precision and recall, and the estimated share of
  problems among Silver clips, are reported with the dataset (dataset card) and updated by
  monitoring. Together with supervisors' spot checks, this is how the trustworthiness of Silver is
  measured.

### Status (2026-12-08)

- Done: labelled dataset; feature search for no speech and for the unusable components (speaker
  check, cut-off).
- In progress: background music (review-only) and noise bands; then the verification round.
- Nothing is connected to production yet.

## Planned checks

- **Daily batch job (CPU):** speech/noise detection with a stronger voice activity model (e.g.
  Silero VAD) to catch loud non-speech clips; speaker-consistency checks (uploaded and forwarded
  clips first); the duration report. Results feed supervisor follow-up and the review queue.
- **Speaker check:** compare uploaded and forwarded clips (and later all clips) with a voice profile
  built from the participant's own recorded voice notes (speaker embeddings); also near-duplicate
  checks.
- **SNR cross-check:** compare our WADA-SNR values with an established implementation on 10–20 real
  clips (our lookup table was regenerated from the paper's model).
- All QC thresholds are calibrated on pilot data.

Automatic transcript scoring is documented in [Transcription Quality Assurance](../transcription/quality-assurance.md).
