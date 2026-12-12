# QC calibration: feature search report

December 2026. Measurement only: nothing in the bot, the worker, the ASR batch or the database
changes. The checks found here are in `config/qc_checks.yaml` and are scored by
`src/qc/checks.py`. Nothing calls them yet.

The search ran in two rounds on the labelled dataset `qc-2026-11` (735 clips, 20 participants; see
B1 for the data). Round 1 (part B) found the features. Round 2 (part A) changed how cut-offs are
fitted and judged, and its checks are the ones in the config. The verification sample of new
recordings (phase 5) comes after this report. All numbers are aggregates.

## Summary

| Check | Kind | Out-of-fold result [95% CI] | Status |
|---|---|---|---|
| No speech | arrival check, then agreement of a signal model and a compression-ratio rule | flag precision 0.95 [0.86, 1.00], recall 0.88 [0.80, 0.95], pilot review 4.5% | working; a combined model is kept as the alternative |
| Who is speaking (second voice) | review-only rule on the second speaker's speech time | recall 0.59 [0.38, 1.00], pilot review 4.0% | working, review-only |
| Unusable | any of the two above | flag precision 1.00, recall 0.84 [0.73, 0.93], pilot review 8.3% [4.9, 11.6] | working |
| Noise band | level SNR: clean / noticeable / beyond the validated range | usable 0.97 / 0.87 / 0.89 | descriptor, not a check |
| Cut off, music, radio/TV only, too quiet, tier-1 signal check | — | — | dropped (A6) |

The labelled problems are nearly all staged. How the checks behave on real recordings is what
phase 5 has to measure (A8).

## Part A: round 2 (current)

### A1. What changed from round 1

Round 1 fitted cut-offs on unanimous clips only and judged the pass zone by its miss rate. Both
left no review zone (B6). Round 2 (`scripts/labelling/qc_checks_round2.py`, same folds and seed):

- **Cut-offs come from out-of-fold scores of all clips.** Each fold's score is calibrated to a
  probability (a logistic fit on the training scores), because the chosen model can differ between
  folds and only a common scale can be pooled.
- **Three zones.**
  - `flag_at` is the most permissive cut-off whose flagged clips reach the flag precision (at
    least 5 clips).
  - `pass_below` comes from a recall criterion: the share of problems not auto-passed.
  - Clips in between go to review.
- **Review limit.** The review zone may hold at most 10% of the pilot clips. If the recall cut-off
  breaks that, `pass_below` is raised until it fits, and the result says recall gave way.
- **Recall replaces the pass-miss criterion.** Pass miss is reported only as a number.
- **Nested evaluation.** In each outer fold the model and cut-offs are chosen on inner
  out-of-fold scores of the training folds, then applied unchanged to the held-out fold.
- **Intervals.** 95% bootstrap over participants within folds (2,000 draws), overall and by
  condition.
- **Rater-split clips** (some raters yes, some no) are reported separately: most should land in
  review.

Tier-2 criteria: flag precision ≥ 0.95, recall ≥ 0.95, pilot review load ≤ 10%.

### A2. No speech

**Baseline: the arrival check.** The worker's arrival check (active seconds,
`config` `clip_checks`) rejects 35 clips as no speech: C9 32, C10 3. None of them is a false
rejection. That is a recall of 0.61 on its own. It flags no clip as `low_speech`.

**Tier 1 (signal only, precision ≥ 0.98, no pilot flags).** 8 flags, precision 0.88, and only 1
clip beyond the arrival check. **Dropped:** the arrival check already covers clear silence.

**Tier 2, out of fold, all 735 clips:**

| Option | Flag / review / pass | Flag precision | Recall | Pilot review | Rater-split clips (38) |
|---|---|---|---|---|---|
| (a) ASR alone | 13 / 88 / 634 | 0.85 [0.69, 1.00] | 0.93 [0.86, 1.00] | 9.3% | 21 review, 12 pass, 5 flag |
| **(b) one model on signal and ASR** | 30 / 71 / 634 | 0.90 [0.81, 1.00] | 0.95 [0.88, 1.00] | 9.6% | 17 review, 11 pass, 10 flag |
| Signal alone | 37 / 55 / 643 | 0.92 [0.85, 1.00] | 0.89 [0.82, 0.97] | 3.7% | 13 review, 15 pass, 10 flag |
| Agreement, least review | 26 / 37 / 672 | 0.92 [0.82, 1.00] | 0.86 [0.79, 0.93] | 1.9% | 12 review, 19 pass, 7 flag |
| **(c) agreement, highest recall** | 37 / 39 / 659 | 0.95 [0.86, 1.00] | 0.88 [0.80, 0.95] | 4.5% [2, 8] | 8 review, 19 pass, 11 flag |

