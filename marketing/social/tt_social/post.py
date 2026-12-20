"""Loading a post: config + post YAML, template variables, the timeline, rendering."""
import datetime as dt
import shutil
import subprocess
from pathlib import Path

import yaml
from PIL import Image

from .brand import SOCIAL, palette, tagline
from .cover import render_cover
from .music import DEFAULT_SEED, choose_style, compose
from .render import PORTRAIT, VERTICAL, ease_in_out
from .scenes import build_scene

FPS = 30
MONTHS = ['January', 'February', 'March', 'April', 'May', 'June', 'July', 'August', 'September',
          'October', 'November', 'December']


def load_config(path=None):
    with open(path or SOCIAL / 'config.yml', encoding='utf-8') as fh:
        return yaml.safe_load(fh)


def _date(value):
    return value if isinstance(value, dt.date) else dt.date.fromisoformat(str(value))


def template_vars(config, today):
    d = config['dates']
    early = _date(d['early_access'])
    launch = str(d['full_launch'])            # "2027-04": a month, not a day
    year, month = launch.split('-')[:2]
    cta = config['cta']
    return {
        'early_access': f'{early.day} {MONTHS[early.month - 1]} {early.year}',
        'full_launch': f'{MONTHS[int(month) - 1]} {year}',
        'days_to_early_access': (early - today).days,
        'handle': cta['handle'], 'platform': cta['platform'], 'profile_url': cta['profile_url'],
        'signup_url': cta.get('signup_url') or '', 'tagline': tagline(),
    }


def fill(value, variables):
    """Apply {variable} templates to every string in a post, recursively."""
    if isinstance(value, str):
        return value.format_map(variables)
    if isinstance(value, list):
        return [fill(v, variables) for v in value]
    if isinstance(value, dict):
        return {k: fill(v, variables) for k, v in value.items()}
    return value


# How long a scene's words stay fully on screen: `base` seconds to find the text plus one second per
# `words_per_second` words, never less than `min_hold`. config.yml's `reading` block (or a post's)
# overrides these. Raised after the first posts, where captions moved on before they were read.
READING = {'words_per_second': 2.5, 'base': 1.0, 'min_hold': 2.0}


def reading_hold(words, reading):
    return max(reading['min_hold'], reading['base'] + words / reading['words_per_second'])


def with_about(data, config, variables):
    """The post's scenes with config.yml's shared `about` scene (what TalkTherapy is) inserted after
    the hook, unless the post says `about: false`."""
    scenes = list(data['scenes'])
    about = config.get('about')
    if about and data.get('about', True):
        scenes.insert(int(about.get('after', 1)), fill(about['scene'], variables))
    return scenes


MUSIC_KEYS = ('bpm', 'loudness', 'peak', 'fade_in', 'fade_out')   # passed straight to compose()


