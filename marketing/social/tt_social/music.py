"""Background music generated in numpy (royalty-free by construction: no samples, no downloads).

Several styles, each with its own instruments, key, chords, tempo and rhythm (see `STYLES`).
Warm styles suit most posts; the bright ones suit walkthroughs and journeys. A post picks one
with `music: {style: <name>}`; without one, `choose_style()` rotates through the warm styles by
the post's number so consecutive posts sound different.

Every track is mastered the same way: a gentle RMS compressor, gain to a loudness target
(`loudness`, in LUFS, measured the BS.1770 way) and a lookahead peak limiter that keeps the true
peak at about -1 dBFS in the finished MP4, then the fades.
"""
import re
import wave
import zlib

import numpy as np

from . import instruments as ins
from .instruments import SR, hz

DEFAULT_SEED = 7                 # seed 7 plays each style's signature tune (variant 0)
WARM = ['warm_pads', 'gentle_keys', 'soft_guitar', 'lofi_warm', 'ambient_bells']
BRIGHT = ['bright_walkthrough', 'uplift_pop']


class Track:
    """A stereo buffer with a tempo, and helpers to place sounds on it."""

    def __init__(self, duration, bpm, seed):
        self.duration, self.bpm, self.beat = duration, bpm, 60 / bpm
        self.n = int(duration * SR) + 1
        self.out = np.zeros((2, self.n))
        self.rng = np.random.default_rng(seed)
        self.seed = seed

    def add(self, sig, at, pan=0.0, gain=1.0):
        """Mix `sig` in at `at` seconds; pan -1 (left) to 1 (right), equal power."""
        s = int(round(at * SR))
        if s >= self.n or s + len(sig) <= 0:
            return
        if s < 0:
            sig, s = sig[-s:], 0
        e = min(self.n, s + len(sig))
        a = (pan + 1) * np.pi / 4
        self.out[0, s:e] += sig[:e - s] * gain * np.cos(a) * np.sqrt(2)
        self.out[1, s:e] += sig[:e - s] * gain * np.sin(a) * np.sqrt(2)

    def wide(self, sig, at, gain, pan=0.0, delay=0.012, echo=0.6):
        """Place a sound and a quieter, slightly late copy on the other side (a little width)."""
        self.add(sig, at, pan, gain)
        self.add(sig, at + delay, -pan if pan else 0.6, gain * echo)

    def chords(self, progression, bars):
        """(index, chord, start in seconds) for each chord until the end, `bars` bars of 4/4 each."""
        i, at = 0, 0.0
        while at < self.duration:
            yield i, progression[i % len(progression)], at
            i += 1
            at += bars * 4 * self.beat

    def jitter(self, ms=6):
        return self.rng.uniform(-ms, ms) / 1000

    def space(self, seconds, wet, dry=1.0):
        for ch in (0, 1):
            self.out[ch] = dry * self.out[ch] + wet * _reverb(self.out[ch], seconds, self.seed + ch)


def _reverb(x, seconds, seed):
    rng = np.random.default_rng(seed)
    n = int(seconds * SR)
    ir = rng.standard_normal(n) * np.exp(-np.arange(n) / (SR * seconds / 5))
    ir = np.convolve(ir, np.ones(24) / 24, mode='same')   # darken: no hiss
    ir /= np.sqrt(np.sum(ir ** 2))
    size = 1 << int(np.ceil(np.log2(len(x) + n)))
    return np.fft.irfft(np.fft.rfft(x, size) * np.fft.rfft(ir, size), size)[:len(x)]


def _variant(seed, options):
    return options[(seed - DEFAULT_SEED) % len(options)]


