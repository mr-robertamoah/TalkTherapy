#!/usr/bin/env python3
"""Rebuild the brand kit's images from public/favicon.svg, Figtree and palette.yml.

    python3 marketing/social/brand/make_brand.py

Writes logo-mark.png, wordmark-on-light.png, wordmark-on-plum.png, lockup-on-plum.png and
palette.png next to this file, and prints the palette's text contrast ratios.
"""
import sys
from pathlib import Path

HERE = Path(__file__).resolve().parent
sys.path.insert(0, str(HERE.parent))

from PIL import Image, ImageDraw  # noqa: E402

from tt_social.brand import font, palette, render_logo_svg, tagline, wordmark_text  # noqa: E402

TEXT_PAIRS = [('cream', 'plum'), ('amber', 'plum'), ('mist', 'plum'), ('amber', 'plum_soft'),
              ('cream', 'plum_soft'), ('plum', 'cream'), ('ink_soft', 'cream'), ('amber_deep', 'cream'),
              ('plum', 'amber')]


def luminance(rgb):
    c = [v / 255 for v in rgb]
    c = [v / 12.92 if v <= 0.04045 else ((v + 0.055) / 1.055) ** 2.4 for v in c]
    return 0.2126 * c[0] + 0.7152 * c[1] + 0.0722 * c[2]


def contrast(a, b):
    hi, lo = sorted([luminance(a), luminance(b)], reverse=True)
    return (hi + 0.05) / (lo + 0.05)


def wordmark(color, size=200):
    f = font(size, 800)
    l, t, r, b = f.getbbox(wordmark_text())
    im = Image.new('RGBA', (r - l + 40, b - t + 40), (0, 0, 0, 0))
    ImageDraw.Draw(im).text((20 - l, 20 - t), wordmark_text(), font=f, fill=color + (255,))
    return im


def main():
    p = palette()
    mark, source = render_logo_svg(1024)
    mark.save(HERE / 'logo-mark.png')
    print(f'logo-mark.png rendered with {source}')

    wordmark(p['plum']).save(HERE / 'wordmark-on-light.png')
    wordmark(p['cream']).save(HERE / 'wordmark-on-plum.png')

    # lockup: mark, wordmark and tagline on plum (a ready-made profile/cover image)
    lock = Image.new('RGBA', (1600, 900), p['plum'] + (255,))
    m = mark.resize((300, round(mark.height * 300 / mark.width)), Image.LANCZOS)
    lock.alpha_composite(m, (800 - m.width // 2, 130))
    wm = wordmark(p['cream'], 150)
    lock.alpha_composite(wm, (800 - wm.width // 2, 470))
    d = ImageDraw.Draw(lock)
    d.text((800, 720), tagline(), font=font(64, 500), fill=p['amber'], anchor='mm')
    lock.convert('RGB').save(HERE / 'lockup-on-plum.png')

    # palette sheet
    names = list(p)
    sheet = Image.new('RGB', (1600, 140 + 120 * len(names)), p['cream'])
    d = ImageDraw.Draw(sheet)
    d.text((60, 50), 'TalkTherapy palette', font=font(56, 800), fill=p['plum'])
    for i, name in enumerate(names):
        y = 140 + i * 120
        d.rounded_rectangle((60, y, 260, y + 96), radius=18, fill=p[name], outline=p['sand'], width=2)
        hexv = '#%02X%02X%02X' % p[name]
        d.text((300, y + 20), name, font=font(40, 700), fill=p['plum'])
        d.text((300, y + 66), hexv, font=font(30, 500), fill=p['ink_soft'])
    sheet.save(HERE / 'palette.png')

    print('Text contrast (WCAG 2.x; 4.5 normal text, 3.0 large text):')
    for fg, bg in TEXT_PAIRS:
        print(f'  {fg:>10} on {bg:<10} {contrast(p[fg], p[bg]):5.1f} : 1')


if __name__ == '__main__':
    main()
