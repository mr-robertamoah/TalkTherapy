#!/usr/bin/env python3
"""Render a TalkTherapy social post (vertical 1080x1920 MP4 at 30 fps, plus PNG stills).

    python3 build.py posts/001-intro.yml                 # video + stills
    python3 build.py posts/001-intro.yml --stills-only   # stills only, seconds not minutes
    python3 build.py posts/*.yml --out /tmp/social        # several posts, another folder
    python3 build.py posts/003-why-we-built.yml --music-style gentle_keys   # try another music style
    python3 build.py posts/*.yml --timing                  # how long each scene's text stays readable

Output goes to marketing/social/output/<post>/ by default (git-ignored).
"""
import argparse
import datetime as dt
import sys
import time
from pathlib import Path

sys.path.insert(0, str(Path(__file__).resolve().parent))

from tt_social.brand import SOCIAL  # noqa: E402
from tt_social.music import STYLES  # noqa: E402
from tt_social.post import Post, load_config  # noqa: E402
from tt_social.scenes import SceneError  # noqa: E402


def main():
    ap = argparse.ArgumentParser(description=__doc__, formatter_class=argparse.RawDescriptionHelpFormatter)
    ap.add_argument('posts', nargs='+', help='post YAML file(s)')
    ap.add_argument('--stills-only', action='store_true', help='render only the PNG stills')
    ap.add_argument('--out', default=str(SOCIAL / 'output'), help='output folder (default: output/)')
    ap.add_argument('--config', default=None, help='config file (default: config.yml)')
    ap.add_argument('--today', default=None,
                    help='pretend today is YYYY-MM-DD (countdowns are computed from it)')
    ap.add_argument('--music-style', default=None, metavar='STYLE',
                    help=f'override the posts\' music style: {", ".join(STYLES)}, or warm / walkthrough')
    ap.add_argument('--timing', action='store_true',
                    help='only print each scene\'s reading time and length, render nothing')
    args = ap.parse_args()

    config = load_config(args.config)
    today = dt.date.fromisoformat(args.today) if args.today else None
    for path in args.posts:
        try:
            post = Post(path, config, today, args.music_style)
        except (SceneError, ValueError) as e:
            sys.exit(f'{path}: {e}')
        started = time.time()
        print(f'{post.slug}: "{post.title}", {len(post.scenes)} scenes, {post.duration:.1f}s')
        for line in post.timing():
            print(f'  {line}')
        if args.timing:
            continue
        for p in post.render(args.out, stills_only=args.stills_only):
            print(f'  wrote {Path(p).resolve()}')
        print(f'  done in {time.time() - started:.0f}s')


if __name__ == '__main__':
    main()
