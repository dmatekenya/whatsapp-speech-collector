# Minutes per speaker before paying

`round_minutes.py` sums the minutes the bot counted for each speaker in one round and flags clips
to check before paying. You run it by hand in the api container on the server.

- It opens a read-only transaction and installs nothing.
- It runs from `data/tmp-qc/`, which the container sees as `/app/data/tmp-qc/`.
- It writes these files to that same folder:
  - `<round>_clips.csv`
  - `<round>_speakers.csv`
  - `selection.csv` and `ids.txt`, for the speakers to check before paying
- The outputs hold participant IDs only: no names, phone numbers, transcripts or audio.
- The thresholds are the settings at the top of the script. The docstring explains each flag
  and how the minutes add up.
- It needs `src/audio/features.py` next to it, because the deployed code doesn't include it.

## The payment table (`<round>_speakers.csv`)

One row per speaker. All durations are in minutes, rounded to two decimals, so each row adds up
as shown. Each clip is counted once, under the first column below that applies. A supervisor's
accept overrides the automatic checks, so an accepted clip is paid.

| Column | What it means |
|---|---|
| `participant_id` | The speaker's study ID (no names or phone numbers). |
| `recorded` | Minutes the bot counted for the speaker in this round. |
| `supervisor_rejected` | Minutes a supervisor listened to and rejected. Not paid. |
| `wrong_sentence` | Read-aloud sentences whose transcript is far from the sentence: more than 40% of characters wrong (CER above 0.40). Sentences with digits are skipped, because numbers are transcribed as words. Not paid. |
| `wrong_sentence_supervisor_accepted` | The same check, but a supervisor listened and accepted the clip. Paid; shown only to see how often the check and supervisors disagree. |
| `no_speech` | Clips that seem to hold no speech: no words in a clip over 5 seconds, or a transcript only a few characters long, too short to be the clip's speech (compression ratio at most 0.684). Not paid. |
| `extreme_noise` | Clips so noisy the speech is hard to make out (level SNR below 16.2 dB). Not paid. A clip that is both no-speech and noisy counts under `no_speech`. |
| `total_rejected` | `supervisor_rejected` + `wrong_sentence` + `no_speech` + `extreme_noise`. |
| `accepted` | `recorded` − `total_rejected`: the minutes to pay. |
| `pay_mwk` | `accepted` × 700 MWK, rounded to whole kwacha. The rate is `MWK_PER_MINUTE` at the top of the script. |
| `check_before_paying` | 1 if more than 15% of the speaker's minutes were rejected, or more than 5 minutes were `wrong_sentence`. Listen to their rejected clips (in `selection.csv`) before paying. |

## On the server

```
cd ~/WhatsApp-speech-collector
git fetch origin studies-qc-calibration
mkdir data/tmp-qc
git show FETCH_HEAD:scripts/payments/round_minutes.py > data/tmp-qc/round_minutes.py
git show FETCH_HEAD:src/audio/features.py > data/tmp-qc/features.py
docker compose exec -T -e PYTHONDONTWRITEBYTECODE=1 api \
  python /app/data/tmp-qc/round_minutes.py --round cohort-1
```

The summary goes to the terminal. It shows the clips, minutes, flag counts and how many
speakers to listen to first.

## On your computer, from the repository root

```
mkdir -p data/payments/cohort-1
for f in cohort-1_clips.csv cohort-1_speakers.csv selection.csv ids.txt; do
  scp di-droplet:WhatsApp-speech-collector/data/tmp-qc/$f data/payments/cohort-1/
done
```

For a listening page, put the WAVs listed in `ids.txt` in `data/payments/cohort-1/audio/`, named
`<recording_id>.wav`. Then run:

```
python scripts/make_review_page.py page --dir data/payments/cohort-1
```

## Then on the server

```
rm -rf ~/WhatsApp-speech-collector/data/tmp-qc
```
