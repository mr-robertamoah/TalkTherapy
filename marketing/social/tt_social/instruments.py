"""Synthesised instrument voices for the background music (numpy only, no samples).

Every function returns a mono float array at `SR`; `music.py` places, pans and mixes them.
"""
from functools import lru_cache

import numpy as np

SR = 44100


def hz(midi):
    return 440.0 * 2 ** ((midi - 69) / 12)


def times(length):
    return np.arange(int(length * SR)) / SR


def env(n, attack, release):
    """Sine-squared attack and cosine-squared release over `n` samples."""
    e = np.ones(n)
    a, r = min(n, int(attack * SR)), min(n, int(release * SR))
    if a:
        e[:a] = np.sin(np.linspace(0, np.pi / 2, a)) ** 2
    if r:
        e[n - r:] *= np.cos(np.linspace(0, np.pi / 2, r)) ** 2
    return e


def band(x, lo, hi, soft=1.4):
    """Band-pass `x` in the frequency domain with smooth (octave-ish) edges."""
    spec = np.fft.rfft(x)
    f = np.fft.rfftfreq(len(x), 1 / SR) + 1e-9
    mask = np.ones_like(f)
    if lo:
        mask /= 1 + (lo / f) ** (2 * soft)
    if hi:
        mask /= 1 + (f / hi) ** (2 * soft)
    return np.fft.irfft(spec * mask, len(x))


# -- tonal voices ------------------------------------------------------------------------------

def pad(f, length, detune_cents, rng, bright=0.18):
    """Three detuned sines with a touch of octave: the warm_pads chord voice."""
    t = times(length)
    sig = np.zeros_like(t)
    for c in (-detune_cents, 0, detune_cents):
        ff = f * 2 ** (c / 1200)
        ph = rng.uniform(0, 2 * np.pi)
        sig += np.sin(2 * np.pi * ff * t + ph) + bright * np.sin(4 * np.pi * ff * t + ph)
    return sig / 3


def sine_bass(f, length):
    return np.sin(2 * np.pi * f * times(length))


def sine_pluck(f, length=1.8):
    """A soft sine pluck with a quickly fading second and third harmonic."""
    t = times(length)
    tone = (np.sin(2 * np.pi * f * t) + 0.3 * np.sin(4 * np.pi * f * t) * np.exp(-t * 6)
            + 0.08 * np.sin(6 * np.pi * f * t) * np.exp(-t * 10))
    return tone * np.exp(-t * 3.2) * env(len(t), 0.006, 0.2)


def felt_piano(f, length=3.0):
    """Felt-piano-like: soft attack, upper partials die fast, slight string stretch."""
    t = times(length)
    sig = np.zeros_like(t)
    for k in range(1, 8):
        stretch = 1 + 0.0004 * k * k
        sig += np.sin(2 * np.pi * f * k * stretch * t) * np.exp(-t * (0.8 + 0.6 * k ** 1.3)) / k ** 1.7
    thump = band(np.random.default_rng(int(f)).standard_normal(len(t)), 80, 400) * np.exp(-t * 60) * 0.15
    return (sig + thump) * env(len(t), 0.008, 0.35)


def e_piano(f, length=2.5, warmth=1.0):
    """Electric-piano-like FM tone: a bell-ish attack that mellows into a sine."""
    t = times(length)
    index = (1.1 / warmth) * np.exp(-t * 2.6) + 0.15
    tone = np.sin(2 * np.pi * f * t + index * np.sin(2 * np.pi * f * t))
    tine = 0.05 * np.sin(2 * np.pi * f * 7 * t) * np.exp(-t * 22)
    return (tone + tine) * np.exp(-t * 0.9) * env(len(t), 0.004, 0.3)


def marimba(f, length=1.2):
    t = times(length)
    tone = (np.sin(2 * np.pi * f * t) * np.exp(-t * 4.5)
            + 0.22 * np.sin(2 * np.pi * f * 3.93 * t) * np.exp(-t * 15)
            + 0.06 * np.sin(2 * np.pi * f * 9.8 * t) * np.exp(-t * 35))
    return tone * env(len(t), 0.002, 0.15)


def bell(f, length=4.5):
    """Soft mallet bell: inharmonic partials, long gentle decay."""
    t = times(length)
    parts = [(1.0, 1.0, 0.7), (2.0, 0.3, 1.3), (2.76, 0.18, 2.0), (5.4, 0.05, 3.5), (8.93, 0.02, 5.5)]
    sig = sum(a * np.sin(2 * np.pi * f * r * t) * np.exp(-t * d) for r, a, d in parts)
    return sig * env(len(t), 0.004, 0.6)


def synth_bass(f, length, pluck=6.0):
    """Plucky warm bass: a few saw harmonics whose brightness decays quickly."""
    t = times(length)
    sig = sum(np.sin(2 * np.pi * f * k * t) * np.exp(-t * pluck * (k - 1)) / k for k in range(1, 7))
    return sig * np.exp(-t * 1.5) * env(len(t), 0.004, 0.08)


@lru_cache(maxsize=256)
def _ks(midi, length, bright, decay, seed):
    n_total = int(length * SR)
    period = max(2, int(round(SR / hz(midi))))
    rng = np.random.default_rng(seed + midi)
    burst = rng.uniform(-1, 1, period)
    for _ in range(int((1 - bright) * 6)):          # a softer pluck: smooth the excitation
        burst = 0.5 * (burst + np.roll(burst, 1))
    blocks, prev_last, have = [burst], 0.0, period
    while have < n_total:                            # y[n] = decay * (y[n-P] + y[n-P-1]) / 2
        prev = blocks[-1]
        shifted = np.concatenate(([prev_last], prev[:-1]))
        prev_last = prev[-1]
        blocks.append(decay * 0.5 * (prev + shifted))
        have += period
    sig = np.concatenate(blocks)[:n_total]
    return sig * env(n_total, 0.002, 0.12)


def guitar(midi, length=2.5, bright=0.5, decay=0.996, seed=0):
    """Karplus-Strong plucked string. Cached per pitch, so repeated notes cost nothing."""
    return _ks(int(midi), round(length, 2), round(bright, 2), decay, seed).copy()


# -- percussion --------------------------------------------------------------------------------

def kick(length=0.4, punch=1.0):
    t = times(length)
    freq = 46 + 80 * punch * np.exp(-t * 30)
    phase = 2 * np.pi * np.cumsum(freq) / SR
    return np.sin(phase) * np.exp(-t * 9) * env(len(t), 0.001, 0.05)


def noise_hit(rng, length, lo, hi, decay, attack=0.001):
    t = times(length)
    return band(rng.standard_normal(len(t)), lo, hi) * np.exp(-t * decay) * env(len(t), attack, 0.02)


def clap(rng):
    out = np.zeros(int(0.3 * SR))
    for i, d in enumerate((0, 0.011, 0.022)):           # three quick hands, then a short tail
        hit = noise_hit(rng, 0.3 - d, 900, 5000, 60 if i < 2 else 18)
        s = int(d * SR)
        out[s:s + len(hit)] += hit * (0.6 if i < 2 else 1.0)
    return out


def shaker(rng):
    return noise_hit(rng, 0.09, 5000, 13000, 45, attack=0.012)


def hat(rng, open_=False):
    return noise_hit(rng, 0.25 if open_ else 0.07, 7000, 15000, 12 if open_ else 60)


def brush(rng):
    """Brushed snare: a soft swish rather than a crack."""
    return noise_hit(rng, 0.3, 1200, 7000, 11, attack=0.018)