def _melody(rng, progression, scale, lo, hi, rhythms, beats_per_chord, rest=0.15):
    """One pass of a melody over `progression`: (beat, midi, length in beats).

    Strong beats land on chord tones near the previous note; weak beats step along the scale.
    """
    pool = [m for m in range(lo, hi + 1) if m % 12 in scale]
    cur = pool[len(pool) // 2]
    notes = []
    for ci, chord in enumerate(progression):
        tones = {m % 12 for m in chord}
        bar_rhythm = rhythms[rng.integers(len(rhythms))]
        for off, dur in bar_rhythm:
            if notes and rng.random() < rest:
                continue
            if off % 2 == 0:
                near = sorted((m for m in pool if m % 12 in tones), key=lambda m: abs(m - cur))
                cur = near[rng.integers(min(2, len(near)))]
            else:
                i = pool.index(cur) + int(rng.choice([-2, -1, -1, 1, 1, 2]))
                cur = pool[min(len(pool) - 1, max(0, i))]
            notes.append((ci * beats_per_chord + off, cur, dur))
    return notes


def _vary(rng, notes, scale_pool, amount=0.25):
    """A repeat of a phrase with about `amount` of its notes nudged a scale step."""
    out = []
    for b, m, d in notes:
        if rng.random() < amount and m in scale_pool:
            i = scale_pool.index(m) + int(rng.choice([-1, 1]))
            m = scale_pool[min(len(scale_pool) - 1, max(0, i))]
        out.append((b, m, d))
    return out


def _play_melody(tr, progression, bars, scale, lo, hi, rhythms, voice, gain, pan=0.0, start_cycle=0,
                 rest=0.15, swing=None):
    """Write the melody once, then repeat it every pass of the progression with small changes."""
    beats_per_chord = 4 * bars
    phrase = _melody(tr.rng, progression, scale, lo, hi, rhythms, beats_per_chord, rest)
    pool = [m for m in range(lo, hi + 1) if m % 12 in scale]
    cycle_len = len(progression) * beats_per_chord * tr.beat
    cycle = start_cycle
    while cycle * cycle_len < tr.duration:
        notes = phrase if cycle == start_cycle else _vary(tr.rng, phrase, pool)
        for b, m, d in notes:
            if swing and b % 1 == 0.5:
                b = int(b) + swing
            tr.add(voice(m, d * tr.beat), cycle * cycle_len + b * tr.beat + tr.jitter(4), pan,
                   gain * tr.rng.uniform(0.85, 1.0))
        cycle += 1


def _scale(tonic, minor=False):
    steps = [0, 2, 3, 5, 7, 8, 10] if minor else [0, 2, 4, 5, 7, 9, 11]
    return {(tonic + s) % 12 for s in steps}


def _penta(tonic):
    return {(tonic + s) % 12 for s in (0, 2, 4, 7, 9)}


# -- warm styles -------------------------------------------------------------------------------

def warm_pads(tr):
    """The intro's track: soft detuned pads, sine bass, gentle sine plucks. No drums."""
    progression = _variant(tr.seed, [
        [[48, 55, 59, 64], [45, 52, 55, 60], [41, 48, 52, 57], [43, 50, 52, 59]],   # Cmaj7 Am7 Fmaj7 G6
        [[48, 55, 59, 64], [40, 47, 50, 55], [41, 48, 52, 57], [50, 53, 57, 60]],   # Cmaj7 Em7 Fmaj7 Dm7
        [[45, 52, 55, 60], [41, 48, 52, 57], [48, 55, 59, 64], [43, 50, 52, 59]],   # Am7 Fmaj7 Cmaj7 G6
    ])
    arp = _variant(tr.seed, [[0, 2, 1, 3, 2, 1, 3, 2], [0, 1, 2, 3, 2, 1, 2, 3], [3, 2, 0, 1, 2, 3, 1, 2]])
    rng = tr.rng
    for i, chord, at in tr.chords(progression, 2):
        length = 8 * tr.beat + 1.6           # overlap into the next chord, released slowly
        for ch in (0, 1):
            pan = -1 if ch == 0 else 1
            for m in chord:
                note = ins.pad(hz(m), length, 5 + 2 * ch, rng) * ins.env(int(length * SR), 1.4, 1.8)
                tr.add(note, at, pan, 0.055 / np.sqrt(2))
            bass = ins.sine_bass(hz(chord[0] - 12), length)
            tr.add(bass * ins.env(len(bass), 0.6, 1.8), at, pan, 0.07 / np.sqrt(2))
        if i >= 1:                           # plucks enter after the first chord
            for b in range(8):
                p = ins.sine_pluck(hz(chord[arp[b]] + 12)) * (0.05 if b % 4 == 0 else 0.038)
                side = -1 if b % 2 == 0 else 1
                tr.add(p, at + b * tr.beat, side, 1 / np.sqrt(2))
                tr.add(p, at + b * tr.beat + 0.012, -side, 0.6 / np.sqrt(2))
    t = np.arange(tr.n) / SR
    tr.out *= 1 + 0.08 * np.sin(2 * np.pi * 0.11 * t)     # a slow swell so the pad breathes
    tr.space(2.4, 0.32, 0.78)


def gentle_keys(tr):
    """Felt piano: slow rolled chords with a soft left hand, a simple melody, a faint pad."""
    progression = _variant(tr.seed, [                     # (left-hand root, right-hand voicing)
        [(41, [57, 60, 64, 67]), (38, [53, 57, 60, 64]), (46, [53, 57, 58, 62]), (48, [53, 55, 58, 62])],
        [(46, [53, 57, 58, 62]), (45, [55, 60, 64, 67]), (43, [53, 58, 62, 65]), (48, [53, 55, 58, 62])],
        [(38, [53, 57, 60, 64]), (46, [53, 57, 58, 62]), (41, [57, 60, 64, 67]), (48, [53, 55, 58, 62])],
    ])   # F major: Fmaj9 Dm9 Bbmaj7 C9sus4 / Bbmaj7 Am7 Gm7 C9sus4 / Dm9 Bbmaj7 Fmaj9 C9sus4
    bar = 4 * tr.beat
    for i, (root, upper), at in tr.chords(progression, 1):
        tr.add(ins.felt_piano(hz(root), bar + 1.0), at + tr.jitter(), -0.15, 0.55)
        tr.add(ins.felt_piano(hz(root + 7), bar), at + 2 * tr.beat + tr.jitter(), -0.15, 0.3)
        for k, m in enumerate(upper):        # a slow roll upwards
            tr.add(ins.felt_piano(hz(m), bar + 1.0), at + 0.025 * k + tr.jitter(3), 0.1 + 0.08 * k, 0.26)
        for m in upper[1:3]:                  # a quiet repeat on beat three
            tr.add(ins.felt_piano(hz(m), 2 * tr.beat), at + 2 * tr.beat + tr.jitter(), 0.2, 0.12)
        length = bar + 1.2
        for m in (root + 12, upper[0], upper[2]):
            note = ins.pad(hz(m), length, 6, tr.rng, bright=0.05) * ins.env(int(length * SR), 1.2, 1.2)
            tr.add(note, at, 0, 0.035)
    chords = [[r] + u for r, u in progression]
    _play_melody(tr, chords, 1, _scale(5), 67, 81,
                 [[(0, 2), (2, 1), (3, 1)], [(0, 1.5), (1.5, 0.5), (2, 2)], [(0, 3), (3, 1)],
                  [(1, 1), (2, 2)], [(0, 1), (1, 1), (2, 2)]],
                 lambda m, d: ins.felt_piano(hz(m), max(2.0, d + 1.0)), 0.42, 0.25, start_cycle=0, rest=0.2)
    tr.space(2.8, 0.36)


def soft_guitar(tr):
    """Fingerpicked Karplus-Strong guitar arpeggios, a soft bass, a high melody later on."""
    progression = _variant(tr.seed, [
        [[43, 47, 50, 55, 59, 67], [40, 47, 50, 55, 59, 64], [48, 52, 55, 62, 64], [50, 57, 62, 66]],
        [[40, 47, 50, 55, 59, 64], [48, 52, 55, 62, 64], [43, 47, 50, 55, 59, 67], [50, 57, 62, 66]],
        [[48, 52, 55, 62, 64], [43, 47, 50, 55, 59, 67], [45, 52, 55, 60, 64], [50, 57, 62, 67]],
    ])   # G major: G Em7 Cadd9 D / Em7 Cadd9 G D / Cadd9 G Am7 Dsus4
    pattern = _variant(tr.seed, [[0, 3, 2, 4, 1, 4, 3, 2], [0, 2, 3, 4, 1, 3, 4, 2], [0, 4, 2, 3, 1, 4, 2, 3]])
    half = tr.beat / 2
    for i, chord, at in tr.chords(progression, 1):
        for k, idx in enumerate(pattern):
            m = chord[idx % len(chord)]
            vel = (0.5 if k in (0, 4) else 0.36) * tr.rng.uniform(0.85, 1.05)
            tr.wide(ins.guitar(m, 3.0, bright=0.4, decay=0.997, seed=tr.seed), at + k * half + tr.jitter(),
                    vel, pan=-0.25, echo=0.45)
        bass = ins.sine_bass(hz(chord[0] - 12), 4 * tr.beat + 0.5)
        tr.add(bass * ins.env(len(bass), 0.05, 0.8) * np.exp(-np.arange(len(bass)) / SR * 0.6), at, 0, 0.16)
        length = 4 * tr.beat + 1.0
        for m in chord[1:4]:
            note = ins.pad(hz(m), length, 4, tr.rng, bright=0.04) * ins.env(int(length * SR), 1.0, 1.0)
            tr.add(note, at, 0.1, 0.02)
    _play_melody(tr, progression, 1, _penta(7), 67, 83,
                 [[(0, 2), (2, 2)], [(0, 1), (1, 1), (2, 2)], [(0, 3), (3, 1)], [(2, 2)]],
                 lambda m, d: ins.guitar(m, 3.0, bright=0.55, decay=0.997, seed=tr.seed + 1),
                 0.42, 0.3, start_cycle=1, rest=0.25)
    tr.space(1.8, 0.28)


def lofi_warm(tr):
    """Mellow electric piano, sub bass, brushed swung beat, vinyl crackle and wow, rolled-off top."""
    progression = _variant(tr.seed, [
        [(39, [55, 58, 62, 65]), (38, [53, 57, 60, 62]), (36, [51, 55, 58, 62]), (41, [51, 57, 60, 62])],
        [(43, [53, 57, 58, 62]), (36, [51, 55, 58, 62]), (39, [55, 58, 62, 65]), (41, [51, 57, 60, 62])],
        [(46, [57, 60, 62, 65]), (43, [53, 58, 62, 65]), (39, [55, 58, 62, 65]), (41, [51, 57, 60, 62])],
    ])   # Bb major: Ebmaj9 Dm7 Cm9 F13 / Gm9 Cm9 Ebmaj9 F13 / Bbmaj9 Gm7 Ebmaj9 F13
    swing = 0.62                              # the off-beat eighth lands late
    hits = [ins.brush(tr.rng) for _ in range(3)]
    shakers = [ins.shaker(tr.rng) for _ in range(4)]
    bar = 4 * tr.beat
    for i, (root, upper), at in tr.chords(progression, 1):
        for b, g in ((0, 0.34), (1 + swing, 0.2), (3, 0.14)):       # chord comping
            for m in upper:
                tr.add(ins.e_piano(hz(m), 2.6 if b == 0 else 1.4, warmth=1.8), at + b * tr.beat + tr.jitter(5),
                       0.05 * (m - 58), g)
        for b, m, d in ((0, root, 1.6), (2 + swing, root + 7, 0.9), (3 + swing, root + 12, 0.4)):
            note = ins.sine_bass(hz(m), d * tr.beat)
            tr.add(note * ins.env(len(note), 0.02, 0.12), at + b * tr.beat, 0, 0.3)
        if i == 0:
            continue                          # the beat comes in on the second bar
        for b in (0, 2 + swing):
            tr.add(ins.band(ins.kick(0.4, 0.6), 30, 2500), at + b * tr.beat, 0, 0.55)
        for b in (1, 3):
            tr.add(hits[tr.rng.integers(3)], at + b * tr.beat + tr.jitter(4), 0.1, 0.22)
        for k in range(8):
            b = k // 2 + (swing if k % 2 else 0)
            tr.add(shakers[tr.rng.integers(4)], at + b * tr.beat + tr.jitter(5), 0.3, 0.05 if k % 2 else 0.08)
    chords = [[r] + u for r, u in progression]
    _play_melody(tr, chords, 1, _penta(10), 65, 79,
                 [[(0, 1.5), (2, 1), (3, 1)], [(0.5, 1), (1.5, 1.5)], [(0, 2), (2.5, 1)], [(1, 1), (2, 2)]],
                 lambda m, d: ins.e_piano(hz(m), max(1.5, d * tr.beat + 0.6), warmth=2.2),
                 0.3, 0.3, start_cycle=1, rest=0.25, swing=swing)
    tr.space(1.4, 0.22)
    # wow: a slow, tiny wobble in pitch, like a record
    t = np.arange(tr.n) / SR
    warped = t + 0.0011 * np.sin(2 * np.pi * 0.45 * t)
    tr.out = np.stack([np.interp(warped, t, ch) for ch in tr.out])
    tr.out = np.stack([ins.band(ch, 35, 5200, soft=1.0) for ch in tr.out])
    # vinyl: soft hiss and sparse crackle, kept well under the music
    hiss = ins.band(tr.rng.standard_normal(tr.n), 2500, 9000) * 0.004
    crackle = np.zeros(tr.n)
    for s in tr.rng.integers(0, tr.n, int(tr.duration * 5)):
        click = ins.noise_hit(tr.rng, 0.004, 1500, 9000, 900)
        crackle[s:s + len(click)] += click[:tr.n - s] * tr.rng.uniform(0.01, 0.04)
    tr.out += np.stack([hiss + crackle, np.roll(hiss, 331) + crackle])


def ambient_bells(tr):
    """Soft mallet bells over a slow bowed pad and a deep bass, in a big room."""
    progression = _variant(tr.seed, [
        [[40, 52, 56, 59, 63], [37, 52, 56, 59, 61], [45, 52, 56, 57, 61], [47, 52, 54, 56, 59]],
        [[37, 52, 56, 59, 61], [45, 52, 56, 57, 61], [40, 52, 56, 59, 63], [47, 52, 54, 56, 59]],
        [[45, 52, 56, 57, 61], [40, 52, 56, 59, 63], [37, 52, 56, 59, 61], [47, 52, 54, 56, 59]],
    ])   # E major: Emaj7 C#m7 Amaj7 B6sus / C#m7 Amaj7 Emaj7 B6sus / Amaj7 Emaj7 C#m7 B6sus
    for i, chord, at in tr.chords(progression, 2):
        length = 8 * tr.beat + 2.5
        for m in chord[1:]:
            note = ins.pad(hz(m), length, 7, tr.rng, bright=0.03) * ins.env(int(length * SR), 2.5, 2.5)
            tr.add(note, at, tr.rng.uniform(-0.4, 0.4), 0.045)
        bass = ins.sine_bass(hz(chord[0] - 12), length)
        tr.add(bass * ins.env(len(bass), 1.5, 2.0), at, 0, 0.12)
    _play_melody(tr, progression, 2, _penta(4), 68, 88,
                 [[(0, 2), (3, 1), (4, 2), (6.5, 1)], [(0, 1), (1.5, 1), (4, 3)], [(0, 3), (5, 1), (6, 2)],
                  [(1, 1), (2, 1), (4, 1), (5, 3)]],
                 lambda m, d: ins.bell(hz(m)), 0.22, pan=0.0, start_cycle=0, rest=0.15)
    tr.space(3.6, 0.48, 0.8)


# -- bright styles (walkthroughs, journeys) ----------------------------------------------------

def bright_walkthrough(tr):
    """Friendly and upbeat: marimba arpeggios, a plucky synth bass and hook, light kick, claps, shaker."""
    progression = _variant(tr.seed, [
        [(38, [62, 66, 69]), (45, [61, 64, 69]), (47, [62, 66, 71]), (43, [62, 67, 71])],
        [(47, [62, 66, 71]), (43, [62, 67, 71]), (38, [62, 66, 69]), (45, [61, 64, 69])],
        [(43, [62, 67, 71]), (45, [61, 64, 69]), (38, [62, 66, 69]), (47, [62, 66, 71])],
    ])   # D major: D A Bm G / Bm G D A / G A D Bm
    arp = _variant(tr.seed, [[0, 1, 2, 1, None, 2, 1, 0], [0, 2, None, 1, 2, None, 1, 2], [2, 1, 0, 1, 2, 0, None, 1]])
    claps = [ins.clap(tr.rng) for _ in range(3)]
    shakers = [ins.shaker(tr.rng) for _ in range(4)]
    half = tr.beat / 2
    for i, (root, tones), at in tr.chords(progression, 1):
        for k, idx in enumerate(arp):
            if idx is None:
                continue
            tr.wide(ins.marimba(hz(tones[idx] + 12)), at + k * half + tr.jitter(3), 0.3 if k % 2 else 0.38,
                    pan=0.3, echo=0.4)
        length = 4 * tr.beat + 0.8
        for m in tones:
            note = ins.pad(hz(m), length, 6, tr.rng, bright=0.1) * ins.env(int(length * SR), 0.3, 0.8)
            tr.add(note, at, -0.2, 0.03)
        if i == 0:
            continue                          # one bar of marimba alone, then everyone
        for b, m in ((0, root), (1.5, root), (2, root + 7), (3, root), (3.5, root + 12)):
            tr.add(ins.synth_bass(hz(m), 0.9 * half * 2), at + b * tr.beat, 0, 0.22)
        for b in (0, 2, 2.5) if i % 2 else (0, 2):
            tr.add(ins.kick(0.35, 0.8), at + b * tr.beat, 0, 0.5)
        for b in (1, 3):
            tr.add(claps[tr.rng.integers(3)], at + b * tr.beat + tr.jitter(3), 0.15, 0.2)
        for k in range(16):
            tr.add(shakers[tr.rng.integers(4)], at + k * tr.beat / 4 + tr.jitter(3), -0.35,
                   0.07 if k % 4 == 2 else 0.035)
    chords = [[r] + t for r, t in progression]
    _play_melody(tr, chords, 1, _penta(2), 69, 83,
                 [[(0, 0.5), (0.5, 0.5), (1, 1), (2.5, 0.5), (3, 1)], [(0, 1.5), (1.5, 0.5), (2, 2)],
                  [(0.5, 0.5), (1, 0.5), (2, 1), (3, 0.5), (3.5, 0.5)]],
                 lambda m, d: ins.synth_bass(hz(m), max(0.4, d * tr.beat), pluck=9.0),
                 0.14, 0.2, start_cycle=1, rest=0.1)
    tr.space(1.2, 0.18)


def uplift_pop(tr):
    """Warm four-on-the-floor: strummed acoustic-ish plucks, pulsing bass, claps, off-beat hats, a hook."""
    progression = _variant(tr.seed, [
        [[45, 52, 57, 61, 64], [40, 47, 52, 56, 59, 64], [42, 49, 54, 57, 61, 66], [50, 57, 62, 66]],
        [[42, 49, 54, 57, 61, 66], [50, 57, 62, 66], [45, 52, 57, 61, 64], [40, 47, 52, 56, 59, 64]],
        [[50, 57, 62, 66], [45, 52, 57, 61, 64], [40, 47, 52, 56, 59, 64], [42, 49, 54, 57, 61, 66]],
    ])   # A major: A E F#m D / F#m D A E / D A E F#m
    strums = [(0, 'down', 0.55), (1, 'down', 0.4), (1.5, 'up', 0.3), (2.5, 'up', 0.32), (3, 'down', 0.42),
              (3.5, 'up', 0.3)]
    claps = [ins.clap(tr.rng) for _ in range(3)]
    hats = [ins.hat(tr.rng, open_=True) for _ in range(3)]
    for i, chord, at in tr.chords(progression, 1):
        for b, direction, vel in strums:
            notes = chord if direction == 'down' else chord[::-1][:4]
            for k, m in enumerate(notes):
                tr.wide(ins.guitar(m, 1.6, bright=0.7, decay=0.995, seed=tr.seed),
                        at + b * tr.beat + 0.009 * k + tr.jitter(3), vel * 0.22, pan=-0.3, echo=0.5)
        if i == 0:
            continue                          # a bar of guitar, then the band
        for k in range(8):
            m = chord[0] - 12 + (12 if k % 2 else 0)
            tr.add(ins.synth_bass(hz(m), tr.beat * 0.45, pluck=3.0), at + k * tr.beat / 2, 0, 0.2)
        for b in range(4):
            tr.add(ins.kick(0.35, 0.9), at + b * tr.beat, 0, 0.5)
            tr.add(hats[tr.rng.integers(3)], at + (b + 0.5) * tr.beat + tr.jitter(2), 0.35, 0.05)
        for b in (1, 3):
            tr.add(claps[tr.rng.integers(3)], at + b * tr.beat + tr.jitter(3), -0.1, 0.2)
    _play_melody(tr, progression, 1, _penta(9), 69, 85,
                 [[(0, 1), (1, 0.5), (1.5, 1), (3, 1)], [(0, 0.5), (0.5, 0.5), (1, 2), (3, 0.5)],
                  [(0, 2), (2, 1), (3, 1)]],
                 lambda m, d: ins.guitar(m, 2.0, bright=0.8, decay=0.996, seed=tr.seed + 1),
                 0.32, 0.3, start_cycle=1, rest=0.1)
    tr.space(1.3, 0.2)


STYLES = {   # name: (composer, tempo in bpm)
    'warm_pads': (warm_pads, 76),
    'gentle_keys': (gentle_keys, 64),
    'soft_guitar': (soft_guitar, 84),
    'lofi_warm': (lofi_warm, 80),
    'ambient_bells': (ambient_bells, 60),
    'bright_walkthrough': (bright_walkthrough, 104),
    'uplift_pop': (uplift_pop, 112),
}


def choose_style(music, slug='', title='', override=None):
    """(style, seed offset) for a post.

    An explicit style (or `override`) wins. `warm` / `walkthrough` (or no style at all, which
    means `warm`) rotate through `music.warm_styles` / `music.walkthrough_style` by the post's
    number (else a hash of its title), so consecutive posts differ. The offset counts completed
    rotations, so a style's second turn plays a different tune.
    """
    style = override or music.get('style') or 'warm'
    if style in STYLES:
        return style, 0
    pools = {'warm': music.get('warm_styles') or WARM, 'walkthrough': music.get('walkthrough_style') or BRIGHT}
    if style not in pools:
        raise ValueError(f'unknown music style "{style}" (choose from {", ".join([*STYLES, *pools])})')
    pool = pools[style] if isinstance(pools[style], list) else [pools[style]]
    for name in pool:
        if name not in STYLES:
            raise ValueError(f'unknown music style "{name}" in config.yml')
    match = re.match(r'(\d+)', slug)
    key = int(match.group(1)) - 1 if match else zlib.crc32(title.encode('utf-8')) % 1000
    return pool[key % len(pool)], key // len(pool)


# -- mastering ---------------------------------------------------------------------------------

def _nice(n):
    return 1 << int(np.ceil(np.log2(n)))


def _k_weight(x):
    """BS.1770 K-weighting (high shelf + high pass), applied as its magnitude response via FFT."""
    size = _nice(x.shape[1])
    z = np.exp(-1j * 2 * np.pi * np.fft.rfftfreq(size, 1 / SR) / SR)
    h = np.ones_like(z)
    w0 = 2 * np.pi * 1681.974450955533 / SR          # stage 1: +4 dB high shelf
    gain, q = 3.999843853973347, 0.7071752369554196
    a, alpha, cw = 10 ** (gain / 40), np.sin(w0) / (2 * q), np.cos(w0)
    b = [a * ((a + 1) + (a - 1) * cw + 2 * np.sqrt(a) * alpha), -2 * a * ((a - 1) + (a + 1) * cw),
         a * ((a + 1) + (a - 1) * cw - 2 * np.sqrt(a) * alpha)]
    d = [(a + 1) - (a - 1) * cw + 2 * np.sqrt(a) * alpha, 2 * ((a - 1) - (a + 1) * cw),
         (a + 1) - (a - 1) * cw - 2 * np.sqrt(a) * alpha]
    h *= (b[0] + b[1] * z + b[2] * z * z) / (d[0] + d[1] * z + d[2] * z * z)
    w0 = 2 * np.pi * 38.13547087602444 / SR           # stage 2: high pass
    alpha, cw = np.sin(w0) / (2 * 0.5003270373238773), np.cos(w0)
    h *= ((1 + cw) / 2 * (1 - z) ** 2) / ((1 + alpha) - 2 * cw * z + (1 - alpha) * z * z)
    return np.fft.irfft(np.fft.rfft(x, size) * h, size)[:, :x.shape[1]]


def measure_loudness(x):
    """Integrated loudness in LUFS (BS.1770-4: 400 ms blocks, absolute and relative gates)."""
    y = _k_weight(x)
    c = np.concatenate([np.zeros((2, 1)), np.cumsum(y * y, axis=1)], axis=1)
    block, hop = int(0.4 * SR), int(0.1 * SR)
    starts = np.arange(0, x.shape[1] - block + 1, hop)
    z = ((c[:, starts + block] - c[:, starts]) / block).sum(axis=0)
    lk = -0.691 + 10 * np.log10(z + 1e-20)
    gated = z[lk > -70]
    if not len(gated):
        return -np.inf
    rel = -0.691 + 10 * np.log10(gated.mean()) - 10
    return -0.691 + 10 * np.log10(z[(lk > -70) & (lk > rel)].mean())


def true_peak(x):
    """Peak in dBFS after 4x oversampling (catches peaks between samples)."""
    size = _nice(x.shape[1])
    up = np.fft.irfft(np.fft.rfft(x, size), 4 * size)[:, :4 * x.shape[1]] * 4
    return 20 * np.log10(np.abs(up).max() + 1e-12)


def _moving_average(x, w):
    """Centred moving average over `w` samples (odd), edges held."""
    pad = w // 2
    xp = np.pad(x, (pad + 1, pad), mode='edge')
    c = np.cumsum(xp)
    return (c[w:] - c[:-w])[:len(x)] / w


def _sliding_min(x, w):
    """Centred sliding minimum over `w` samples (odd), van Herk / Gil-Werman, all in numpy."""
    pad = w // 2
    total = len(x) + 2 * pad
    blocks = -(-total // w)
    xp = np.pad(x, (pad, blocks * w - len(x) - pad), constant_values=x.max()).reshape(blocks, w)
    prefix = np.minimum.accumulate(xp, axis=1).ravel()
    suffix = np.minimum.accumulate(xp[:, ::-1], axis=1)[:, ::-1].ravel()
    i = np.arange(len(x))
    return np.minimum(suffix[i], prefix[np.minimum(i + w - 1, len(prefix) - 1)])


def _compress(x, ratio=2.5, knee=8.0, below=3.0):
    """Soft-knee RMS compressor. The threshold sits `below` dB under the music's own RMS, and
    the gain changes slowly (120 ms) so nothing pumps."""
    power = (x * x).mean(axis=0)
    rms_db = 10 * np.log10(_moving_average(power, int(0.05 * SR) | 1) + 1e-12)
    active = rms_db > rms_db.max() - 30
    threshold = 10 * np.log10(power[active].mean() + 1e-12) - below
    over = rms_db - threshold
    slope = 1 / ratio - 1
    gr = np.where(over <= -knee / 2, 0.0,
                  np.where(over >= knee / 2, slope * over, slope * (over + knee / 2) ** 2 / (2 * knee)))
    gr = _moving_average(gr, int(0.12 * SR) | 1)
    return x * 10 ** (gr / 20)


def _limit(x, ceiling_db, lookahead=0.008):
    """Lookahead peak limiter: each sample's gain is the smallest needed within +-`lookahead`,
    then smoothed over the same span, so the gain is already down when a peak arrives."""
    ceiling = 10 ** (ceiling_db / 20)
    need = np.minimum(1.0, ceiling / (np.abs(x).max(axis=0) + 1e-12))
    w = 2 * int(lookahead * SR) + 1
    gain = _moving_average(_sliding_min(need, w), w)
    return np.clip(x * gain, -ceiling, ceiling)


def master(x, duration, fade_in, fade_out, target=-10.0, peak=-1.5):
    """Compress, bring to `target` LUFS with the true peak at or under `peak` dBFS, fade in/out.
    Returns (audio, loudness, true peak)."""
    x = x - x.mean(axis=1, keepdims=True)
    x = _compress(x / (np.abs(x).max() + 1e-12))
    t = np.arange(x.shape[1]) / SR
    fade = np.minimum(1, np.minimum(t / fade_in, np.maximum(0, duration - t) / fade_out))
    shape = np.sin(fade * np.pi / 2) ** 2
    gain = target - measure_loudness(x * shape)
    ceiling = peak - 0.2
    for _ in range(6):
        y = _limit(x * 10 ** (gain / 20), ceiling) * shape
        lufs, tp = measure_loudness(y), true_peak(y)
        if abs(lufs - target) < 0.1 and tp <= peak + 0.05:
            break
        gain += target - lufs
        if tp > peak:
            ceiling -= tp - peak + 0.05
    return y, lufs, tp


def compose(path, duration, style='warm_pads', bpm=None, seed=DEFAULT_SEED, loudness=-10.0, peak=-1.5,
            fade_in=2.5, fade_out=3.0):
    """Write a stereo 16-bit WAV of `duration` seconds to `path`. Returns (LUFS, true peak dBFS).

    `peak` is the WAV's true-peak ceiling: -1.5 leaves room for the AAC encoder, which adds up to
    about 0.6 dB, so the finished MP4 peaks at about -1 dBFS."""
    if style not in STYLES:
        raise ValueError(f'unknown music style "{style}" (choose from {", ".join(STYLES)})')
    composer, default_bpm = STYLES[style]
    track = Track(duration, bpm or default_bpm, seed)
    composer(track)
    audio, lufs, tp = master(track.out, duration, fade_in, fade_out, loudness, peak)
    pcm = (np.clip(audio, -1, 1).T * 32767).astype(np.int16)
    with wave.open(str(path), 'wb') as w:
        w.setnchannels(2)
        w.setsampwidth(2)
        w.setframerate(SR)
        w.writeframes(pcm.tobytes())
    return lufs, tp
