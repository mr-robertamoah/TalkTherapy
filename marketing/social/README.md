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
python3 build.py posts/001-intro.yml --music-style lofi_warm  # try the post with another music style
```

Each post goes to `output/<post-name>/` (git-ignored -- never commit renders):

- `<post-name>.mp4` -- the video;
- `stills/<post-name>-<scene number>-<type>.png` -- 1080x1920 stills, and `...-4x5.png`
  (1080x1350, for a feed post) where a scene asks for one;
- `caption.txt` -- the post's suggested caption text, with the template variables filled in;
- `cover.png` -- the post's cover (preview) image, 1080x1920. See "The cover".

A 45-second post takes about a minute and a half to render.

## Adding a post

Copy one in `posts/` and edit it. A post is a title, an optional social caption and a list of
scenes. Each scene lasts as long as its text needs to be read (see "Reading time"); the video's
length is the scenes' lengths minus the cross-fades between them.

```yaml
title: Countdown to early access      # for the console output only
caption: |                            # written to caption.txt
  {days_to_early_access} days until early access. Follow {handle} to be one of the first.
crossfade: 0.8                        # optional, seconds (default 0.8)
end_fade: 1.0                         # optional: the last scene fades to plum
music: {style: gentle_keys}           # optional, overrides config.yml's music block (see Music)
scenes:
  - type: caption
    bg: cream                         # cream or plum
    text: Some things are hard to say out loud.
    sub: That's okay.
    duration: 8                       # optional minimum in seconds; normally leave it out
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
shorten it. Keep lines short: every word adds 0.4 s to the video.

### Reading time

Nobody should have to pause the video to finish a caption. So the generator sets each scene's
length itself: it waits until the scene's last line has eased in, keeps everything fully on screen
for **1 second plus 0.4 seconds a word** (never less than 2 seconds), and only then starts the
cross-fade to the next scene (or, for the last scene, the end fade). A 9-word caption stays readable
for about 4.6 s. The numbers live in `config.yml` under `reading:` (a post can override them), and
a scene's `duration` can only make it longer, for a deliberate pause.

Check a post without rendering it:

```
python3 build.py posts/004-okay-to-talk.yml --timing
```

prints each scene's word count, how long it stays readable and how long it lasts. Long videos are
a sign of too many words: cut words rather than lowering the reading time.

### Template variables

Any text can use: `{early_access}` (1 February 2027), `{full_launch}` (April 2027),
`{days_to_early_access}`, `{handle}`, `{platform}`, `{profile_url}`, `{signup_url}`,
`{tagline}`. They come from `config.yml` and the brand kit, so a date or handle changes in one
place.

### The about scene

Every post gets `config.yml`'s `about` scene (what TalkTherapy is) after its first scene, its hook,
so someone who finds one video on its own knows what it's about. Change the wording there once and
every post picks it up. A post leaves it out with `about: false` (the intro, which is already about
TalkTherapy, and 002-004, posted before it existed); `about.after` moves it.

### The cover

Every post gets `cover.png`, the image to set as the video's cover, so TalkTherapy videos are easy
to spot on the profile grid. The design is the same every time (plum background, the logo and
wordmark at the top, an amber card with the headline, "No. 007" under it, the tagline at the
bottom); only the headline and the number change. The headline is the post's `cover` text, else its
`title`; the number comes from the file name:

```yaml
cover:
  text: When the holidays are hard   # short: 3 to 6 words read best on a small tile
```

Everything sits inside the middle 1080x1440 (3:4), which is what TikTok's and Instagram's profile
grids show, so nothing is cut off there. The design lives in `tt_social/cover.py`; change it there
once, never per post. `--stills-only` writes the cover too.

When posting, choose the cover and upload `cover.png` (TikTok: "Edit cover" / "Select cover"; on
TikTok Studio on the web you can upload an image).

### The corner label

With `label: true` in `config.yml`, every scene except `title` and `cta` (which show the brand
already) has the small logo and "TalkTherapy" at the top-left of the safe area, so someone who joins
halfway still sees whose video it is. A post turns it off with `label: false` (001-004 do: posted
before it existed).

### Writing for this audience

