"""The cover (preview) image: one fixed design for every post, so TalkTherapy videos are easy to
spot on a profile grid (user, 2026-12-20). Only the headline and the post number change.

Layout, 1080x1920, everything inside the centre 1080x1440 (3:4) that TikTok's and Instagram's
profile grids show:
  - plum background;
  - the logo mark and "TalkTherapy" at the top;
  - a solid amber card with the post's headline in plum (cover.text, else the post's title);
  - the post number ("No. 007") under the card;
  - the tagline at the bottom.
Flat and solid, like the rest of the brand: no gradients, blur or photos.
"""
from PIL import Image, ImageDraw

from .brand import font, palette, tagline, wordmark_text
from .render import place, rounded_rect, text_layer
from .scenes import _logo

W, H = 1080, 1920
GRID = (240, 1680)        # the 3:4 band a profile grid shows (y from, y to)
CARD = (90, 990)          # the amber card's x range
CARD_MAX_H = 760


def _brand_row(pal):
    """Logo mark + wordmark side by side, as one layer."""
    mark = _logo(120)
    word = text_layer(wordmark_text(), pal['cream'], 700, 140, 84, 60, 800)
    gap = 28
    w = mark.width + gap + word.width
    h = max(mark.height, word.height)
    row = Image.new('RGBA', (w, h), (0, 0, 0, 0))
    row.alpha_composite(mark, (0, (h - mark.height) // 2))
    row.alpha_composite(word, (mark.width + gap, (h - word.height) // 2))
    return row


def render_cover(headline, number=None):
    pal = palette()
    img = Image.new('RGBA', (W, H), pal['plum'] + (255,))
    top, bottom = GRID

    brand = _brand_row(pal)
    place(img, brand, W / 2, top + 90, anchor='top')

    # The headline decides the card's height (within limits), and the card sits in the middle.
    pad = 70
    text = text_layer(headline, pal['plum'], CARD[1] - CARD[0] - 2 * pad, CARD_MAX_H - 2 * pad, 128, 64, 800)
    card_h = min(CARD_MAX_H, max(520, text.height + 2 * pad))
    card = rounded_rect(CARD[1] - CARD[0], card_h, 48, pal['amber'])
    mid = (top + bottom) / 2 + 10
    place(img, card, W / 2, mid)
    place(img, text, W / 2, mid)

    if number:
        pill_text = text_layer(f'No. {number}', pal['amber'], 600, 80, 46, 36, 700)
        pill = rounded_rect(pill_text.width + 56, pill_text.height + 24, (pill_text.height + 24) // 2, pal['plum_soft'])
        y = mid + card_h / 2 + 50
        place(img, pill, W / 2, y + pill.height / 2)
        place(img, pill_text, W / 2, y + pill.height / 2)

    line = text_layer(tagline(), pal['mist'], 900, 80, 54, 40, 500)
    place(img, line, W / 2, bottom - 110 - line.height / 2)

    # A thin amber rule at the very bottom of the grid band, the same on every cover.
    d = ImageDraw.Draw(img)
    d.rectangle([W / 2 - 70, bottom - 60, W / 2 + 70, bottom - 50], fill=pal['amber'])
    return img.convert('RGB')