- No option meets all three criteria. Recall is lost on C10 (silence with background speech):
  (c) catches 0.65 of its positives, (b) 0.85.
- **The ASR trade-off is steep.** Recall 0.91 costs 0.5% pilot review; recall 0.96 costs 33%.
- **Decision.**
  - (c) is the working tier-2 check: flag if both the signal model and the ASR rule are at or above
    their cut-offs, pass if both are below, review otherwise.
  - (b) stays scored in the config as the alternative.
  - Phase 5 samples clips where they disagree.
- **Final fit.** Fitted on all clips, (b) reduces to the compression-ratio rule alone: the
  simplest model within 0.02 AUC. In the nested folds it was a two-feature model in 2 of 5 folds.
  On the labelled clips the final (b) and (c) disagree on 89 clips.
- **Rater-split clips mostly pass under (c)** (19 of 38). Raters split on whether background
  speech counts as a speaker.

### A3. Unusable: cut off and who is speaking

**Examples** (every one is unusable by majority):

| Component | Definition | Clips |
|---|---|---|
| Cut off | `n_cut_off >= 2` | 3 (pilot 2, C7 1) |
| Competing speech | `n_competing_speech >= 2` | 12 (C4 7, C6 3, C8 1, C10 1) |
| Two or more main speakers | speaker majority | 2 (C10) |
| Radio, TV or phone only | speaker majority | 3 (C10) |
| Who is speaking | any of the three above | 17 |

Of the 34 clips unusable among speech, these explain 20. Most of the other 14 are speaker-question
ties.

**Cut off: dropped.**
- The feature is the level in the first and last 200 ms against the noise floor
  (`edge_start_db`, `edge_end_db`, `edge_max_db`).
- The best is `edge_end_db`, AUC 0.69 [0.48, 0.98]. The silence gaps at the clip edges (Silero VAD)
  point the wrong way.
- Within the review limit it catches 1 of 3, at 10.1% pilot review.
- Phase 5 samples clips with high edge levels to look for real cut-offs.

**Speaker features.** pyannote 3.4 (`speaker-diarization-3.1` and overlapped-speech detection),
`src/audio/speakers.py`. Single features, in their pre-specified direction:

| Feature | Who is speaking | Competing speech | Two or more main | Radio/TV only |
|---|---|---|---|---|
| Second speaker's speech time | 0.90 [0.85, 0.96] | 0.92 [0.88, 0.97] | 0.98 | 0.71 |
| Dominant speaker's share (low) | 0.88 [0.82, 0.93] | 0.86 | 0.93 | 0.91 |
| Speakers detected | 0.85 [0.78, 0.94] | 0.90 | 0.92 | 0.62 |
| Overlap | 0.81 [0.64, 0.97] | 0.87 | 0.98 | 0.43 |

- Clean clips (pilot, C1) have 1 speaker and no second-speaker time. C4 has 2 speakers, with a
  median of 1.0 s for the second.
- Radio or TV is heard as one voice, so only the dominant share responds.

**Speaker check.**
- Out-of-fold AUC is 0.90 [0.86, 0.94].
- No cut-off reaches 0.95 precision in any fold, so the check is review-only.
- Trade-off (recall against pilot review): 0.53 at 4.8%; 0.65 at 8.3%; 0.82 at 32%; 0.94 at 34%.
- **Decision:** the lower-load setting (recall target 0.50), so the combined review load stays
  within 10%.
  - Out of fold it catches 10 of 17 clips (recall 0.59 [0.38, 1.00]) at 4.0% [2.0, 6.4] pilot review.
  - By component: competing speech 7 of 12, two main speakers 2 of 2, radio/TV 1 of 3.
- The second-speaker features are also kept as descriptors.

**Combined unusable** (no speech, that is the arrival check then (c), plus the speaker check):

| Clips | Flag / review / pass | Flag precision | Recall | Pilot review |
|---|---|---|---|---|
| All 735 | 45 / 100 / 590 | 1.00 | 0.84 [0.73, 0.93] | 8.3% [4.9, 11.6] |
| With speech (678) | 2 / 87 / 589 | 1.00 | 0.59 [0.39, 0.79] | 8.3% |

- **Unusable clips that still pass:** C10 6, C4 4, pilot 2, and 1 each in C6, C7 and C1.
- **Rater-split clips:** 67 split on usable: 46 pass, 19 review, 2 flag. Most rater-split clips
  pass, so the review zone doesn't catch the ambiguous clips as hoped.
- **Speech-only recall is low.** Without a second voice, unusable speech has no reliable
  signal (B6).

### A4. Music: dropped

- **Labels.** 39 clips have a music majority (C5 34, C6 3, C10 2). The 37 with a main speaker
  were all judged usable. The other 2 have no speaker, so the no-speech check covers them.