- Open with a hook that sells: the post's topic as the viewer's own question, tied to how they
  feel ("Who will I actually be talking to when I feel depressed?").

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

Every render generates its own music in `tt_social/music.py` (instrument voices in
`tt_social/instruments.py`): all synthesised in numpy, no samples, no downloads, nothing to license.
There are several styles, each with its own instruments, key, chords, tempo and rhythm:

| style | mood | tempo | key and chords (seed 7) | instruments |
|---|---|---|---|---|
| `warm_pads` | warm, calm (the intro's track) | 76 | C major: Cmaj7 Am7 Fmaj7 G6, two bars each | detuned pads, sine bass, soft sine plucks; no drums |
| `gentle_keys` | warm, tender | 64 | F major: Fmaj9 Dm9 Bbmaj7 C9sus4 | felt piano (rolled chords, left hand, melody), a faint pad; no drums |
| `soft_guitar` | warm, open | 84 | G major: G Em7 Cadd9 D | fingerpicked plucked-string guitar (Karplus-Strong), soft bass, a high guitar melody from the second pass; no drums |
| `lofi_warm` | warm, relaxed | 80, swung | Bb major: Ebmaj9 Dm7 Cm9 F13 | mellow electric piano, sub bass, brushed swung beat, vinyl hiss, crackle and wobble, rolled-off top |
| `ambient_bells` | warm, spacious | 60 | E major: Emaj7 C#m7 Amaj7 B6sus, two bars each | soft mallet bells, slow bowed pad, deep bass, a big reverb; no drums |
| `bright_walkthrough` | bright, friendly | 104 | D major: D A Bm G | marimba arpeggios, plucky synth bass and hook, light kick, claps, shaker |
| `uplift_pop` | bright, driving but warm | 112 | A major: A E F#m D | strummed acoustic-ish plucks, four-on-the-floor kick, claps, off-beat hats, pulsing bass, a plucked hook |

Chords change every bar unless the table says otherwise. Each melody is written once per pass of
the chords and repeated with small changes, so it sounds like a tune rather than noodling.

**Choosing a style.** Set it in the post:

```yaml
music: {style: soft_guitar}       # one style
music: {style: walkthrough}       # the next of config.yml's walkthrough_style list
```

- Without a `style`, a post gets the next of `music.warm_styles` in `config.yml` by its number
  (`001` the first, `002` the second, ...), so consecutive posts never share a track. A post file
  without a number rotates by its title instead.
- **Walkthrough and journey posts** (the app-screenshot posts in `CALENDAR.md`, e.g. 011 "Your
  journey: finding support" and 020 "Getting started in 3 steps") should set `style: walkthrough`
  or name a bright style. The bright styles are never picked automatically.
- `seed` changes the tune: 7 (the default) plays each style's signature chords and melody, as in the
  table; other numbers pick other chord orders, picking patterns and melodies. When the rotation
  comes round to a style again, the seed moves on by one automatically, so its second turn plays a
  different tune. A seed set in the post itself is used as is.
- `bpm` overrides a style's tempo; `fade_in` / `fade_out` (seconds, default 2.5 / 3) the fades.
- `--music-style <name>` on the command line overrides every post's style, to audition one.

**Loudness.** Each track is mastered the same way: a gentle soft-knee RMS compressor (about
2 dB, slow, so nothing pumps), gain to the `music.loudness` target, then a lookahead peak limiter
(it only touches the odd drum hit) and the fades. The default is **-10 LUFS** integrated, loud
enough to hear clearly on a phone: the user asked for louder on 2026-12-06, twice, and the
previous version was -12.2 LUFS. -14 is the usual streaming level if a post should be quieter.
The WAV's true peak is held at -1.5 dBFS (`peak`), so after AAC encoding the MP4 peaks at about
-1 dBFS. The console prints each render's loudness and true peak; to measure a file yourself:

```bash
ffmpeg -nostats -i output/001-intro/001-intro.mp4 -af ebur128=peak=true,volumedetect -f null -
```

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
- `tt_social/music.py` -- the music styles, style selection and mastering (loudness).
- `tt_social/instruments.py` -- the synthesised instrument voices and drum hits.
