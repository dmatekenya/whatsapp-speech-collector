"""Signal features of one clip for QC calibration, computed by name with adjustable settings.

Used by notebooks/qc_calibration_analysis.ipynb and scripts/labelling/compute_clip_features.py
to relate rater labels to things the QC pipeline can measure. Pure functions of the audio, no
database. Builds on src/audio/levels.py (reading, the energy-based active ratio) and
src/qc/metrics.py (WADA-SNR) rather than repeating them.

Choose what to compute and how:

    from src.audio.features import FEATURES, Settings, compute_file
    compute_file(path)                                         # the default set
    compute_file(path, ["noise_floor_dbfs", "level_snr_db"])   # only these
    compute_file(path, settings=Settings(noise_percentile=5))  # different settings

Shared steps (framing, frame levels, the spectrum) are computed once per clip and only when a
requested feature needs them, so asking for fewer features is cheaper.

Frame levels are RMS levels in dBFS of FRAME_MS frames, as in src/audio/levels.py. WhatsApp's
automatic gain control makes absolute loudness unreliable, so most features are relative:

- noise_floor_dbfs: noise_percentile of frame levels (default 10th), the background between
  words; the same definition as scripts/labelling/sample_pilot_clips.py.
- speech_level_dbfs: speech_percentile of frame levels (default 90th), the loud frames.
- level_snr_db: speech_level - noise_floor; does not saturate the way WADA-SNR does.
- relative_active_ratio: share of frames at least active_above_floor_db above the floor
  (follows the gain). Spectral features are averaged over these active frames.
- hf_ratio: share of active-frame energy above hf_cutoff_hz (low for muffled/distant speech).
- rolloff_hz: median frequency below which rolloff_share of an active frame's energy lies.
- flatness: median spectral flatness of active frames (near 1 noise-like, near 0 tonal).
- clipped_ratio: share of samples at or above clip_level of full scale.
- edge_start_db, edge_end_db: loudest frame in the first / last edge_ms of the clip, in dB above
  the noise floor; edge_max_db is the larger. Speech right at an edge suggests a cut-off clip.
- vad_speech_ratio: Silero VAD speech share (src/audio/vad.py; optional, slow, not default).
- vad_start_gap_s, vad_end_gap_s: Silero VAD seconds before the first and after the last speech
  (optional, not default; the model runs once per clip for all VAD features).
"""

from collections.abc import Callable, Iterable
from dataclasses import dataclass
from functools import cached_property
from pathlib import Path

import numpy as np

from src.audio.levels import SILENCE_DBFS, Wav, measure, read_wav
from src.qc.metrics import wada_snr

_EPS = 1e-12


# ========
# SETTINGS
# ========
@dataclass(frozen=True)
class Settings:
    frame_ms: int = 30
    active_dbfs: float = -45.0          # fixed threshold for active_ratio (as in the worker)
    noise_percentile: float = 10.0
    speech_percentile: float = 90.0
    active_above_floor_db: float = 10.0
    hf_cutoff_hz: float = 4000.0
    rolloff_share: float = 0.85
    clip_level: float = 0.999
    vad_threshold: float = 0.5
    edge_ms: int = 200


