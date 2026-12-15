"""The scene library.

A post is a list of scenes. Each scene type is a class registered under the name used in a
post's `type:` field. A scene builds its layers once per output size (`layout`), then `draw`
places them for a moment `t` (seconds since the scene started). Elements ease in with a slight
rise; the timeline cross-fades whole scenes into each other, so scenes never flash or cut.

Every text field may use template variables, filled in before a scene sees them:
{early_access}, {full_launch}, {days_to_early_access}, {handle}, {platform}, {profile_url},
{signup_url}, {tagline}.
"""
import math
from pathlib import Path

from PIL import Image, ImageOps

from .brand import logo_mark, palette, tagline, wordmark_text
from .render import (appear, circle, ease_in_out, fit_text, icon_tile, place, ring, rounded_rect,
                     text_layer)

SCENES = {}
RISE = 34  # px an element rises while it fades in
# The corner label: left out of the scenes that already show the logo and name.
NO_LABEL = ('title', 'cta')
LABEL_SIZE = 56


def scene(name):
    def register(cls):
        cls.type_name = name
        SCENES[name] = cls
        return cls
    return register


def theme(name):
    p = palette()
    if name == 'plum':
        return dict(bg=p['plum'], card=p['plum_soft'], border=None, text=p['cream'], muted=p['mist'],
                    accent=p['amber'], deco=p['plum_soft'], tile=p['amber'], tile_icon=p['plum'])
    if name == 'cream':
        return dict(bg=p['cream'], card=p['white'], border=p['sand'], text=p['plum'], muted=p['ink_soft'],
                    accent=p['amber_deep'], deco=p['amber_wash'], tile=p['plum'], tile_icon=p['amber'])
    raise ValueError(f'unknown bg "{name}" (use plum or cream)')


class SceneError(ValueError):
    pass