- **Review-only check** (recall ≥ 0.80 within the review limit):
  - recall 0.82 [0.69, 0.95] at 6.7% pilot review;
  - AUC 0.89, or 0.85 without C5.
- **It detects loud backgrounds, not music.** It picked one noise-floor rule in 4 of 5 folds.
  - It misses quiet music: both C10 clips and 5 C5 clips.
  - 106 of the 138 clips it sends to review aren't music: C6 26, C4 17, C7 12, C10 10, C8 8, and
    25 pilot clips, 20 of which are labelled background noise.
- **Decision.** Not a check. Loud backgrounds are covered by the noise band (A5). The outputs stay
  as evidence (`round2_part3.json`).

### A5. Noise as a descriptor

Among the 678 speech clips, 97.9% are "All words clear" [96.4, 99.2] and 95.0% usable
[92.5, 97.2].

**Noise barely affects whether the words are clear; it lowers usability at the noisy end.**

| Feature | AUC: not all clear | AUC: unusable | AUC: unusable, without who-is-speaking clips |
|---|---|---|---|
| Level SNR (low) | 0.63 [0.34, 0.84] | 0.66 [0.46, 0.80] | 0.59 |
| Noise floor (high) | 0.57 | 0.63 [0.41, 0.78] | 0.53 |
| WADA-SNR (low) | 0.58 | 0.64 | 0.56 |
| Spectral flatness (high) | 0.69 | 0.75 [0.60, 0.89] | 0.75 |

Flatness is the strongest, but it measures how noise-like the whole signal is rather than how much
noise there is. It stays a reported feature.

![Usable and all-words-clear rates by decile of level SNR and noise floor](images/noise-bands.png)

By decile of level SNR (clean to noisy):

| Level SNR (dB) | Clips (pilot) | All words clear | Usable [CI] | Usable, without who-is-speaking |
|---|---|---|---|---|
| 72–82 | 68 (57) | 1.00 | 0.96 [0.89, 1.00] | 0.97 |
| 60–72 | 68 (55) | 0.99 | 0.97 | 0.97 |
| 55–60 | 68 (41) | 0.97 | 0.97 | 0.99 |
| 49–54 | 67 (37) | 0.99 | 0.96 | 0.98 |
| 44–49 | 68 (41) | 0.99 | 0.99 | 0.99 |
| 39–44 | 68 (47) | 1.00 | 0.99 | 0.99 |
| 35–39 | 67 (38) | 0.97 | 0.97 | 0.98 |
| 30–35 | 68 (34) | 0.97 | 0.96 [0.88, 1.00] | 0.98 |
| 23–30 | 68 (18) | 0.97 | 0.88 [0.79, 0.96] | 0.95 |
| 8–23 | 68 (7) | 0.96 | 0.87 [0.73, 0.97] | 0.94 |

**Three bands** on level SNR, with noise-floor equivalents alongside. The two features agree on
664 of 678 clips.

- Noticeable starts where the noisiest run of SNR ventiles has usable below 0.95.
- Beyond the validated range starts past the 20th noisiest labelled clip.

| Band | Level SNR | Noise floor | Clips | All words clear | Usable | Labelled pilot clips |
|---|---|---|---|---|---|---|
| Clean | > 29.5 dB | < −44.0 dBFS | 542 | 0.98 [0.97, 0.99] | 0.97 [0.95, 0.98] | 350 |
| Noticeable | 16.2–29.5 dB | −44.0 to −31.8 dBFS | 117 | 0.97 [0.91, 1.00] | 0.87 [0.77, 0.95] | 24 |
| Beyond the validated range | < 16.2 dB | > −31.8 dBFS | 19 | 0.95 [0.85, 1.00] | 0.89 [0.72, 1.00] | 1 |

- **Validated range:** level SNR 16.2–82 dB (noise floor −95 to −31.8 dBFS).
- **Where noisy clips come from:** C6 (noisy surroundings) and C5 (music) are mostly noticeable or
  beyond; C4 is split.
- **What the bands mean.** Noticeable noise costs about 10 points of usability, or about 4 once
  who-is-speaking clips are left out. It barely changes whether the words are clear. The band
  describes the dataset; it doesn't decide anything.

**Real recordings per band.** These are the clips tier 2 would score:
- real participants (not test) in the pilot and cohort 1;
- stored and assigned to a task;
- accepted or needing review at arrival;
- not duplicates, and not among the 735 labelled clips.

The features were computed on the server with a read-only query, and only counts were kept
(9 December 2026; `scripts/labelling/droplet/band_counts.py`).

