"""Speaker features (src/audio/speakers.py): the summary is pure; the models need pyannote."""

import subprocess
import sys

import pytest

from src.audio.speakers import FEATURE_NAMES, summarise


def test_one_speaker():
    f = summarise({"A": 12.0}, 0.0)
    assert set(f) == set(FEATURE_NAMES)
    assert f["spk_count"] == 1 and f["spk_dominant_share"] == 1 and f["spk_second_s"] == 0


def test_two_speakers_with_overlap():
    f = summarise({"A": 6.0, "B": 3.0, "C": 0.5}, 1.5)
    assert f["spk_count"] == 3 and f["spk_count_1s"] == 2
    assert f["spk_dominant_share"] == pytest.approx(6 / 9.5)
    assert f["spk_second_s"] == 3.0
    assert f["spk_overlap_ratio"] == pytest.approx(1.5 / 9.5)


def test_no_speech():
    f = summarise({}, 0.0)
    assert f["spk_count"] == 0 and f["spk_dominant_share"] == 0 and f["spk_overlap_ratio"] == 0


def test_importing_the_module_does_not_load_pyannote():
    code = "import sys, src.audio.speakers; print('pyannote.audio' in sys.modules)"
    out = subprocess.run([sys.executable, "-c", code], capture_output=True, text=True, check=True)
    assert out.stdout.strip() == "False"
