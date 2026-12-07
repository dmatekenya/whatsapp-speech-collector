"""Learned voice activity detection (Silero VAD), optional.

The energy-based active ratio in src/audio/levels.py counts any sound as activity: a fan,
traffic or music. A learned VAD responds to speech only, so comparing the two separates
"something is there" from "someone is speaking". It still counts background speech as speech
(condition C10), which is why level features are kept alongside it.

Needs the optional package silero-vad (which pulls in torch); it is imported only when used:
    pip install silero-vad
Not used by the bot or the worker; for analysis only.
"""

from functools import lru_cache
from pathlib import Path

import numpy as np

from src.audio.levels import read_wav

SAMPLE_RATE = 16000  # Silero works at 8 or 16 kHz; the worker's WAVs are 16 kHz


@lru_cache(maxsize=1)
def _model():
    try:
        from silero_vad import load_silero_vad
    except ImportError as exc:
        raise RuntimeError("Silero VAD is not installed: pip install silero-vad") from exc
    return load_silero_vad()


def vad_speech_seconds(path: Path, threshold: float = 0.5) -> tuple[float, float]:
    """(speech seconds, clip seconds) by Silero VAD at the given speech probability threshold."""
    import torch
    from silero_vad import get_speech_timestamps

    wav = read_wav(path)
    if wav.sample_rate != SAMPLE_RATE:
        raise ValueError(f"{Path(path).name}: expected {SAMPLE_RATE} Hz, got {wav.sample_rate}")
    audio = torch.from_numpy(np.asarray(wav.samples, dtype=np.float32) / wav.full_scale)
    stamps = get_speech_timestamps(audio, _model(), sampling_rate=SAMPLE_RATE,
                                   threshold=threshold, return_seconds=True)
    return float(sum(s["end"] - s["start"] for s in stamps)), wav.duration_s


def vad_speech_ratio(path: Path, threshold: float = 0.5) -> float | None:
    speech, duration = vad_speech_seconds(path, threshold)
    return speech / duration if duration > 0 else None