| Source | Clips | Clean | Noticeable | Beyond the validated range |
|---|---|---|---|---|
| Pilot | 1,028 | 983 (95.6%) | 34 (3.3%) | 11 (1.1%) |
| Cohort 1 | 5,473 | 5,183 (94.7%) | 283 (5.2%) | 7 (0.1%) |

| Task type | Pilot: clean / noticeable / beyond | Cohort 1: clean / noticeable / beyond |
|---|---|---|
| Sentence | 442 / 23 / 9 | 1,956 / 97 / 4 |
| Image | 296 / 4 / 1 | 1,190 / 69 / 0 |
| Conversation starter | 143 / 0 / 0 | 1,191 / 58 / 3 |
| Free speech | 102 / 7 / 1 | 846 / 59 / 0 |

- **About 95% of real clips are clean.** The noisiest real clips that phase 5 needs number 18
  beyond the validated range and 317 noticeable.
- **The noise-floor version of the bands** puts 22 real clips beyond the range and 287 noticeable.
  The two versions agree on 6,429 of the 6,501 clips.
- **Transcripts.** All but 18 cohort-1 clips already have a `whisper_b` transcript.
- **Supervisor decisions** (A9) show how the bands relate to real rejections.

### A6. Dropped

| What | Why |
|---|---|
| Tier-1 signal check for no speech | the arrival check already rejects clear silence; the strict check added 1 clip |
| Cut off | 3 examples; the best feature catches 1 of 3 at 10% pilot review |
| Music | none of the 37 music clips with a speaker was judged unusable; the check found loud background, not music |
| Radio/TV only | 3 staged examples; real cases come from verification |
| Too quiet | C2 clips got no too-quiet votes, probably WhatsApp's gain control (B2) |

### A7. The checks in the config

`config/qc_checks.yaml`, written by `qc_checks_round2.py --part final`.

- **How the final fit works.**
  - Each model is chosen on all clips.
  - Its calibration and cut-offs come from out-of-fold scores of that fixed model, refitted per
    fold.
  - The evaluation numbers stored with each check are the nested ones above.
- **What the config holds per check:** tier, features, model, calibration, cut-offs (or
  review-only), criteria and provenance.

| Check | Model | Cut-offs |
|---|---|---|
| No speech (c) | signal: logistic on `vad_speech_ratio` (−) and `flatness` (+); ASR: `compression_ratio` low | flag if signal p ≥ 0.40 and compression ratio ≤ 0.875; pass if both below; review otherwise |
| No speech, alternative (b) | `compression_ratio` low | flag if ≤ 0.684, pass if > 1.167, review in between |
| Who is speaking | `spk_second_s` high | review if the second speaker has ≥ 1.07 s of speech, otherwise pass; never flags |
| Unusable | any of the above | flag if any flags, review if any is in review |
| Noise band | `level_snr_db` | clean > 29.5 dB, noticeable down to 16.2 dB, beyond the validated range below |

**Scope.** The no-speech cut-offs were fitted on all clips, including the 35 the arrival check
rejects. Tier 2 never sees those. On the clips it does see, flag precision will be slightly lower
than the numbers above.

### A8. What verification has to confirm

1. **No speech.** Flag precision on real clips, and which of (b) and (c) real recordings favour:
   phase 5 samples the clips where they disagree.
2. **Who is speaking.** Whether a second voice in real pilot and cohort01 recordings makes a clip
   unusable: phase 5 includes the real clips the speaker check sends to review.
3. **Cut off and radio/TV.** Whether real cases exist: sample clips with high edge levels, and
   include any real cases found.
4. **Noise.** Whether the bands hold on real recordings, especially the noisiest real clips.

**Planned Modal job.** Some features can't be computed in the server's container: it lacks Silero
VAD and pyannote. A Modal job will compute them for the real clips:
- `vad_speech_ratio`, which the no-speech signal model needs;
- the speaker features;
- a music feature.

These size the phase 5 strata and let rule (c) score real clips.

**Limits of round 2.**
- Problems are nearly all staged. Pilot clips contain 2 unusable clips and no no-speech clips, so
  real precision is unmeasured.
- Several results rest on 2–17 examples (cut off, radio/TV, who is speaking). Their intervals reach
  from near 0.4 to 1.0.
- The cut-offs are fitted and evaluated on the same 20 participants. The nested evaluation keeps
  the held-out fold unseen, but phase 5 is the first independent test.

### A9. Supervisor decisions (tier 3)

Supervisors' current verdicts were exported on 9 December 2026
(`scripts/labelling/droplet/tier3_export.py`, read-only), with signal and ASR features computed on
the server. The numbers below come from `scripts/labelling/qc_tier3_analysis.py`.

- **Volume.** 966 recordings have a verdict: 916 accepted, 50 rejected. Three were reviewed twice
  with the verdict reversed, so the decision log holds 917 accepts and 51 rejects.
