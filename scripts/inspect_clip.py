"""Look inside one listening-page clip: loudness over time, and candidate crackle measures.

Prints the level SNR the way the QC features compute it, then the same clip cut into
2-second segments with measures that might catch crackle/distortion, and saves a picture
(waveform, loudness per 30 ms slice, spectrogram) next to the audio. No audio leaves your laptop.

Usage, from the repo root:
  python inspect_clip.py --dir data/review/noise-2026-12 --no 13
  python inspect_clip.py --wav path/to/clip.wav

Needs numpy and matplotlib.
"""

import argparse
import csv
import wave
from pathlib import Path

import numpy as np

FRAME_MS = 30
SEGMENT_S = 2.0
EPS = 1e-12


# ====
# READ
# ====
def read_wav(path):
    with wave.open(str(path)) as w:
        sr, width, ch = w.getframerate(), w.getsampwidth(), w.getnchannels()
        raw = w.readframes(w.getnframes())
    if width != 2:
        raise SystemExit(f"expected 16-bit WAV, got {8 * width}-bit")
    x = np.frombuffer(raw, dtype="<i2").astype(np.float64) / 32768.0
    if ch > 1:
        x = x.reshape(-1, ch).mean(axis=1)
    return x, sr


def find_clip(folder, number):
    with open(Path(folder) / "selection.csv", newline="") as f:
        for row in csv.DictReader(f):
            if int(row["listen_no"]) == number:
                return Path(folder) / "audio" / f"{row['recording_id']}.wav", row
    raise SystemExit(f"clip #{number} not in selection.csv")


# ========
# MEASURES
# ========
def frames(x, sr):
    size = sr * FRAME_MS // 1000
    n = len(x) // size
    return x[: n * size].reshape(n, size)


def frame_db(fr):
    return 10 * np.log10(np.maximum((fr ** 2).mean(axis=1), EPS))


def flatness(fr):
    """Median spectral flatness of the given frames: near 1 noise-like, near 0 tonal/speech-like."""
    if len(fr) == 0:
        return float("nan")
    p = np.abs(np.fft.rfft(fr * np.hanning(fr.shape[1]), axis=1)) ** 2
    return float(np.median(np.exp(np.log(p + EPS).mean(axis=1)) / (p.mean(axis=1) + EPS)))


def describe(x, sr):
    fr = frames(x, sr)
    db = frame_db(fr)
    floor, speech = np.percentile(db, 10), np.percentile(db, 90)
    jumps = np.abs(np.diff(db))
    print(f"duration {len(x) / sr:.1f} s, {len(db)} slices of {FRAME_MS} ms")
    print(f"noise floor (10th pct) {floor:6.1f} dBFS | speech level (90th pct) {speech:6.1f} dBFS | "
          f"level SNR {speech - floor:5.1f} dB")
    print(f"clipped samples {100 * np.mean(np.abs(x) >= 0.999):.2f}%")
    print()

    per_seg = int(SEGMENT_S * 1000 / FRAME_MS)
    print(f"{'segment':>11} {'median dB':>9} {'max jump':>8} {'jumps>12dB':>10} {'crest':>6} "
          f"{'kurtosis':>8} {'flatness(loud)':>14} {'clipped%':>8}")
    for start in range(0, len(db), per_seg):
        d = db[start:start + per_seg]
        j = jumps[start:start + per_seg - 1] if start + 1 < len(db) else np.array([0.0])
        seg = x[start * fr.shape[1]:(start + per_seg) * fr.shape[1]]
        rms = np.sqrt(np.mean(seg ** 2) + EPS)
        crest = 20 * np.log10(np.max(np.abs(seg)) / rms + EPS)
        z = (seg - seg.mean()) / (seg.std() + EPS)
        kurt = float(np.mean(z ** 4))
        loud = fr[start:start + per_seg][d >= np.percentile(d, 50)]
        t0 = start * FRAME_MS / 1000
        print(f"{t0:5.1f}-{t0 + len(d) * FRAME_MS / 1000:4.1f}s {np.median(d):9.1f} {j.max():8.1f} "
              f"{int((j > 12).sum()):10d} {crest:6.1f} {kurt:8.1f} {flatness(loud):14.3f} "
              f"{100 * np.mean(np.abs(seg) >= 0.999):8.2f}")
    print()
    print("Reading the table: crackle tends to show as more large jumps between slices, a higher")
    print("crest factor and kurtosis (short sharp peaks) and higher flatness in the loud slices")
    print("(noise-like rather than speech-like). Compare the crackly segments with the clean ones.")
    return db


def plot(x, sr, db, out, title):
    import matplotlib
    matplotlib.use("Agg")
    import matplotlib.pyplot as plt
    import warnings
    warnings.filterwarnings("ignore", category=RuntimeWarning)  # log of digital silence in the spectrogram
    t = np.arange(len(x)) / sr
    tf = (np.arange(len(db)) + 0.5) * FRAME_MS / 1000
    fig, ax = plt.subplots(3, 1, figsize=(11, 8), sharex=True)
    ax[0].plot(t, x, lw=0.4, color="#1F4E5F")
    ax[0].set_ylabel("waveform")
    ax[1].plot(tf, db, lw=1, color="#1F7A75")
    for q, c in [(10, "#888"), (90, "#F2A65A")]:
        ax[1].axhline(np.percentile(db, q), ls="--", lw=1, color=c, label=f"{q}th percentile")
    ax[1].set_ylabel("dBFS per 30 ms")
    ax[1].legend(loc="lower right", fontsize=8)
    ax[2].specgram(x, NFFT=512, Fs=sr, noverlap=384, cmap="magma")
    ax[2].set_ylabel("Hz")
    ax[2].set_xlabel("seconds")
    fig.suptitle(title)
    fig.tight_layout()
    fig.savefig(out, dpi=110)
    print(f"picture saved: {out}")


# ====
# MAIN
# ====
def main():
    p = argparse.ArgumentParser(description=__doc__.split("\n")[0])
    p.add_argument("--dir", help="listening folder with selection.csv and audio/")
    p.add_argument("--no", type=int, help="clip number on the listening page")
    p.add_argument("--wav", help="or: a WAV file directly")
    a = p.parse_args()
    if a.wav:
        path, title = Path(a.wav), Path(a.wav).name
    elif a.dir and a.no:
        path, row = find_clip(a.dir, a.no)
        title = f"clip #{a.no}"
    else:
        p.error("give --dir and --no, or --wav")
    x, sr = read_wav(path)
    db = describe(x, sr)
    plot(x, sr, db, path.with_suffix(".inspect.png"), title)


if __name__ == "__main__":
    main()
