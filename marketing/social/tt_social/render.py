"""Drawing helpers: easing, auto-fitting text, layers, flat shapes and line icons."""
import math
from dataclasses import dataclass
from functools import lru_cache

from PIL import Image, ImageDraw

from .brand import font

SS = 4  # supersampling factor for shapes, so edges are antialiased


# ------------------------------------------------------------------ easing
def clamp(t):
    return 0.0 if t < 0 else 1.0 if t > 1 else t


def ease_out(t):
    t = clamp(t)
    return 1 - (1 - t) ** 3


def ease_in_out(t):
    t = clamp(t)
    return 3 * t * t - 2 * t * t * t


def lerp(a, b, t):
    return a + (b - a) * t


def appear(t, delay, length=0.7):
    """0 -> 1 progress of an element that starts easing in at `delay` seconds."""
    return ease_out((t - delay) / length)


# ------------------------------------------------------------------ frame geometry
@dataclass(frozen=True)
class Canvas:
    """Output size plus the box captions must stay inside.

    The vertical 9:16 safe box keeps clear of TikTok/Reels UI: about 220px at the top,
    380px at the bottom (caption, buttons) and 140px on the right (like/comment rail).
    """
    W: int
    H: int
    safe: tuple  # x0, y0, x1, y1

    @property
    def safe_w(self):
        return self.safe[2] - self.safe[0]

    @property
    def safe_h(self):
        return self.safe[3] - self.safe[1]

    @property
    def cx(self):
        return (self.safe[0] + self.safe[2]) / 2

    @property
    def cy(self):
        return (self.safe[1] + self.safe[3]) / 2


VERTICAL = Canvas(1080, 1920, (90, 220, 940, 1540))
PORTRAIT = Canvas(1080, 1350, (90, 110, 990, 1240))


# ------------------------------------------------------------------ text
def _wrap(text, f, max_w):
    """Greedy word wrap; explicit newlines are kept. None if a single word can't fit."""
    lines = []
    for para in text.split('\n'):
        words = para.split()
        if not words:
            lines.append('')
            continue
        line = words[0]
        if f.getlength(line) > max_w:
            return None
        for w in words[1:]:
            if f.getlength(w) > max_w:
                return None
            trial = f'{line} {w}'
            if f.getlength(trial) <= max_w:
                line = trial
            else:
                lines.append(line)
                line = w
        lines.append(line)
    return lines


def _balanced(text, f, max_w, lines):
    """Narrow the wrap width as far as possible without adding a line, so lines are even."""
    lo, hi = max_w * 0.5, max_w
    best = lines
    for _ in range(12):
        mid = (lo + hi) / 2
        trial = _wrap(text, f, mid)
        if trial is not None and len(trial) == len(lines):
            best, hi = trial, mid
        else:
            lo = mid
    return best


def fit_text(text, max_w, max_h, max_size, min_size=40, weight=700, leading=1.12):
    """Largest font size (stepping down) at which `text` wraps into max_w x max_h.

    Returns (font, lines, line_height). Falls back to min_size even if it still overflows,
    so a too-long caption is visibly too long in the preview rather than silently clipped.
    """
    size = int(max_size)
    while True:
        f = font(size, weight)
        lines = _wrap(text, f, max_w)
        if lines is not None:
            lh = size * leading
            asc, desc = f.getmetrics()
            if (len(lines) - 1) * lh + asc + desc <= max_h or size <= min_size:
                return f, _balanced(text, f, max_w, lines), lh
        elif size <= min_size:
            return f, text.split('\n'), size * leading
        size -= 2


@lru_cache(maxsize=512)
def text_layer(text, color, max_w, max_h, max_size, min_size=40, weight=700, align='center',
               leading=1.12):
    """Auto-fitted, wrapped text on a transparent layer, tightly sized (cached)."""
    f, lines, lh = fit_text(text, max_w, max_h, max_size, min_size, weight, leading)
    asc, desc = f.getmetrics()
    widths = [f.getlength(line) for line in lines]
    w = int(math.ceil(max(widths + [1]))) + 8
    h = int(math.ceil((len(lines) - 1) * lh + asc + desc)) + 8
    im = Image.new('RGBA', (w, h), (0, 0, 0, 0))
    d = ImageDraw.Draw(im)
    for i, (line, lw) in enumerate(zip(lines, widths)):
        x = 4 if align == 'left' else 4 + (w - 8 - lw) / 2
        d.text((x, 4 + asc + i * lh), line, font=f, fill=tuple(color) + (255,), anchor='ls')
    return im