- **Sources.** Pilot 546 (38 rejected); cohort 1 420 (12 rejected).
- **Rejection reasons:** noise 20, unclear 11, other 10, no speech 5, not Chichewa 4.

**Noise rejections are hard to see in the signal.**

| Group | Clean | Noticeable | Beyond the validated range | Median level SNR |
|---|---|---|---|---|
| Accepted (916) | 853 | 60 | 3 | 50.4 dB |
| Rejected: noise (20) | 15 | 4 | 1 | 42.5 dB |
| Rejected: unclear (11) | 3 | 4 | 4 | 17.5 dB |
| Other rejections (19) | 19 | 0 | 0 | — |

- **Noise rejections against accepted clips:** level SNR AUC 0.61 [0.46, 0.76], noise floor 0.60
  [0.44, 0.76]. The intervals are a bootstrap over clips, since the export has no participant IDs.
- **Most noise rejections sound clean to the meters.** 15 of 20 are in the clean band, 11 of them
  above 40 dB SNR. The noise supervisors hear is probably brief (handling, knocks or voices) rather
  than a steady background, which percentile-based levels don't capture.
- **Unclear rejections are the noisy ones:** level SNR AUC 0.94 [0.87, 1.00]. Eight of 11 are
  noticeable or beyond.
- **Rejection rate by band** (any reason): clean 4.2%, noticeable 11.8%, beyond 5 of 8.

**No speech.** The ASR rule (b) can't score 4 of the 5 no-speech rejections:
- those 4 were already rejected on arrival (1–4 s clips) and have no transcript, because the ASR
  batch skips arrival rejections;
- (b) passes the fifth, a 17-second clip with 22 words.

On accepted clips, (b) sends 51 to review: 49 pilot and 2 cohort 1. It flags none.

**Unclear.** (b) passes 10 of the 11 unclear rejections and sends 1 to review. Their transcripts
look like speech; it's the noise that makes them unclear.

**Arrival rejections.** 23 clips with a verdict were rejected on arrival. Supervisors rejected 5
(no speech 4, not Chichewa 1) and accepted 18: 16 of those are over 30 s and 2 under 5 s.

**Labelled clips.** 189 clips with a verdict are among the labelled clips, all from the pilot.

| Verdict | Raters' usable majority: usable | Unusable |
|---|---|---|
| Accept | 174 | 0 |
| Reject: noise | 9 | 0 |
| Reject: unclear | 3 | 0 |
| Reject: other | 3 | 0 |

- **Supervisors reject clips raters accept.** All 15 rejected clips were usable by rater majority
  (14 of them unanimously) and "All words clear".
- Raters marked background noise (2 or more votes) on 6 of the 9 noise rejections, against 37% of
  the accepted clips.
- Agreement is 92%. Kappa isn't informative here: raters judged every one of these clips usable.
- **What this means.** Supervisors apply a stricter standard on noise than the raters' "usable".
  Rejections are about 5% of verdicts. A check calibrated on the raters' labels will therefore pass
  most of what supervisors reject for noise.

**Nothing changes yet.** No threshold is changed by this; it feeds the phase 5 design.

## Part B: round 1

Round 1 found the features and is kept as the record. Its rules (B7) are superseded by A7.

### B1. Data

- **Clips:** 735 clips from 20 participants, each labelled blind by three raters (two raters for
  five clips): 2,200 clean labels.
  - 360 staged clips: 10 conditions (C1 to C10) × 36 clips, from 12 participants.
  - 375 pilot clips, from 13 participants.
  - 5 participants appear in both sets.
- **Positives are almost all staged.** The pilot clips contain 2 problem clips in total
  (both `unusable_speech`). So these results mostly describe staged conditions, and the pilot
  clips mainly show how often clean real recordings would be flagged by mistake.

### B2. Targets

All targets are per clip, with 1 meaning a problem. "Unanimous" means all raters gave the same
answer on that target.

| Target | Definition (from `clips.csv`) | Clips | Positives | Unanimous clips |
|---|---|---|---|---|
| `no_speech` (main) | speaker majority is "Nobody is speaking", "Only background voices" or "Only music" | 735 | 57 | 697 |
| `unusable_speech` (exploratory) | `usable_majority == 0`, among clips with `no_speech == 0` | 678 | 34 | 612 |
| `music` (exploratory) | `n_background_music >= 2` | 735 | 39 | 704 |
| combined drop (information only) | `no_speech` or `usable_majority == 0` | 735 | 91 | — |

Changes from the first plan:

- **`too_quiet` dropped.** None of the 36 C2 ("too quiet") clips got a single too-quiet vote, and
  27 of the 30 too-quiet clips are C9 silence. C2 clips are as loud as C1: the median level is
  −19.1 dBFS against −19.3 dBFS. WhatsApp's automatic gain control probably raises quiet speech
  before it reaches us, so raters can't hear it as quiet and level features can't measure it.
