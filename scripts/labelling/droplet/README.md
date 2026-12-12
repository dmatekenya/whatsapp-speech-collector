# Read-only QC jobs for the server

Two jobs for the QC calibration study, run by hand in the api container on the server. Both
open a read-only transaction, write nothing to the database and install nothing. They run from
`data/tmp-qc/`, which the container sees as `/app/data/tmp-qc/`. Delete that folder afterwards.

- `band_counts.py`: noise-band counts of the clips tier 2 would score (aggregate counts only).
- `tier3_export.py`: one row per recording with a supervisor verdict. Each row holds the verdict,
  the reason, signal features and ASR features. There is no audio, transcript or prompt text,
  notes or participant ID. Without Silero VAD in the container, `vad_speech_ratio` is skipped,
  and stderr says so.

Files needed in `data/tmp-qc/`:
- from this folder: both scripts, `noise_band_edges.json` and `labelled_recording_ids.txt`;
- from `src/`: `audio/features.py`, `audio/vad.py` and `qc/checks.py`.

## On the server

```
cd ~/WhatsApp-speech-collector
git fetch origin studies-qc-calibration
mkdir data/tmp-qc
for f in band_counts.py tier3_export.py noise_band_edges.json labelled_recording_ids.txt; do
  git show FETCH_HEAD:scripts/labelling/droplet/$f > data/tmp-qc/$f
done
git show FETCH_HEAD:src/audio/features.py > data/tmp-qc/features.py
git show FETCH_HEAD:src/audio/vad.py > data/tmp-qc/vad.py
git show FETCH_HEAD:src/qc/checks.py > data/tmp-qc/checks.py

docker compose exec -T -e PYTHONDONTWRITEBYTECODE=1 api \
  python /app/data/tmp-qc/band_counts.py > data/tmp-qc/band_counts.csv
docker compose exec -T -e PYTHONDONTWRITEBYTECODE=1 api \
  python /app/data/tmp-qc/tier3_export.py > data/tmp-qc/tier3_features.csv
```

## On your computer, from the repository root

```
scp di-droplet:WhatsApp-speech-collector/data/tmp-qc/band_counts.csv \
  data/labelling/private/qc-band-counts-$(date +%F).csv
scp di-droplet:WhatsApp-speech-collector/data/tmp-qc/tier3_features.csv \
  data/labelling/private/qc-tier3-features-$(date +%F).csv
```

## Then on the server

```
rm -rf ~/WhatsApp-speech-collector/data/tmp-qc
```
