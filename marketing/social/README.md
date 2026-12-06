# TalkTherapy social content generator

Turns a short YAML file into a vertical video for TikTok, Reels and Shorts (1080x1920, 30 fps,
H.264 + AAC, ready to upload), plus PNG stills of chosen scenes. Everything is drawn in code
(Pillow + numpy) and the background music is generated too, so there are no stock assets or
licences to track beyond the Figtree font (OFL, included).

The tone is warm, plain and judgement-free: many people who need TalkTherapy are wary of opening
up, so posts reassure rather than sell. Every post must work with the sound off -- the words are
on screen, large, and stay inside the area the apps' own buttons don't cover.

## Setup

Python 3.10+ and ffmpeg (`/usr/bin/ffmpeg` or on your `PATH`).

```bash
pip install --user -r marketing/social/requirements.txt
```

## Rendering

```bash
cd marketing/social
python3 build.py posts/001-intro.yml                  # video + stills
python3 build.py posts/001-intro.yml --stills-only    # stills only (seconds, not a minute)
python3 build.py posts/*.yml --out ~/Desktop/social   # several posts, another folder
python3 build.py posts/002-countdown.yml --today 2027-01-25   # preview another day's countdown
```

Each post goes to `output/<post-name>/` (git-ignored -- never commit renders):

- `<post-name>.mp4` -- the video;
- `stills/<post-name>-<scene number>-<type>.png` -- 1080x1920 stills, and `...-4x5.png`
  (1080x1350, for a feed post) where a scene asks for one;
- `caption.txt` -- the post's suggested caption text, with the template variables filled in.

A 45-second post takes about a minute and a half to render.

## Adding a post

Copy one in `posts/` and edit it. A post is a title, an optional social caption and a list of
scenes; the video's length is the scenes' durations minus the cross-fades between them.

```yaml
title: Countdown to early access      # for the console output only
caption: |                            # written to caption.txt
  {days_to_early_access} days until early access. Follow {handle} to be one of the first.
crossfade: 0.8                        # optional, seconds (default 0.8)
end_fade: 1.0                         # optional: the last scene fades to plum
music: {bpm: 72}                      # optional, overrides config.yml's music block
scenes:
  - type: caption
    bg: cream                         # cream or plum
    text: Some things are hard to say out loud.
    sub: That's okay.
    duration: 4.6                     # seconds (default 4)
    still: true                       # save a PNG when the scene has settled (or a time in seconds)
    still_4x5: true                   # also save a 1080x1350 version of that moment
```

### Scene types

| type | fields | notes |
|---|---|---|
| `title` | `title`, `tagline`, `kicker`, `logo` (all optional) | Logo mark, wordmark and tagline by default. |
| `caption` | `text` (required), `sub`, `size` | Big caption; `size` caps the font size (default 112). |
| `features` | `heading`, `items` (required, up to 5: `icon`, `text`, `sub`) | Icons: chat, video, people, person, pin, mask, list, shield, heart, hand, building, calendar, check. Drawn with shapes, no emoji fonts. |
| `stat` | `value` + `label`, `note` -- or `quote` + `by` | A big date/number, or a quote. |
| `countdown` | `days`, `label`, `note`, `open_text` (all optional) | Days to early access, worked out from `config.yml` on the day you render unless `days` is set. Shows `open_text` once the date has passed. |
| `cta` | `headline` | Reads the handle, platform and sign-up URL from `config.yml`. |
| `screenshot` | `caption` (required), `image`, `sub`, `focus` | **Stub** (slice b): a static phone frame with the image cropped into it, or a placeholder screen. |

Text auto-fits: it wraps evenly and steps the size down until it fits its box. If a caption is
still too long at the smallest size, it overflows visibly in the stills, which is the hint to
shorten it. Keep lines short; a caption should be readable in the scene's duration.

### Template variables

Any text can use: `{early_access}` (1 February 2027), `{full_launch}` (April 2027),
`{days_to_early_access}`, `{handle}`, `{platform}`, `{profile_url}`, `{signup_url}`,
`{tagline}`. They come from `config.yml` and the brand kit, so a date or handle changes in one
place.

### Writing for this audience