- **`unclear` folded into `unusable_speech`.** All 67 clips with transcribability "Few or none"
  (no clip has a "Some" majority) are already unusable. 63 of them are C9 or C10 silence.
- **`unusable` limited to clips with speech.** Without this limit it is dominated by silence, which
  `no_speech` already covers. 14 of the 34 `unusable_speech` clips have a tied speaker answer.
- **Combined drop** is reported for information. On this data it equals `usable_majority == 0`.

Positives by condition:

- `no_speech`: C9 36, C10 20, C8 1.
- `music`: C5 34, C6 3, C10 2.
- `unusable_speech`: C10 15, C4 8, C6 3, C3 2, C8 2, C1 1, C7 1, pilot 2.

### B3. Features

- **Signal features** come from `src/audio/features.py`: the default set of 13 features plus
  `vad_speech_ratio` (Silero VAD 6.3, in the `analysis` extra). They are computed on the dataset WAVs, which are byte copies
  of the stored production WAVs. One clip has no spectral features (no active frames); its missing
  values are replaced by the training median.
- **ASR features** come from `src/qc/checks.asr_features`, which is built on the tier-2 functions
  in `src/qc/metrics.py`:
  - word count, words per second, average log-probability and a flag for when it is missing;
  - compression ratio and an empty-transcript flag;
  - CER and WER for sentences, using the training normaliser. All 246 sentence prompts are free of
    digits, so all have CER.
- **Where the transcripts come from.** All are `whisper_b` at model commit `69e964d44e8d`:
  - pilot: the stored transcripts in the database;
  - staged: the deployed Modal app, through the ASR batch's client and chunking. The staged clips
    had never been transcribed. Their output is kept in a private file and was not written to the
    database.
- **Long-form clips.** 223 clips are over 30 s and were decoded long-form, so they have no
  log-probability.
- **No empty transcripts.** Whisper wrote text for every silent C9 clip: a median of 2 words,
  6.7 words per second, compression ratio 0.75.
- **Task.** The only task feature is `is_sentence`. The staged-only `silence` task identifies C9
  and C10 outright, so it is not a feature.
- **Duration** stays a candidate. Silence clips last 10–21 s, inside the range of sentences
  (5–40 s), and it was never chosen.

### B4. Method

`scripts/labelling/qc_feature_search.py`, seed 20261207.

1. **Folds.** The 20 participants are split into 5 folds of 4 participants (140–157 clips each).
   They are dealt round-robin within three groups (staged only, both sets, pilot only), so every
   fold has staged participants and positives for every target. The fold of each clip is in
   `split.csv`.
2. **Inside each outer fold, using the four training folds only:**
   - Four kinds of model are compared by inner grouped cross-validation (4 folds by participant):
     - the best single-feature rule;
     - the best two-feature logistic model (pairs taken from the 6 strongest single features);
     - an L1 logistic model, with C chosen by inner CV, cut to its top 5 features and refitted;
     - a shallow gradient-boosted model (depth 2) on its top 5 features by permutation importance.
   - The GBM is a benchmark only; the config stores rules and logistic models.
   - The simplest deployable model within 0.02 AUC of the best is kept.
   - Cut-offs are fitted on the unanimous training clips:
     - `flag_at` is the lowest score whose flagged clips reach the precision criterion, with at
       least 5 flagged clips;
     - `pass_below` is the highest score whose passed clips stay within the miss-rate criterion;
     - they may not overlap, and a criterion that can't be met leaves that zone empty.
3. **Scoring.** The held-out fold is scored with `src/qc/checks.py`, the same code the config is
   for.
4. **Pooling.** Out-of-fold zones are pooled over all clips, judged against majority labels.
   - Intervals are 95% bootstrap intervals over participants, resampled within each fold
     (2,000 draws).
   - AUC is the mean of the five per-fold AUCs. The chosen model can differ between folds, so
     pooled scores aren't on one scale.
   - Recall is also reported: the share of positives not auto-passed.
5. **Final rules.** The same procedure on all 735 clips gives the rules in the config.

`no_speech` is the tier-1 check, so it uses signal and task features only. `no_speech_asr` is the
same target with ASR features allowed, run for comparison.

### B5. Results (out of fold)

**Criteria.** "Flag precision" is the share of auto-flagged clips that are problems. "Pass miss" is
the share of auto-passed clips that are problems. Both are provisional criteria. Every target ended
with no review zone or almost none (B6).