class Post:
    def __init__(self, path, config, today=None, music_style=None):
        self.path = Path(path)
        self.slug = self.path.stem
        with open(self.path, encoding='utf-8') as fh:
            raw = yaml.safe_load(fh)
        self.config = config
        self.vars = template_vars(config, today or dt.date.today())
        data = fill(raw, self.vars)
        self.title = data.get('title', self.slug)
        self.caption = data.get('caption', '')
        # The cover (preview) image's headline: `cover: {text: ...}` or `cover: "..."`, else the title.
        cover = data.get('cover') or {}
        self.cover_text = (cover.get('text') if isinstance(cover, dict) else str(cover)) or self.title
        self.number = self.slug.split('-')[0] if self.slug[:3].isdigit() else None
        self.xfade = float(data.get('crossfade', 0.8))
        self.end_fade = float(data.get('end_fade', 1.0))
        self.music = self._music(config.get('music') or {}, data.get('music') or {}, music_style)
        ctx = {'config': config, 'post_dir': str(self.path.parent), **self.vars,
               'label': bool(config.get('label')) and data.get('label', True) is not False}
        self.scenes = [build_scene(s, i, ctx) for i, s in enumerate(with_about(data, config, self.vars))]
        self.reading = {**READING, **(config.get('reading') or {}), **(data.get('reading') or {})}
        self._fit_to_reading()
        self.starts, at = [], 0.0
        for s in self.scenes:
            self.starts.append(at)
            at += s.duration - self.xfade
        self.duration = at + self.xfade

    def _fit_to_reading(self):
        """Lengthen each scene so its text is fully visible for its reading time.

        A scene's words are fully on screen from ready_at() until the hand-over to the next scene
        starts fading them (crossfade seconds before its end), or for the last scene, until the
        end fade. A scene's own `duration` is a minimum on top of that.
        """
        for i, s in enumerate(self.scenes):
            out = self.end_fade if i == len(self.scenes) - 1 else self.xfade
            s.words = s.word_count()
            s.hold_needed = reading_hold(s.words, self.reading)
            s.duration = max(s.duration, s.ready_at() + s.hold_needed + out)
            s.readable = s.duration - s.ready_at() - out

    def timing(self):
        """One line per scene: words, seconds fully readable, scene length."""
        return [f'scene {i + 1:>2} {s.type_name:<10} {s.words:>3} words, readable {s.readable:4.1f}s '
                f'(needs {s.hold_needed:.1f}s), {s.duration:4.1f}s long' for i, s in enumerate(self.scenes)]

    def _music(self, defaults, own, override):
        """compose() arguments: the style (see music.choose_style) and the post's or config's settings."""
        merged = {**defaults, **own}
        style, turn = choose_style(merged, self.slug, self.title, override)
        seed = own['seed'] if 'seed' in own else defaults.get('seed', DEFAULT_SEED) + turn
        return {'style': style, 'seed': seed, **{k: merged[k] for k in MUSIC_KEYS if k in merged}}

    # -- timeline
    def frame(self, t, cv=VERTICAL):
        active = [(s, t - st) for s, st in zip(self.scenes, self.starts) if st <= t < st + s.duration]
        if not active:
            active = [(self.scenes[-1], self.scenes[-1].duration)]
        cur, ct = active[0]
        img = cur.render(cv, ct).convert('RGB')
        if len(active) > 1:
            # Soft hand-over: the old scene's words fade off, the backgrounds blend, then the new
            # scene's words fade on -- so two sets of text never sit on a half-mixed colour.
            nxt, lt = active[1]
            u = lt / self.xfade
            k_out, k_bg, k_in = ease_in_out(u / 0.45), ease_in_out((u - 0.3) / 0.4), ease_in_out((u - 0.55) / 0.45)
            old = Image.blend(img, cur.background(cv, ct).convert('RGB'), k_out) if k_bg < 1 else None
            new = Image.blend(nxt.background(cv, lt).convert('RGB'), nxt.render(cv, lt).convert('RGB'),
                              k_in) if k_bg > 0 else None
            img = new if old is None else old if new is None else Image.blend(old, new, k_bg)
        if t > self.duration - self.end_fade:     # fade to plum at the end
            k = ease_in_out((t - (self.duration - self.end_fade)) / self.end_fade)
            img = Image.blend(img, Image.new('RGB', img.size, palette()['plum']), k)
        return img

    def still_moments(self):
        """(scene number, seconds into the post, also_4x5) for every scene marked `still`."""
        out = []
        for i, (s, st) in enumerate(zip(self.scenes, self.starts)):
            mark = s.spec.get('still')
            if not mark:
                continue
            local = float(mark) if not isinstance(mark, bool) else s.duration - self.xfade - 0.3
            out.append((i, st + local, local, bool(s.spec.get('still_4x5'))))
        return out

    # -- output
    def render(self, out_dir, stills_only=False, log=print):
        out = Path(out_dir) / self.slug
        stills_dir = out / 'stills'
        stills_dir.mkdir(parents=True, exist_ok=True)
        written = []
        moments = self.still_moments()
        for i, t, local, portrait in moments:
            name = f'{self.slug}-{i + 1:02d}-{self.scenes[i].type_name}'
            p = stills_dir / f'{name}.png'
            self.frame(t).save(p)
            written.append(p)
            if portrait:
                p = stills_dir / f'{name}-4x5.png'
                self.scenes[i].render(PORTRAIT, local).convert('RGB').save(p)
                written.append(p)
        cover = out / 'cover.png'
        render_cover(self.cover_text, self.number).save(cover)
        written.append(cover)
        if self.caption:
            (out / 'caption.txt').write_text(self.caption.strip() + '\n', encoding='utf-8')
        if stills_only:
            return written

        ffmpeg = shutil.which('ffmpeg') or '/usr/bin/ffmpeg'
        wav = out / 'music.wav'
        lufs, peak = compose(wav, self.duration, **self.music)
        log(f'  music: {self.music["style"]} (seed {self.music["seed"]}), {lufs:.1f} LUFS, true peak {peak:.1f} dBFS')
        mp4 = out / f'{self.slug}.mp4'
        cv = VERTICAL
        ff = subprocess.Popen(
            [ffmpeg, '-y', '-loglevel', 'error', '-f', 'rawvideo', '-pix_fmt', 'rgb24', '-s', f'{cv.W}x{cv.H}',
             '-r', str(FPS), '-i', '-', '-i', str(wav), '-c:v', 'libx264', '-preset', 'medium', '-crf', '20',
             '-pix_fmt', 'yuv420p', '-c:a', 'aac', '-b:a', '160k', '-shortest', '-movflags', '+faststart',
             str(mp4)], stdin=subprocess.PIPE)
        frames = int(round(self.duration * FPS))
        for f in range(frames):
            ff.stdin.write(self.frame(f / FPS).tobytes())
            if f % (FPS * 5) == 0:
                log(f'  {self.slug}: {f / FPS:5.1f}s / {self.duration:.1f}s')
        ff.stdin.close()
        if ff.wait() != 0:
            raise RuntimeError('ffmpeg failed')
        wav.unlink()
        written.insert(0, mp4)
        return written
