"""Brand kit access: palette, Figtree at any weight, the logo mark."""
import shutil
import subprocess
from functools import lru_cache
from pathlib import Path

import yaml
from PIL import Image, ImageFont

SOCIAL = Path(__file__).resolve().parent.parent          # marketing/social
BRAND = SOCIAL / 'brand'
REPO = SOCIAL.parent.parent                               # repository root
FONT_PATH = BRAND / 'fonts' / 'Figtree-VariableFont_wght.ttf'
FAVICON_SVG = REPO / 'public' / 'favicon.svg'
ICON_PNG = REPO / 'public' / 'icon-512.png'
LOGO_MARK = BRAND / 'logo-mark.png'


def hex_rgb(value):
    value = value.lstrip('#')
    return tuple(int(value[i:i + 2], 16) for i in (0, 2, 4))


@lru_cache(maxsize=1)
def brand_data():
    with open(BRAND / 'palette.yml', encoding='utf-8') as fh:
        return yaml.safe_load(fh)


@lru_cache(maxsize=1)
def palette():
    """Colour name -> (r, g, b)."""
    return {name: hex_rgb(value) for name, value in brand_data()['colors'].items()}


def tagline():
    return brand_data()['tagline']


def wordmark_text():
    return brand_data()['wordmark']


@lru_cache(maxsize=256)
def font(size, weight=400):
    """Figtree (variable, 300-900) at the given pixel size and weight."""
    f = ImageFont.truetype(str(FONT_PATH), max(8, int(size)))
    f.set_variation_by_axes([max(300, min(900, weight))])
    return f


def render_logo_svg(width):
    """The favicon's "T" mark rendered from SVG: cairosvg, then Inkscape, else the 512 icon."""
    try:
        import cairosvg  # optional
        from io import BytesIO
        png = cairosvg.svg2png(url=str(FAVICON_SVG), output_width=width)
        return Image.open(BytesIO(png)).convert('RGBA'), 'cairosvg'
    except ImportError:
        pass
    inkscape = shutil.which('inkscape')
    if inkscape:
        out = BRAND / '.logo-render.png'
        subprocess.run([inkscape, str(FAVICON_SVG), '--export-type=png', f'--export-filename={out}',
                        f'--export-width={width}'], check=True, capture_output=True)
        im = Image.open(out).convert('RGBA')
        out.unlink()
        return im, 'inkscape'
    im = Image.open(ICON_PNG).convert('RGBA')
    return im.resize((width, round(im.height * width / im.width)), Image.LANCZOS), 'icon-512.png'


@lru_cache(maxsize=1)
def logo_mark():
    """The committed brand-kit logo mark; rendered on the fly if the kit hasn't been built."""
    if LOGO_MARK.exists():
        return Image.open(LOGO_MARK).convert('RGBA')
    return render_logo_svg(1024)[0]