| Target | Mean fold AUC [95% CI] | Flag / review / pass | Flag precision [CI] (criterion) | Pass miss [CI] (criterion) | Recall | Meets criteria |
|---|---|---|---|---|---|---|
| no_speech (signal) | 0.94 [0.91, 0.99] | 58 / 0 / 677 | 0.84 [0.77, 0.91] (≥ 0.95) | 0.012 [0.00, 0.02] (≤ 0.05) | 0.86 | pass miss only |
| no_speech_asr | 0.97 [0.94, 1.00] | 54 / 0 / 681 | 0.93 [0.86, 0.99] (≥ 0.95) | 0.010 [0.00, 0.02] (≤ 0.05) | 0.88 | pass miss only |
| unusable_speech | 0.70 [0.58, 0.82] | 5 / 1 / 672 | 0.40 [0.00, 1.00] (≥ 0.90) | 0.046 [0.03, 0.07] (≤ 0.03) | 0.09 | no |
| music | 0.89 [0.85, 0.94] | 1 / 0 / 734 | 0.00 (1 clip) (≥ 0.80) | 0.053 [0.04, 0.07] (≤ 0.10) | 0.00 | pass miss only, and only because nothing is flagged |
| combined drop | — | 63 / 1 / 671 | 0.94 [0.83, 1.00] (≥ 0.90) | 0.046 [0.03, 0.07] (≤ 0.03) | 0.66 | flag precision only |

On the unanimous clips alone, `no_speech` (signal) flags 38 clips, 37 of them correctly
(precision 0.97), and misses none. Its errors come from clips where raters disagreed.

Per-fold AUCs:

- no_speech: 1.00, 0.99, 0.82, 1.00, 0.90
- unusable_speech: 0.62, 0.66, 0.72, 0.90, 0.58
- music: 0.95, 0.86, 0.85, 0.83, 0.99

#### By source and condition

**no_speech (signal):**

- **Pilot:** 0 of 375 flagged, 0 positives.
- **C9:** all 36 positives flagged.
- **C10 (silence with background speech):** 12 of 20 positives flagged, 8 missed, and 5 more
  clips flagged although the majority said someone was speaking. A VAD hears background speech as
  speech, and raters split on whether it counts as a main speaker.
- **C3 and C8:** 4 false flags in total.

**no_speech_asr:**

- **Pilot:** 1 false flag.
- **C10:** 7 positives missed.
- **Elsewhere:** 2 false flags.

**unusable_speech:**

- **C4 (background voices):** all 8 positives auto-passed.
- **C10:** 12 of 15 positives auto-passed.
- **Pilot:** both positives passed.
- **C5:** 3 false flags.

**music:**

- **C5:** all 34 positives auto-passed.

#### Single features (out of fold, mean fold AUC [95% CI])

| Target | Best single features |
|---|---|
| no_speech (signal) | speech_level_dbfs 0.95 [0.92, 0.99]; vad_speech_ratio 0.95 [0.91, 1.00]; mean_dbfs 0.94; flatness 0.93 |
| no_speech_asr | compression_ratio 0.98 [0.96, 1.00]; word_count 0.97 [0.94, 1.00]; then the signal features above |
| unusable_speech | rolloff_hz 0.84 [0.71, 0.92]; avg_logprob 0.83 [0.74, 0.86]; flatness 0.79; word_count 0.70 |
| music | noise_floor_dbfs 0.90 [0.86, 0.94]; active_ratio 0.89 [0.85, 0.93]; wada_snr_db 0.88; level_snr_db 0.87 |

#### Stability across folds

| Target | Models chosen in the five folds |
|---|---|
| no_speech (signal) | `vad_speech_ratio` + `flatness` in 3 folds; `vad_speech_ratio` alone in 1; `speech_level_dbfs` + `level_snr_db` in 1 |
| no_speech_asr | `compression_ratio` or `word_count`, alone or with `flatness` |
| unusable_speech | different every fold: rolloff, log-probability, flatness, compression ratio and SNR in various combinations |
| music | `noise_floor_dbfs` in 4 folds, `active_ratio` in 1 |

The music flag zone was empty in 3 of 5 folds: 0.80 precision couldn't be reached on the training
clips.

### B6. Findings

1. **no_speech is the only target with a usable signal check, and it still misses its flag
   criterion.**
   - Precision is 0.84 against 0.95. The ASR version reaches 0.93, with an interval reaching 0.99.
   - Both work on unambiguous clips. The errors are C10 clips (silence with background speech),
     where raters themselves disagreed.
   - Neither falsely flags more than 1 of the 375 real pilot clips.
2. **The fitted zones leave no review band.** The unanimous training clips are close to
   separable, so the lowest valid `flag_at` and the highest valid `pass_below` meet. The
   ambiguous clips that a review band should catch aren't used in the fit, because the cut-offs
   are fitted on unanimous clips only.
