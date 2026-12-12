"""How many people are speaking in a clip: pyannote speaker diarization and overlap detection.

Optional, for analysis only (not used by the bot or the worker). Needs pyannote.audio 3.x from
the analysis extra and a Hugging Face token with access to the gated models
pyannote/speaker-diarization-3.1 and pyannote/segmentation-3.0 (HF_TOKEN, or a token saved by
`huggingface-cli login`). pyannote is imported only when a feature is computed. Runs on the Apple
GPU (MPS) or CUDA when there is one, else on the CPU.

Features of one clip (speech_features):
- spk_count: speakers found by diarization; spk_count_1s: those with at least 1 s of speech.
- spk_dominant_share: the main speaker's share of all speech time (1 = one speaker only).
- spk_second_s: speech seconds of the second speaker (0 if there is none).
- spk_overlap_s, spk_overlap_ratio: overlapped speech (two or more people at once) from the
  overlapped-speech-detection pipeline on segmentation-3.0, in seconds and as a share of speech.
"""

from functools import lru_cache
from pathlib import Path

import numpy as np

from src.audio.levels import read_wav

DIARIZATION = "pyannote/speaker-diarization-3.1"
SEGMENTATION = "pyannote/segmentation-3.0"
FEATURE_NAMES = ["spk_count", "spk_count_1s", "spk_dominant_share", "spk_second_s",
                 "spk_overlap_s", "spk_overlap_ratio"]


# ======
# MODELS
# ======
def _device():
    import torch

    if torch.backends.mps.is_available():
        return torch.device("mps")
    if torch.cuda.is_available():
        return torch.device("cuda")
    return torch.device("cpu")


@lru_cache(maxsize=1)
def _pipelines():
    """(diarization, overlap detection), loaded once."""
    try:
        import torch
        from pyannote.audio import Model, Pipeline
        from pyannote.audio.core.task import Problem, Resolution, Specifications
        from pyannote.audio.pipelines import OverlappedSpeechDetection
    except ImportError as exc:
        raise RuntimeError("pyannote.audio 3.x is not installed: uv sync --extra analysis") from exc
    # torch >= 2.6 loads checkpoints with weights_only=True; pyannote 3.x checkpoints also hold
    # these classes. Allow exactly them rather than turning the safe loader off.
    torch.serialization.add_safe_globals([torch.torch_version.TorchVersion, Specifications, Problem, Resolution])
    device = _device()
    diarization = Pipeline.from_pretrained(DIARIZATION)
    if diarization is None:
        raise RuntimeError(f"could not load {DIARIZATION}: accept its conditions on Hugging Face and log in")
    overlap = OverlappedSpeechDetection(segmentation=Model.from_pretrained(SEGMENTATION))
    overlap.instantiate({"min_duration_on": 0.0, "min_duration_off": 0.0})
    return diarization.to(device), overlap.to(device)


# ========
# FEATURES
# ========
def summarise(turns: dict[str, float], overlap_s: float) -> dict[str, float]:
    """Features from speech seconds per speaker and overlapped seconds (pure, for tests)."""
    times = sorted(turns.values(), reverse=True)
    total = sum(times)
    return {
        "spk_count": float(len(times)),
        "spk_count_1s": float(sum(t >= 1.0 for t in times)),
        "spk_dominant_share": times[0] / total if total else 0.0,
        "spk_second_s": times[1] if len(times) > 1 else 0.0,
        "spk_overlap_s": overlap_s,
        "spk_overlap_ratio": overlap_s / total if total else 0.0,
    }


def speech_features(path: Path) -> dict[str, float]:
    import torch

    wav = read_wav(path)
    audio = {"waveform": torch.from_numpy(np.asarray(wav.samples, dtype=np.float32) / wav.full_scale)[None],
             "sample_rate": wav.sample_rate}
    diarization, overlap = _pipelines()
    annotation = diarization(audio)
    turns = {label: annotation.label_duration(label) for label in annotation.labels()}
    overlap_s = overlap(audio).get_timeline().support().duration()
    return summarise(turns, float(overlap_s))