# ------------------------------------------------------------------ compositing
def with_alpha(layer, alpha):
    if alpha >= 0.999:
        return layer
    out = layer.copy()
    a = out.getchannel('A').point([int(v * alpha) for v in range(256)])
    out.putalpha(a)
    return out


def place(canvas, layer, x, y, alpha=1.0, anchor='center'):
    """Composite `layer` at (x, y); anchor 'center' (middle), 'top' (top centre) or 'left' (top-left)."""
    if alpha <= 0.003:
        return
    if anchor == 'center':
        x, y = x - layer.width / 2, y - layer.height / 2
    elif anchor == 'top':
        x = x - layer.width / 2
    canvas.alpha_composite(with_alpha(layer, alpha), (int(round(x)), int(round(y))))


# ------------------------------------------------------------------ shapes (supersampled, cached)
@lru_cache(maxsize=64)
def circle(radius, color):
    r = int(radius)
    big = Image.new('RGBA', (2 * r * SS, 2 * r * SS), (0, 0, 0, 0))
    ImageDraw.Draw(big).ellipse((0, 0, 2 * r * SS - 1, 2 * r * SS - 1), fill=tuple(color) + (255,))
    return big.resize((2 * r, 2 * r), Image.LANCZOS)


@lru_cache(maxsize=128)
def rounded_rect(w, h, radius, color, outline=None, outline_w=0):
    big = Image.new('RGBA', (int(w) * SS, int(h) * SS), (0, 0, 0, 0))
    ImageDraw.Draw(big).rounded_rectangle(
        (0, 0, int(w) * SS - 1, int(h) * SS - 1), radius=int(radius * SS), fill=tuple(color) + (255,),
        outline=tuple(outline) + (255,) if outline else None, width=int(outline_w * SS))
    return big.resize((int(w), int(h)), Image.LANCZOS)


@lru_cache(maxsize=256)
def ring(radius, width, color, progress, track=None):
    """An arc from 12 o'clock clockwise; `progress` 0-1 (quantise it before calling)."""
    r = int(radius)
    big = Image.new('RGBA', (2 * r * SS, 2 * r * SS), (0, 0, 0, 0))
    d = ImageDraw.Draw(big)
    box = (width * SS / 2, width * SS / 2, 2 * r * SS - width * SS / 2, 2 * r * SS - width * SS / 2)
    if track:
        d.arc(box, 0, 360, fill=tuple(track) + (255,), width=int(width * SS))
    if progress > 0:
        d.arc(box, -90, -90 + 360 * progress, fill=tuple(color) + (255,), width=int(width * SS))
    return big.resize((2 * r, 2 * r), Image.LANCZOS)


# ------------------------------------------------------------------ icons
# Each icon is drawn with plain shapes on a 100x100 grid (no emoji fonts), supersampled.
def _icon_chat(d, c, s):
    d.rounded_rectangle((14 * s, 18 * s, 86 * s, 70 * s), radius=16 * s, fill=c)
    d.polygon([(28 * s, 66 * s), (24 * s, 88 * s), (46 * s, 68 * s)], fill=c)


def _icon_video(d, c, s):
    d.rounded_rectangle((10 * s, 28 * s, 66 * s, 72 * s), radius=10 * s, fill=c)
    d.polygon([(70 * s, 50 * s), (90 * s, 32 * s), (90 * s, 68 * s)], fill=c)


def _icon_people(d, c, s):
    d.ellipse((20 * s, 16 * s, 46 * s, 42 * s), fill=c)
    d.pieslice((8 * s, 46 * s, 58 * s, 96 * s), 180, 360, fill=c)
    d.ellipse((56 * s, 22 * s, 78 * s, 44 * s), fill=c)
    d.pieslice((46 * s, 50 * s, 90 * s, 94 * s), 180, 360, fill=c)


def _icon_person(d, c, s):
    d.ellipse((34 * s, 14 * s, 66 * s, 46 * s), fill=c)
    d.pieslice((18 * s, 52 * s, 82 * s, 116 * s), 180, 360, fill=c)


def _icon_pin(d, c, s, bg):
    d.ellipse((24 * s, 10 * s, 76 * s, 62 * s), fill=c)
    d.polygon([(28 * s, 48 * s), (72 * s, 48 * s), (50 * s, 90 * s)], fill=c)
    d.ellipse((40 * s, 26 * s, 60 * s, 46 * s), fill=bg)


def _icon_mask(d, c, s, bg):
    # a face outline with a band across the eyes: "you don't have to show your name"
    d.ellipse((22 * s, 12 * s, 78 * s, 88 * s), fill=c)
    d.rounded_rectangle((12 * s, 34 * s, 88 * s, 54 * s), radius=10 * s, fill=bg)
    d.ellipse((30 * s, 38 * s, 44 * s, 50 * s), fill=c)
    d.ellipse((56 * s, 38 * s, 70 * s, 50 * s), fill=c)


