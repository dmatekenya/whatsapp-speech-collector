"""Clip signal features (src/audio/features.py): synthetic signals with known answers."""

from array import array

import numpy as np
import pytest

from src.audio.features import DEFAULT_FEATURES, FEATURES, Settings, compute
from src.audio.levels import SILENCE_DBFS, Wav

SR = 16000
FULL = 32768.0


def _wav(x: np.ndarray) -> Wav:
    samples = np.clip(np.round(x * FULL), -32768, 32767).astype(np.int16)
    return Wav(samples=array("h", samples.tobytes()), sample_rate=SR, full_scale=FULL)


def _tone(freq: float, seconds: float, amp: float) -> np.ndarray:
    t = np.arange(int(SR * seconds)) / SR
    return amp * np.sin(2 * np.pi * freq * t)


def _noise(seconds: float, dbfs: float, seed: int = 0) -> np.ndarray:
    rng = np.random.default_rng(seed)
    return rng.normal(0, 10 ** (dbfs / 20), int(SR * seconds))


def _noise_then_tone(freq: float = 300, floor_dbfs: float = -60) -> np.ndarray:
    """2 s of noise, then 2 s of a loud tone over the same noise."""
    x = _noise(4, floor_dbfs)
    x[2 * SR:] += _tone(freq, 2, 0.3)
    return x


# =========
# SELECTION
# =========
def test_default_set_excludes_vad():
    for name in ("vad_speech_ratio", "vad_start_gap_s", "vad_end_gap_s"):
        assert name in FEATURES
        assert name not in DEFAULT_FEATURES
    assert list(compute(_wav(_noise_then_tone()))) == DEFAULT_FEATURES


def test_only_requested_features():
    f = compute(_wav(_noise_then_tone()), ["noise_floor_dbfs", "level_snr_db"])
    assert list(f) == ["noise_floor_dbfs", "level_snr_db"]


def test_unknown_feature():
    with pytest.raises(ValueError, match="unknown feature"):
        compute(_wav(_noise_then_tone()), ["loudness"])


def test_settings_change_the_result():
    x = _wav(_noise_then_tone())
    default = compute(x, ["noise_floor_dbfs"])["noise_floor_dbfs"]
    upper = compute(x, ["noise_floor_dbfs"], Settings(noise_percentile=75))["noise_floor_dbfs"]
    assert upper > default + 20  # the 75th percentile is in the tone half


# =====
# LEVEL
# =====
def test_noise_floor_and_level_snr():
    f = compute(_wav(_noise_then_tone()))
    assert f["noise_floor_dbfs"] == pytest.approx(-60, abs=1.5)
    assert f["speech_level_dbfs"] == pytest.approx(20 * np.log10(0.3 / np.sqrt(2)), abs=1.0)
    assert f["level_snr_db"] == pytest.approx(f["speech_level_dbfs"] - f["noise_floor_dbfs"])
    assert f["relative_active_ratio"] == pytest.approx(0.5, abs=0.02)


def test_digital_silence():
    f = compute(_wav(np.zeros(SR)))
    assert f["noise_floor_dbfs"] == SILENCE_DBFS
    assert f["level_snr_db"] == 0
    assert f["hf_ratio"] is None  # no frame stands out from the floor
    assert f["wada_snr_db"] is None
    assert f["clipped_ratio"] == 0


def test_too_short_for_a_frame():
    f = compute(_wav(np.zeros(100)))
    assert f["noise_floor_dbfs"] is None and f["level_snr_db"] is None


# ========
# SPECTRUM
# ========
def test_hf_ratio_and_rolloff_follow_frequency():
    low = compute(_wav(_noise_then_tone(500, -80)))
    high = compute(_wav(_noise_then_tone(6000, -80)))
    assert low["hf_ratio"] < 0.01 and high["hf_ratio"] > 0.9
    assert low["rolloff_hz"] == pytest.approx(500, abs=50)
    assert high["rolloff_hz"] == pytest.approx(6000, abs=50)


def test_hf_cutoff_setting():
    x = _wav(_noise_then_tone(6000, -80))
    assert compute(x, ["hf_ratio"], Settings(hf_cutoff_hz=7000))["hf_ratio"] < 0.01


def test_flatness_noise_vs_tone():
    quiet = _noise(2, -90, seed=1)
    noisy = quiet.copy()
    noisy[SR:] += _noise(1, -20, seed=2)
    tonal = quiet.copy()
    tonal[SR:] += _tone(1000, 1, 0.3)
    assert compute(_wav(noisy), ["flatness"])["flatness"] > 0.3
    assert compute(_wav(tonal), ["flatness"])["flatness"] < 0.01


# ========
# CLIPPING
# ========
def test_clipped_ratio():
    assert 0.5 < compute(_wav(_tone(200, 1, 2.0)), ["clipped_ratio"])["clipped_ratio"] < 0.8
    assert compute(_wav(_tone(200, 1, 0.5)), ["clipped_ratio"])["clipped_ratio"] == 0


# =====
# EDGES
# =====
def test_edge_levels_find_sound_at_the_end_only():
    f = compute(_wav(_noise_then_tone()), ["edge_start_db", "edge_end_db", "edge_max_db"])
    assert f["edge_start_db"] < 5           # the clip starts with background noise
    assert f["edge_end_db"] > 40            # and ends in the middle of the tone
    assert f["edge_max_db"] == f["edge_end_db"]


def test_edge_window_setting():
    x = _noise(4, -60)
    x[int(0.3 * SR):int(0.5 * SR)] += _tone(300, 0.2, 0.3)   # sound from 0.3 s to 0.5 s
    assert compute(_wav(x), ["edge_start_db"], Settings(edge_ms=200))["edge_start_db"] < 5
    assert compute(_wav(x), ["edge_start_db"], Settings(edge_ms=600))["edge_start_db"] > 40