# ==========================
# SHARED, COMPUTED ON DEMAND
# ==========================
class ClipAudio:
    """One clip plus the intermediate results features share. Each is computed at most once."""

    def __init__(self, wav: Wav, settings: Settings, path: Path | None = None):
        self.wav, self.s, self.path = wav, settings, path

    @cached_property
    def x(self) -> np.ndarray:
        """Samples scaled to -1..1."""
        return np.asarray(self.wav.samples, dtype=np.float64) / self.wav.full_scale

    @cached_property
    def levels(self):
        return measure(self.wav, self.s.frame_ms, self.s.active_dbfs)

    @cached_property
    def framed(self) -> np.ndarray:
        """Whole frames as rows; a trailing part-frame is dropped."""
        size = max(1, self.wav.sample_rate * self.s.frame_ms // 1000)
        n = len(self.x) // size
        return self.x[: n * size].reshape(n, size)

    @cached_property
    def frame_db(self) -> np.ndarray:
        power = (self.framed ** 2).mean(axis=1)
        return np.maximum(10 * np.log10(np.maximum(power, _EPS)), SILENCE_DBFS)

    @cached_property
    def floor(self) -> float | None:
        return float(np.percentile(self.frame_db, self.s.noise_percentile)) if len(self.frame_db) else None

    @cached_property
    def active(self) -> np.ndarray:
        if self.floor is None:
            return np.zeros(0, dtype=bool)
        return self.frame_db >= self.floor + self.s.active_above_floor_db

    @cached_property
    def spectrum(self) -> tuple[np.ndarray, np.ndarray] | None:
        """(power per active frame and frequency bin, bin frequencies); None if no active frame."""
        frames = self.framed[self.active] if len(self.active) else self.framed[:0]
        if len(frames) == 0:
            return None
        window = np.hanning(frames.shape[1])
        power = np.abs(np.fft.rfft(frames * window, axis=1)) ** 2
        return power, np.fft.rfftfreq(frames.shape[1], d=1.0 / self.wav.sample_rate)


# ========
# FEATURES
# ========
FEATURES: dict[str, Callable[[ClipAudio], float | None]] = {}


def feature(name: str):
    """Register a feature function under its name."""
    def register(fn):
        FEATURES[name] = fn
        return fn
    return register


@feature("duration_s")
def _duration(a):
    return a.wav.duration_s


@feature("mean_dbfs")
def _mean_dbfs(a):
    return a.levels.mean_dbfs


@feature("peak_dbfs")
def _peak_dbfs(a):
    return a.levels.peak_dbfs


@feature("active_ratio")
def _active_ratio(a):
    return a.levels.active_ratio


@feature("noise_floor_dbfs")
def _noise_floor(a):
    return a.floor


@feature("speech_level_dbfs")
def _speech_level(a):
    return float(np.percentile(a.frame_db, a.s.speech_percentile)) if len(a.frame_db) else None


@feature("level_snr_db")
def _level_snr(a):
    speech = _speech_level(a)
    return None if speech is None else speech - a.floor


@feature("relative_active_ratio")
def _relative_active(a):
    return float(a.active.mean()) if len(a.active) else None


@feature("wada_snr_db")
def _wada(a):
    return wada_snr(np.asarray(a.wav.samples, dtype=np.float64))


@feature("hf_ratio")
def _hf_ratio(a):
    if a.spectrum is None:
        return None
    power, freqs = a.spectrum
    return float(power[:, freqs >= a.s.hf_cutoff_hz].sum() / (power.sum() + _EPS))


@feature("rolloff_hz")
def _rolloff(a):
    if a.spectrum is None:
        return None
    power, freqs = a.spectrum
    cumulative = np.cumsum(power, axis=1) / (power.sum(axis=1, keepdims=True) + _EPS)
    return float(np.median(freqs[np.argmax(cumulative >= a.s.rolloff_share, axis=1)]))


@feature("flatness")
def _flatness(a):
    if a.spectrum is None:
        return None
    power, _ = a.spectrum
    flat = np.exp(np.log(power + _EPS).mean(axis=1)) / (power.mean(axis=1) + _EPS)
    return float(np.median(flat))


@feature("clipped_ratio")
def _clipped(a):
    return float((np.abs(a.x) >= a.s.clip_level).mean()) if len(a.x) else 0.0


def _edge_db(a, start: bool) -> float | None:
    n = max(1, a.s.edge_ms // a.s.frame_ms)
    if a.floor is None or not len(a.frame_db):
        return None
    edge = a.frame_db[:n] if start else a.frame_db[-n:]
    return float(edge.max() - a.floor)


@feature("edge_start_db")
def _edge_start(a):
    return _edge_db(a, True)


@feature("edge_end_db")
def _edge_end(a):
    return _edge_db(a, False)


@feature("edge_max_db")
def _edge_max(a):
    ends = [v for v in (_edge_db(a, True), _edge_db(a, False)) if v is not None]
    return max(ends) if ends else None


@feature("vad_speech_ratio")
def _vad(a):
    if a.path is None:
        raise ValueError("vad_speech_ratio needs the file path (use compute_file)")
    from src.audio.vad import vad_speech_ratio
    return vad_speech_ratio(a.path, a.s.vad_threshold)


@feature("vad_start_gap_s")
def _vad_start_gap(a):
    if a.path is None:
        raise ValueError("vad_start_gap_s needs the file path (use compute_file)")
    from src.audio.vad import vad_edge_gaps
    return vad_edge_gaps(a.path, a.s.vad_threshold)[0]


@feature("vad_end_gap_s")
def _vad_end_gap(a):
    if a.path is None:
        raise ValueError("vad_end_gap_s needs the file path (use compute_file)")
    from src.audio.vad import vad_edge_gaps
    return vad_edge_gaps(a.path, a.s.vad_threshold)[1]


# Everything except the slow, optional VAD features.
VAD_FEATURES = ["vad_speech_ratio", "vad_start_gap_s", "vad_end_gap_s"]
DEFAULT_FEATURES = [name for name in FEATURES if name not in VAD_FEATURES]


# =======
# COMPUTE
# =======
def compute(wav: Wav, names: Iterable[str] | None = None, settings: Settings | None = None,
            path: Path | None = None) -> dict[str, float | None]:
    names = list(DEFAULT_FEATURES if names is None else names)
    unknown = [n for n in names if n not in FEATURES]
    if unknown:
        raise ValueError(f"unknown feature(s) {unknown}; known: {list(FEATURES)}")
    clip = ClipAudio(wav, settings or Settings(), path)
    return {name: FEATURES[name](clip) for name in names}


def compute_file(path: Path, names: Iterable[str] | None = None,
                 settings: Settings | None = None) -> dict[str, float | None]:
    return compute(read_wav(path), names, settings, Path(path))