def _icon_list(d, c, s, bg):
    d.rounded_rectangle((20 * s, 10 * s, 80 * s, 90 * s), radius=10 * s, fill=c)
    for y in (28, 46, 64):
        d.rounded_rectangle((32 * s, (y - 3) * s, 68 * s, (y + 3) * s), radius=3 * s, fill=bg)


def _icon_shield(d, c, s, bg):
    d.polygon([(50 * s, 8 * s), (86 * s, 22 * s), (82 * s, 58 * s), (50 * s, 92 * s),
               (18 * s, 58 * s), (14 * s, 22 * s)], fill=c)
    d.line([(34 * s, 50 * s), (46 * s, 62 * s), (68 * s, 38 * s)], fill=bg, width=8 * s, joint='curve')


def _icon_heart(d, c, s):
    d.ellipse((12 * s, 18 * s, 52 * s, 58 * s), fill=c)
    d.ellipse((48 * s, 18 * s, 88 * s, 58 * s), fill=c)
    d.polygon([(15 * s, 46 * s), (85 * s, 46 * s), (50 * s, 86 * s)], fill=c)


def _icon_hand(d, c, s, bg):
    # an open, raised hand: "ask for help"
    d.rounded_rectangle((26 * s, 44 * s, 76 * s, 90 * s), radius=16 * s, fill=c)
    for x, top in ((28, 22), (40, 12), (52, 12), (64, 20)):
        d.rounded_rectangle((x * s, top * s, (x + 10) * s, 60 * s), radius=5 * s, fill=c)
    d.rounded_rectangle((70 * s, 46 * s, 90 * s, 58 * s), radius=6 * s, fill=c)


def _icon_building(d, c, s, bg):
    d.rectangle((22 * s, 18 * s, 78 * s, 90 * s), fill=c)
    for y in (28, 46, 64):
        for x in (32, 56):
            d.rectangle((x * s, y * s, (x + 12) * s, (y + 10) * s), fill=bg)


def _icon_calendar(d, c, s, bg):
    d.rounded_rectangle((14 * s, 20 * s, 86 * s, 88 * s), radius=10 * s, fill=c)
    d.rectangle((22 * s, 40 * s, 78 * s, 80 * s), fill=bg)
    d.rounded_rectangle((28 * s, 10 * s, 36 * s, 28 * s), radius=4 * s, fill=c)
    d.rounded_rectangle((64 * s, 10 * s, 72 * s, 28 * s), radius=4 * s, fill=c)
    d.rectangle((30 * s, 48 * s, 42 * s, 58 * s), fill=c)


def _icon_check(d, c, s):
    d.line([(20 * s, 52 * s), (40 * s, 72 * s), (80 * s, 30 * s)], fill=c, width=14 * s, joint='curve')


ICONS = {
    'chat': _icon_chat, 'video': _icon_video, 'people': _icon_people, 'person': _icon_person,
    'pin': _icon_pin, 'mask': _icon_mask, 'list': _icon_list, 'shield': _icon_shield,
    'heart': _icon_heart, 'hand': _icon_hand, 'building': _icon_building,
    'calendar': _icon_calendar, 'check': _icon_check,
}
NEEDS_BG = {'pin', 'mask', 'list', 'shield', 'hand', 'building', 'calendar'}


@lru_cache(maxsize=64)
def icon_tile(name, size, tile_color, icon_color):
    """A rounded-square tile with a flat icon in the middle."""
    if name not in ICONS:
        raise ValueError(f'unknown icon "{name}"; choose from: {", ".join(sorted(ICONS))}')
    n = size * SS
    big = Image.new('RGBA', (n, n), (0, 0, 0, 0))
    d = ImageDraw.Draw(big)
    d.rounded_rectangle((0, 0, n - 1, n - 1), radius=int(n * 0.26), fill=tuple(tile_color) + (255,))
    inner = Image.new('RGBA', (100 * SS, 100 * SS), (0, 0, 0, 0))
    di = ImageDraw.Draw(inner)
    c, bg = tuple(icon_color) + (255,), tuple(tile_color) + (255,)
    if name in NEEDS_BG:
        ICONS[name](di, c, SS, bg)
    else:
        ICONS[name](di, c, SS)
    icon_px = int(n * 0.58)
    inner = inner.resize((icon_px, icon_px), Image.LANCZOS)
    big.alpha_composite(inner, ((n - icon_px) // 2, (n - icon_px) // 2))
    return big.resize((size, size), Image.LANCZOS)