- Warm, plain, short lines. "It's okay" before "sign up". No hype, no urgency tricks.
- Only claim what the app really does today; check the code or `documentation/features/` first.
  Don't claim session recording (off until legal review), other languages (not launched),
  anything clinical or diagnostic, "24/7" or any response time.
- The urgent-help button is not an emergency service: say so, or point to the local emergency
  number, whenever it's mentioned.

## Switching the CTA

`config.yml`'s `cta` block drives every `cta` scene:

- Today: `Follow @mr_robertamoah on TikTok for early access`, with `tiktok.com/@mr_robertamoah`.
- When the sign-up page exists, set `signup_url` (without `https://`). With `signup_mode: both`
  the card adds "or sign up at <url>"; with `signup_mode: replace` it shows only
  "Sign up for early access at <url>".
- A new handle or platform is a change to `handle`, `platform` and `profile_url`.

Re-render the posts after changing it.

## The brand kit (`brand/`)

| file | what |
|---|---|
| `palette.yml` | Colours (with contrast ratios), the tagline and the wordmark text. The generator reads it. |
| `logo-mark.png` | The favicon's "T" mark (`public/favicon.svg`) at 1024px. |
| `wordmark-on-light.png`, `wordmark-on-plum.png` | "TalkTherapy" in Figtree ExtraBold. |
| `lockup-on-plum.png` | Mark, wordmark and tagline together (a profile or cover image). |
| `palette.png` | A swatch sheet. |
| `fonts/` | Figtree (variable, weights 300-900) from Google Fonts, with its OFL licence. |
| `make_brand.py` | Rebuilds the images above and prints the contrast ratios. |

- **Primary:** plum `#271424`, the favicon's own colour. Used as the dark background.
- **Accent:** amber `#FCD34D` (Tailwind amber-300) -- warm and soft, 12:1 on plum. On light
  backgrounds accent text uses amber-800 `#92400E` (6.8:1 on cream).
- **Neutrals:** cream `#FFFBEB` (amber-50) as the off-white background, white cards with a
  stone-200 `#E7E5E4` border, stone-300 `#D6D3D1` for muted text on plum and stone-600 `#57534E`
  on cream. `plum_soft` `#3B2238` is a lighter plum for flat cards on plum.
- **Tagline:** "A safe place to talk."
- **Type:** Figtree, the app's own font -- ExtraBold for captions, SemiBold/Medium for smaller lines.
- **Style:** flat, solid shapes and cards; no glass, blur, gradients or white flashes (see
  `.claude/skills/frontend-design/SKILL.md`).

The logo mark is rendered with cairosvg if it's installed, else Inkscape, else it falls back to
`public/icon-512.png`. Run `python3 brand/make_brand.py` after changing the palette or the favicon.

## Music

Generated by `tt_social/music.py` for each render: soft detuned pads on a slow Cmaj7 - Am7 -
Fmaj7 - G6 loop at 76 bpm, a quiet sine bass, gentle plucked arpeggios from the second chord, a
little reverb, and long fades in and out. No drums. It peaks around -1.4 dBFS (mean about
-13 dB): loud enough to hear clearly on a phone, but still the same calm track (the user asked
for it louder on 2026-12-06; it used to peak at -10 dBFS). Change `bpm`, `volume` or `seed` in `config.yml`
or per post.

## Code layout

- `build.py` -- the command line.
- `tt_social/post.py` -- loads a post, fills template variables, runs the timeline (scene
  hand-overs, the fade to plum), saves stills and pipes frames to ffmpeg.
- `tt_social/scenes.py` -- the scene library. A new scene type is a `Scene` subclass with
  `@scene('name')`, its `required`/`optional` fields, a `layout()` that builds its layers once per
  output size and a `draw()` that places them for a moment `t`.
- `tt_social/render.py` -- easing, auto-fitting text, compositing, flat shapes and the icons, and
  the safe areas (`VERTICAL`: x 90-940, y 220-1540, clear of the TikTok/Reels top bar, caption
  and button rail; `PORTRAIT` for 4:5).
- `tt_social/brand.py` -- palette, Figtree at any weight, the logo mark.
- `tt_social/music.py` -- the music.
