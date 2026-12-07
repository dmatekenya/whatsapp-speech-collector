# QC calibration: feature search report

December 2026. Measurement only: nothing in the bot, the worker, the ASR batch or the database
changes. The rules found here are in `config/qc_checks.yaml` and are scored by `src/qc/checks.py`.
Nothing calls them yet.

This report covers phases 1 to 4 of the feature search: targets, features, the cross-validated
search, results and the final rules. The verification sample of new recordings (phase 5) comes
after it. All numbers are aggregates over the labelled dataset `qc-2026-11`.

## 1. Data

- **Clips:** 735 clips from 20 participants, each labelled blind by three raters (two raters for
  five clips): 2,200 clean labels.
  - 360 staged clips: 10 conditions (C1 to C10) × 36 clips, from 12 participants.
  - 375 pilot clips, from 13 participants.
  - 5 participants appear in both sets.
- **Positives are almost all staged.** The pilot clips contain 2 problem clips in total
  (both `unusable_speech`). So these results mostly describe staged conditions, and the pilot
  clips mainly show how often clean real recordings would be flagged by mistake.

## 2. Targets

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

## 3. Features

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

## 4. Method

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

## 5. Results (out of fold)

**Criteria.** "Flag precision" is the share of auto-flagged clips that are problems. "Pass miss" is
the share of auto-passed clips that are problems. Both are provisional criteria. Every target ended
with no review zone or almost none (section 6).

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

### By source and condition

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

### Single features (out of fold, mean fold AUC [95% CI])

| Target | Best single features |
|---|---|
| no_speech (signal) | speech_level_dbfs 0.95 [0.92, 0.99]; vad_speech_ratio 0.95 [0.91, 1.00]; mean_dbfs 0.94; flatness 0.93 |
| no_speech_asr | compression_ratio 0.98 [0.96, 1.00]; word_count 0.97 [0.94, 1.00]; then the signal features above |
| unusable_speech | rolloff_hz 0.84 [0.71, 0.92]; avg_logprob 0.83 [0.74, 0.86]; flatness 0.79; word_count 0.70 |
| music | noise_floor_dbfs 0.90 [0.86, 0.94]; active_ratio 0.89 [0.85, 0.93]; wada_snr_db 0.88; level_snr_db 0.87 |

### Stability across folds

| Target | Models chosen in the five folds |
|---|---|
| no_speech (signal) | `vad_speech_ratio` + `flatness` in 3 folds; `vad_speech_ratio` alone in 1; `speech_level_dbfs` + `level_snr_db` in 1 |
| no_speech_asr | `compression_ratio` or `word_count`, alone or with `flatness` |
| unusable_speech | different every fold: rolloff, log-probability, flatness, compression ratio and SNR in various combinations |
| music | `noise_floor_dbfs` in 4 folds, `active_ratio` in 1 |

The music flag zone was empty in 3 of 5 folds: 0.80 precision couldn't be reached on the training
clips.

## 6. Findings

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

## 7. Final rules (fitted on all 735 clips)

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

The out-of-fold results in section 5 are the ones to trust.

## 8. Limits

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

## 9. Reproducing

Private inputs (data/labelling/private/, never shared): the database export of pilot transcripts
and sentence prompts, the staged prompts, and the Modal transcripts of the staged clips.

```
uv sync --extra analysis
uv run python -m scripts.labelling.transcribe_clips --key data/labelling/keys/qc-2026-11-key.csv \
    --audio-dir data/labelling/dataset/qc-2026-11/audio --source staged \
    --out data/labelling/private/qc-2026-11-asr-whisper_b.jsonl --expect-revision 69e964d44e8d
uv run python -m scripts.labelling.qc_clip_features --dataset data/labelling/dataset/qc-2026-11 \
    --key data/labelling/keys/qc-2026-11-key.csv \
    --db-export data/labelling/private/qc-2026-11-db-asr-prompts.csv \
    --staged-prompts data/labelling/private/qc-2026-11-db-staged-prompts.csv \
    --modal data/labelling/private/qc-2026-11-asr-whisper_b.jsonl
uv run python -m scripts.labelling.qc_feature_search --dataset data/labelling/dataset/qc-2026-11 \
    --config config/qc_checks.yaml
```

Outputs in the dataset folder: `signal_features.csv`, `asr_features.csv`, `split.csv`, `oof.csv`
and `search_results.json`.
