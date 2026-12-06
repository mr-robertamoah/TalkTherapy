"""Calm, warm background music generated in numpy (royalty-free by construction).

Soft detuned pads on a slow four-chord loop (Cmaj7 - Am7 - Fmaj7 - G6, two bars each),
a quiet sine bass, and gentle plucked arpeggios once the first phrase has settled. No drums.
A short convolution reverb adds space; the whole track fades in and out and sits low.
"""
import wave

import numpy as np

SR = 44100
PROGRESSION = [            # MIDI notes, voiced close and low so the pad stays warm
    [48, 55, 59, 64],      # Cmaj7
    [45, 52, 55, 60],      # Am7
    [41, 48, 52, 57],      # Fmaj7
    [43, 50, 52, 59],      # G6
]
ARP = [0, 2, 1, 3, 2, 1, 3, 2]  # chord-tone order for the plucks, one per beat


def hz(midi):
    return 440.0 * 2 ** ((midi - 69) / 12)


def _env(n, attack, release):
    e = np.ones(n)
    a, r = min(n, int(attack * SR)), min(n, int(release * SR))
    if a:
        e[:a] = np.sin(np.linspace(0, np.pi / 2, a)) ** 2
    if r:
        e[n - r:] *= np.cos(np.linspace(0, np.pi / 2, r)) ** 2
    return e


def _pad_note(f, length, detune_cents, rng):
    t = np.arange(int(length * SR)) / SR
    sig = np.zeros_like(t)
    for c in (-detune_cents, 0, detune_cents):
        ff = f * 2 ** (c / 1200)
        ph = rng.uniform(0, 2 * np.pi)
        sig += np.sin(2 * np.pi * ff * t + ph) + 0.18 * np.sin(4 * np.pi * ff * t + ph)
    return sig / 3


def _pluck(f, length=1.8):
    t = np.arange(int(length * SR)) / SR
    tone = (np.sin(2 * np.pi * f * t) + 0.3 * np.sin(4 * np.pi * f * t) * np.exp(-t * 6)
            + 0.08 * np.sin(6 * np.pi * f * t) * np.exp(-t * 10))
    return tone * np.exp(-t * 3.2) * _env(len(t), 0.006, 0.2)


def _reverb(x, seconds, seed):
    rng = np.random.default_rng(seed)
    n = int(seconds * SR)
    ir = rng.standard_normal(n) * np.exp(-np.arange(n) / (SR * seconds / 5))
    ir = np.convolve(ir, np.ones(24) / 24, mode='same')   # darken: no hiss
    ir /= np.sqrt(np.sum(ir ** 2))
    size = 1 << int(np.ceil(np.log2(len(x) + n)))
    wet = np.fft.irfft(np.fft.rfft(x, size) * np.fft.rfft(ir, size), size)[:len(x)]
    return wet


def compose(path, duration, bpm=76, volume=0.85, seed=7, fade_in=2.5, fade_out=3.0):
    """Write a stereo 16-bit WAV of `duration` seconds to `path`."""
    rng = np.random.default_rng(seed)
    n = int(duration * SR) + 1
    beat = 60 / bpm
    seg = 8 * beat                      # two bars of 4/4 per chord
    out = np.zeros((2, n))

    def add(ch, sig, at):
        s = int(at * SR)
        if s >= n:
            return
        e = min(n, s + len(sig))
        out[ch, s:e] += sig[:e - s]

    i, at = 0, 0.0
    while at < duration:
        chord = PROGRESSION[i % len(PROGRESSION)]
        length = seg + 1.6               # overlap into the next chord, released slowly
        for ch in (0, 1):
            for m in chord:
                note = _pad_note(hz(m), length, 5 + 2 * ch, rng) * _env(int(length * SR), 1.4, 1.8)
                add(ch, note * 0.055, at)
            bass = np.sin(2 * np.pi * hz(chord[0] - 12) * np.arange(int(length * SR)) / SR)
            add(ch, bass * _env(len(bass), 0.6, 1.8) * 0.07, at)
        if i >= 1:                       # plucks enter after the first chord
            for b in range(8):
                m = chord[ARP[b]] + 12
                ch = b % 2               # alternate sides, very slightly
                p = _pluck(hz(m)) * (0.05 if b % 4 == 0 else 0.038)
                add(ch, p, at + b * beat)
                add(1 - ch, p * 0.6, at + b * beat + 0.012)
        i += 1
        at += seg

    # gentle slow swell so the pad breathes
    t = np.arange(n) / SR
    out *= 1 + 0.08 * np.sin(2 * np.pi * 0.11 * t)
    for ch in (0, 1):
        out[ch] = 0.78 * out[ch] + 0.32 * _reverb(out[ch], 2.4, seed + ch)

    fade = np.minimum(1, np.minimum(t / fade_in, np.maximum(0, duration - t) / fade_out))
    out *= np.sin(fade * np.pi / 2) ** 2
    out = np.tanh(out / max(1e-9, np.abs(out).max()) * 1.1) / np.tanh(1.1) * volume
    pcm = (out.T * 32767).astype(np.int16)
    with wave.open(str(path), 'wb') as w:
        w.setnchannels(2)
        w.setsampwidth(2)
        w.setframerate(SR)
        w.writeframes(pcm.tobytes())
