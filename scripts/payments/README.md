# Minutes per speaker before paying

`round_minutes.py` sums the minutes the bot counted for each speaker in one round and flags clips
to check before paying. You run it by hand in the api container on the server.

- It opens a read-only transaction and installs nothing.
- It runs from `data/tmp-qc/`, which the container sees as `/app/data/tmp-qc/`.
- It writes these files to that same folder:
  - `<round>_clips.csv`
  - `<round>_speakers.csv`
  - `selection.csv` and `ids.txt`, for the speakers to listen to first
- The outputs hold participant IDs only: no names, phone numbers, transcripts or audio.
- The thresholds are the settings at the top of the script. The docstring explains each flag
  and how the minutes add up.

It needs `src/audio/features.py` next to it, because the deployed code doesn't include it.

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