class Scene:
    required = ()
    optional = ()
    default_bg = 'plum'

    def __init__(self, spec, index, ctx):
        unknown = set(spec) - set(self.required) - set(self.optional) - {
            'type', 'duration', 'bg', 'still', 'still_4x5'}
        missing = [k for k in self.required if not spec.get(k)]
        if missing or unknown:
            raise SceneError(f'scene {index + 1} ({self.type_name}): '
                             + (f'missing {missing} ' if missing else '')
                             + (f'unknown fields {sorted(unknown)}' if unknown else ''))
        self.spec, self.index, self.ctx = spec, index, ctx
        # A minimum: Post lengthens the scene until its words can be read (see reading_hold()).
        self.duration = float(spec.get('duration', 0))
        self.th = theme(spec.get('bg', self.default_bg))
        self._layouts = {}

    # -- background: solid colour plus one large, slowly drifting flat circle (no blur)
    def background(self, cv, t):
        img = Image.new('RGBA', (cv.W, cv.H), tuple(self.th['bg']) + (255,))
        r = int(cv.W * 0.52)
        corner = self.index % 4
        bx = [cv.W - r * 0.9, -r * 1.1, cv.W - r * 1.2, -r * 0.8][corner]
        by = [-r * 0.7, cv.H * 0.62, cv.H - r * 1.1, -r * 0.5][corner]
        drift = math.sin(t * 0.35 + self.index) * 18
        place(img, circle(r, self.th['deco']), bx + drift, by - drift * 0.6, anchor='left')
        return img

    def render(self, cv, t):
        img = self.background(cv, t)
        if cv not in self._layouts:
            self._layouts[cv] = self.layout(cv)
        self.draw(img, cv, t, self._layouts[cv])
        if self.ctx.get('label') and self.type_name not in NO_LABEL:
            place(img, self.label(), cv.safe[0], cv.safe[1], anchor='left')
        return img

    def label(self):
        """The small logo + "TalkTherapy" in the top-left corner (config.yml `label`), steady across
        scenes so a viewer who joins halfway still sees whose video it is."""
        if not hasattr(self, '_label'):
            mark = _logo(LABEL_SIZE)
            name = text_layer(wordmark_text(), tuple(self.th['text']), 600, LABEL_SIZE, 40, 40, 700, 'left')
            self._label = Image.new('RGBA', (mark.width + 18 + name.width, max(mark.height, name.height)), (0, 0, 0, 0))
            self._label.alpha_composite(mark, (0, (self._label.height - mark.height) // 2))
            self._label.alpha_composite(name, (mark.width + 18, (self._label.height - name.height) // 2))
        return self._label

    def layout(self, cv):
        return {}

    def draw(self, img, cv, t, lay):
        raise NotImplementedError

    # -- reading time: what the viewer has to read, and when the last of it is fully on screen
    def texts(self):
        """Every string the scene shows."""
        return []

    def ready_at(self):
        """Seconds into the scene when the last text has finished easing in."""
        return 1.0

    def word_count(self):
        return sum(len(str(t).split()) for t in self.texts() if t)

    # -- helpers
    def text(self, txt, cv, size, weight=700, color='text', max_h=None, min_size=40, align='center',
             width=None, leading=1.12):
        col = self.th[color] if isinstance(color, str) else color
        return text_layer(txt, tuple(col), int(width or cv.safe_w), int(max_h or cv.safe_h), int(size),
                          min_size, weight, align, leading)

    def stack(self, img, cv, t, items, start=0.25, step=0.22, top=None):
        """Place layers in a centred vertical stack. items: (layer, gap_above[, delay])."""
        total = sum(it[0].height for it in items) + sum(it[1] for it in items[1:])
        y = cv.cy - total / 2 if top is None else top
        for i, it in enumerate(items):
            layer, gap = it[0], it[1]
            delay = it[2] if len(it) > 2 else start + i * step
            if i:
                y += gap
            k = appear(t, delay)
            place(img, layer, cv.cx, y + (1 - k) * RISE, k, anchor='top')
            y += layer.height
        return y

    def accent_bar(self, t, delay, width=140, height=12):
        k = ease_in_out((t - delay) / 0.6)
        w = max(1, int(width * k))
        return rounded_rect(w, height, height // 2, tuple(self.th['accent'])) if k > 0 else None


APPEAR = 0.7   # how long render.appear() takes to ease a layer in


def _stack_ready(n, step, start=0.25):
    """When the last of n layers placed by Scene.stack() with this step has finished easing in."""
    return start + step * (n - 1) + APPEAR


def _logo(size):
    mark = logo_mark()
    return mark.resize((size, round(mark.height * size / mark.width)), Image.LANCZOS)


# ------------------------------------------------------------------ title card
@scene('title')
class TitleScene(Scene):
    """Logo mark, wordmark and tagline. Fields: title, tagline, kicker, logo (default true)."""
    optional = ('title', 'tagline', 'kicker', 'logo')

    def layout(self, cv):
        s = self.spec
        items = []
        if s.get('kicker'):
            items.append((self.text(s['kicker'], cv, 50, 600, 'muted'), 0))
        if s.get('logo', True):
            items.append((_logo(int(cv.safe_w * 0.34)), 56))
        items.append((self.text(s.get('title', wordmark_text()), cv, 132, 800, max_h=320), 56))
        items.append((self.text(s.get('tagline', tagline()), cv, 64, 500, 'accent', max_h=240), 28))
        items[0] = (items[0][0], 0)
        return dict(items=items)

    def texts(self):
        s = self.spec
        return [s.get('kicker'), s.get('title', wordmark_text()), s.get('tagline', tagline())]

    def ready_at(self):
        n = 2 + bool(self.spec.get('kicker')) + bool(self.spec.get('logo', True))
        return _stack_ready(n, 0.3)

    def draw(self, img, cv, t, lay):
        self.stack(img, cv, t, lay['items'], step=0.3)


# ------------------------------------------------------------------ caption card
@scene('caption')
class CaptionScene(Scene):
    """Big, readable caption text with an optional smaller line. Fields: text, sub, size."""
    required = ('text',)
    optional = ('sub', 'size')
    default_bg = 'cream'

    def layout(self, cv):
        s = self.spec
        main = self.text(s['text'], cv, s.get('size', 112), 800, max_h=cv.safe_h * 0.62, min_size=64,
                         leading=1.1)
        sub = self.text(s['sub'], cv, 60, 500, 'muted', max_h=cv.safe_h * 0.3, min_size=44,
                        leading=1.25) if s.get('sub') else None
        return dict(main=main, sub=sub)

    def texts(self):
        return [self.spec['text'], self.spec.get('sub')]

    def ready_at(self):
        return (1.0 if self.spec.get('sub') else 0.3) + APPEAR

    def draw(self, img, cv, t, lay):
        bar_slot = Image.new('RGBA', (140, 12), (0, 0, 0, 0))
        items = [(bar_slot, 0, 0.2), (lay['main'], 48, 0.3)]
        if lay['sub']:
            items.append((lay['sub'], 44, 1.0))
        self.stack(img, cv, t, items)
        # the accent bar grows in place, above the caption
        total = sum(it[0].height for it in items) + sum(it[1] for it in items[1:])
        bar = self.accent_bar(t, 0.15)
        if bar:
            place(img, bar, cv.cx - 70, cv.cy - total / 2, anchor='left')


# ------------------------------------------------------------------ feature list
@scene('features')
class FeaturesScene(Scene):
    """A heading and up to five rows, each an icon tile plus text.

    Fields: heading, items: [{icon, text, sub}]. Icons are drawn with shapes (see render.ICONS).
    """
    required = ('items',)
    optional = ('heading',)

    def layout(self, cv):
        s = self.spec
        items = s['items']
        if len(items) > 5:
            raise SceneError(f'scene {self.index + 1}: at most 5 feature items')
        pad, tile, gap = 30, 112, 30
        text_w = cv.safe_w - 2 * pad - tile - gap
        # one text size for every row, so the list reads as a set
        size = min(fit_text(it['text'], text_w, 170, 58, 40, 700)[0].size for it in items)
        rows = []
        for it in items:
            txt = self.text(it['text'], cv, size, 700, width=text_w, max_h=170, align='left', min_size=size)
            sub = self.text(it['sub'], cv, 42, 500, 'muted', width=text_w, max_h=120, align='left',
                            min_size=32, leading=1.2) if it.get('sub') else None
            body_h = txt.height + (sub.height + 6 if sub else 0)
            h = max(tile, body_h) + 2 * pad
            card = rounded_rect(cv.safe_w, h, 28, tuple(self.th['card']),
                                tuple(self.th['border']) if self.th['border'] else None, 2).copy()
            card.alpha_composite(icon_tile(it.get('icon', 'check'), tile, tuple(self.th['tile']),
                                           tuple(self.th['tile_icon'])), (pad, (h - tile) // 2))
            y = (h - body_h) // 2
            card.alpha_composite(txt, (pad + tile + gap, y))
            if sub:
                card.alpha_composite(sub, (pad + tile + gap, y + txt.height + 6))
            rows.append(card)
        heading = self.text(s['heading'], cv, 84, 800, max_h=260, min_size=56) if s.get('heading') else None
        return dict(rows=rows, heading=heading)

    def texts(self):
        return [self.spec.get('heading')] + [x for it in self.spec['items'] for x in (it['text'], it.get('sub'))]

    def ready_at(self):
        return 0.6 + 0.45 * (len(self.spec['items']) - 1) + APPEAR

    def draw(self, img, cv, t, lay):
        items = []
        if lay['heading']:
            items.append((lay['heading'], 0, 0.2))
        for i, row in enumerate(lay['rows']):
            items.append((row, 44 if i == 0 and lay['heading'] else 22, 0.6 + i * 0.45))
        self.stack(img, cv, t, items)


# ------------------------------------------------------------------ quote / stat card
@scene('stat')
class StatScene(Scene):
    """Either a big value (label above, note below) or a quote with an attribution.

    Fields: value, label, note -- or quote, by.
    """
    optional = ('value', 'label', 'note', 'quote', 'by')

    def __init__(self, spec, index, ctx):
        super().__init__(spec, index, ctx)
        if not (spec.get('value') or spec.get('quote')):
            raise SceneError(f'scene {index + 1} (stat): needs value or quote')

    def layout(self, cv):
        s = self.spec
        items = []
        if s.get('quote'):
            items.append((self.text('“', cv, 260, 800, 'accent', leading=0.8), 0))
            items.append((self.text(s['quote'], cv, 80, 600, max_h=cv.safe_h * 0.55, min_size=52,
                                    leading=1.2), 0))
            if s.get('by'):
                items.append((self.text(s['by'], cv, 46, 500, 'muted'), 40))
        else:
            if s.get('label'):
                items.append((self.text(s['label'], cv, 62, 600, 'muted', max_h=200), 0))
            items.append((self.text(s['value'], cv, 170, 800, 'accent', max_h=cv.safe_h * 0.45,
                                    min_size=80, leading=1.05), 30))
            if s.get('note'):
                items.append((self.text(s['note'], cv, 54, 500, max_h=220, leading=1.25), 40))
        items[0] = (items[0][0], 0)
        return dict(items=items)

    def texts(self):
        s = self.spec
        return [s.get('quote'), s.get('by')] if s.get('quote') else [s.get('label'), s.get('value'), s.get('note')]

    def ready_at(self):
        s = self.spec
        n = 2 + bool(s.get('by')) if s.get('quote') else 1 + bool(s.get('label')) + bool(s.get('note'))
        return _stack_ready(n, 0.35)

    def draw(self, img, cv, t, lay):
        self.stack(img, cv, t, lay['items'], step=0.35)


# ------------------------------------------------------------------ countdown
@scene('countdown')
class CountdownScene(Scene):
    """"N days to early access" inside a ring that draws itself in.

    Fields: days (fixed; otherwise computed from config's early-access date at render time),
    label, note. Once the date has passed it shows `open_text` instead.
    """
    optional = ('days', 'label', 'note', 'open_text')

    def layout(self, cv):
        s = self.spec
        days = int(s['days']) if s.get('days') is not None else self.ctx['days_to_early_access']
        r = int(min(cv.safe_w, cv.safe_h * 0.5) * 0.42)
        if days <= 0:
            big = self.text(s.get('open_text', 'Early access is open'), cv, 120, 800, 'accent',
                            width=r * 1.6, max_h=r * 1.4, min_size=56)
            label = None
        else:
            big = self.text(str(days), cv, 330, 800, 'accent', width=r * 1.5, max_h=r * 1.1, min_size=80,
                            leading=1.0)
            default = 'day to early access' if days == 1 else 'days to early access'
            label = self.text(s.get('label', default), cv, 76, 700, max_h=240, min_size=52)
        note = self.text(s['note'], cv, 52, 500, 'muted', max_h=200, leading=1.25) if s.get('note') else None
        return dict(big=big, label=label, note=note, r=r)

    def texts(self):
        s = self.spec
        return [s.get('label', 'days to early access'), s.get('note'), '0']   # the number reads as a word

    def ready_at(self):
        return (1.3 if self.spec.get('note') else 0.9) + APPEAR

    def draw(self, img, cv, t, lay):
        r = lay['r']
        gap1, gap2 = 56, 30
        total = 2 * r + (gap1 + lay['label'].height if lay['label'] else 0) + (
            gap2 + lay['note'].height if lay['note'] else 0)
        top = cv.cy - total / 2
        k_ring = appear(t, 0.2, 0.4)
        progress = round(ease_in_out((t - 0.3) / 1.6) * 120) / 120
        rl = ring(r, 16, tuple(self.th['accent']), progress, tuple(self.th['card']))
        place(img, rl, cv.cx, top + r, k_ring)
        k = appear(t, 0.5)
        place(img, lay['big'], cv.cx, top + r + (1 - k) * RISE * 0.6, k)
        y = top + 2 * r
        for layer, gap, delay in ((lay['label'], gap1, 0.9), (lay['note'], gap2, 1.3)):
            if layer is None:
                continue
            y += gap
            k = appear(t, delay)
            place(img, layer, cv.cx, y + (1 - k) * RISE, k, anchor='top')
            y += layer.height


# ------------------------------------------------------------------ call to action
@scene('cta')
class CtaScene(Scene):
    """The closing call to action, read from config.yml's `cta` block.

    Fields: headline (optional). With no sign-up URL set it reads "Follow {handle} on
    {platform} for early access". When config sets `signup_url`, `signup_mode: both` adds
    "or sign up at <url>" and `replace` shows only the sign-up URL.
    """
    optional = ('headline',)

    def layout(self, cv):
        cta = self.ctx['config']['cta']
        signup, mode = (cta.get('signup_url') or '').strip(), cta.get('signup_mode', 'both')
        items = [(_logo(int(cv.safe_w * 0.2)), 0)]
        items.append((self.text(self.spec.get('headline', 'Be one of the first'), cv, 92, 800, max_h=260,
                                min_size=60), 48))
        if signup and mode == 'replace':
            items.append((self.text('Sign up for early access at', cv, 54, 500, 'muted'), 44))
            items.append((self.text(signup, cv, 96, 800, 'accent', max_h=220, min_size=48), 16))
        else:
            items.append((self.text('Follow', cv, 56, 500, 'muted'), 44))
            items.append((self.text(cta['handle'], cv, 104, 800, 'accent', max_h=160, min_size=56), 8))
            items.append((self.text(f"on {cta['platform']} for early access", cv, 60, 600, max_h=200), 8))
            items.append((self._pill(cv, cta['profile_url']), 36))
            if signup:
                items.append((self.text(f'or sign up at {signup}', cv, 50, 600, max_h=160, min_size=36), 36))
        return dict(items=items)

    def _pill(self, cv, label):
        txt = self.text(label, cv, 44, 600, 'text', width=cv.safe_w - 80, max_h=80, min_size=30)
        pill = rounded_rect(txt.width + 64, txt.height + 28, (txt.height + 28) // 2, tuple(self.th['card']),
                            tuple(self.th['border']) if self.th['border'] else None, 2).copy()
        pill.alpha_composite(txt, (32, 14))
        return pill

    def texts(self):
        cta = self.ctx['config']['cta']
        signup, mode = (cta.get('signup_url') or '').strip(), cta.get('signup_mode', 'both')
        head = [self.spec.get('headline', 'Be one of the first')]
        if signup and mode == 'replace':
            return head + ['Sign up for early access at', signup]
        follow = ['Follow', cta['handle'], f"on {cta['platform']} for early access", cta['profile_url']]
        return head + follow + ([f'or sign up at {signup}'] if signup else [])

    def ready_at(self):
        return _stack_ready(1 + len(self.texts()), 0.22)   # the logo, then a line per text

    def draw(self, img, cv, t, lay):
        self.stack(img, cv, t, lay['items'], step=0.22)


# ------------------------------------------------------------------ screenshot (slice b)
@scene('screenshot')
class ScreenshotScene(Scene):
    """A phone frame showing an app screenshot, with a caption above. STUB for slice a.

    Interface (stable): image (path, relative to the post file), caption, sub, focus [x, y]
    (fractions of the image for the crop centre, default [0.5, 0]). Slice b implements it
    properly; until then this is a static frame, with a placeholder screen when no image is
    given.
    """
    required = ('caption',)
    optional = ('image', 'sub', 'focus')
    default_bg = 'cream'

    def layout(self, cv):
        s = self.spec
        cap = self.text(s['caption'], cv, 80, 800, max_h=cv.safe_h * 0.22, min_size=52)
        sub = self.text(s['sub'], cv, 46, 500, 'muted', max_h=140) if s.get('sub') else None
        phone_h = int(cv.safe_h - cap.height - (sub.height + 20 if sub else 0) - 60)
        phone_w = int(phone_h * 0.49)
        bezel = 18
        phone = rounded_rect(phone_w, phone_h, 64, tuple(palette()['plum'])).copy()
        sw, sh = phone_w - 2 * bezel, phone_h - 2 * bezel
        if s.get('image'):
            src = Image.open(Path(self.ctx['post_dir']) / s['image']).convert('RGB')
            screen = ImageOps.fit(src, (sw, sh), Image.LANCZOS, centering=tuple(s.get('focus', (0.5, 0.0))))
        else:
            screen = Image.new('RGBA', (sw, sh), tuple(palette()['sand']) + (255,))
            place(screen, self.text('screenshot', cv, 40, 500, 'muted', width=sw), sw / 2, sh / 2)
            screen = screen.convert('RGB')
        mask = rounded_rect(sw, sh, 48, (255, 255, 255)).getchannel('A')
        phone.paste(screen, (bezel, bezel), mask)
        return dict(cap=cap, sub=sub, phone=phone)

    def texts(self):
        return [self.spec['caption'], self.spec.get('sub')]

    def ready_at(self):
        return 0.7 + APPEAR   # the phone eases in last

    def draw(self, img, cv, t, lay):
        items = [(lay['cap'], 0)]
        if lay['sub']:
            items.append((lay['sub'], 20))
        items.append((lay['phone'], 60, 0.7))
        self.stack(img, cv, t, items)


def build_scene(spec, index, ctx):
    kind = spec.get('type')
    if kind not in SCENES:
        raise SceneError(f'scene {index + 1}: unknown type "{kind}"; choose from {sorted(SCENES)}')
    return SCENES[kind](spec, index, ctx)