3. **The pass-miss criterion doesn't bind when positives are rare.**
   - Prevalence is 7.8% for no_speech, 5.0% for unusable_speech and 5.3% for music.
   - With limits of 5%, 3% and 10%, passing nearly everything comes close to, or meets, each
     limit. Music shows it: it meets its pass-miss criterion while catching none of its 39
     positives.
   - In real recordings problems are rarer still, so this gets worse. A criterion on recall would
     be needed for the pass zone to mean something.
4. **Music has signal (AUC 0.89) but no usable flag zone.** Music clips have a higher noise floor,
   but the overlap with other noisy clips (C6) means 0.80 precision isn't reached at any cut-off
   with enough clips.
5. **unusable_speech has little signal** (AUC 0.70, and the model changes with every fold).
   Background-voice clips (C4) aren't separated from clean speech by any feature tried. This
   target can't be automated with these features and stays with human review.
6. **Tiers.**
   - no_speech (signal) and music use signal features only, so they could run in tier 1.
   - no_speech_asr and unusable_speech need ASR features, so they belong in tier 2.

### B7. Round-1 rules (fitted on all 735 clips; superseded by A7)

These are in `config/qc_checks.yaml`, with the coefficients, cut-offs, criteria, and the commit and
seed that produced them.

| Target | Tier | Model | Zones |
|---|---|---|---|
| no_speech | 1 | logistic on `vad_speech_ratio` (−) and `flatness` (+) | flag if p ≥ 0.34, else pass |
| no_speech_asr | 2 | rule: `compression_ratio` low | flag if ≤ 0.834, else pass |
| unusable_speech | 2 | logistic on rolloff, log-probability, WADA-SNR, word count, compression ratio | flag if p ≥ 0.58, else pass (out-of-fold precision 0.40: do not use) |
| music | 1 | rule: `noise_floor_dbfs` high | flag if ≥ −27.7 dBFS, else pass (out of fold: no flags) |

On all 735 clips, in sample, the final rules flag:

- no_speech: 58
- no_speech_asr: 55
- unusable_speech: 46
- music: 6

The out-of-fold results in B5 are the ones to trust.

### B8. Limits

- **Few positives, nearly all staged.**
  - Acted conditions may be more extreme or more uniform than real problems.
  - Precision on real recordings isn't measured here; phase 5 does that.
  - Intervals are wide: unusable_speech flag precision ranges from 0 to 1.
- **Few participants.** Twenty participants and five folds of four: each fold's AUC rests on 2–3
  staged participants.
- **Majority labels.** Ties count as "not a problem" (14 speaker ties), and the C10 labels are
  themselves uncertain.
- **Imputation.** Missing log-probabilities on long-form clips are filled with the training
  median, with a missing flag alongside.
- **Recording processing.** WhatsApp's processing changes levels before we see them: it explains
  `too_quiet`, and it weakens every absolute level feature.

## Reproducing

Private inputs (data/labelling/private/, never shared): the database export of pilot transcripts
and sentence prompts, the staged prompts, and the Modal transcripts of the staged clips. The
speaker features need the pyannote models (accepted terms and a Hugging Face token).

```
uv sync --extra analysis
uv run python -m scripts.labelling.transcribe_clips --key data/labelling/keys/qc-2026-11-key.csv \
    --audio-dir data/labelling/dataset/qc-2026-11/audio --source staged \
    --out data/labelling/private/qc-2026-11-asr-whisper_b.jsonl --expect-revision 69e964d44e8d
uv run python -m scripts.labelling.qc_clip_features --dataset data/labelling/dataset/qc-2026-11 \
    --key data/labelling/keys/qc-2026-11-key.csv \
    --db-export data/labelling/private/qc-2026-11-db-asr-prompts.csv \
    --staged-prompts data/labelling/private/qc-2026-11-db-staged-prompts.csv \
    --modal data/labelling/private/qc-2026-11-asr-whisper_b.jsonl --speakers
# Round 1 (writes its own config; keep it out of config/qc_checks.yaml):
uv run python -m scripts.labelling.qc_feature_search --dataset data/labelling/dataset/qc-2026-11 \
    --config data/labelling/dataset/qc-2026-11/qc_checks_round1.yaml
# Round 2, parts 1-4, then the config:
for part in 1 2 3 4 final; do
  uv run python -m scripts.labelling.qc_checks_round2 --dataset data/labelling/dataset/qc-2026-11 --part $part
done
```

Outputs in the dataset folder:
- round 1: `signal_features.csv`, `asr_features.csv`, `split.csv`, `oof.csv` and
  `search_results.json`;
- round 2: `speaker_features.csv`, `round2_part<N>.json` (aggregate numbers) and
  `round2_part<N>_clips.csv` (clip-level zones, private).
