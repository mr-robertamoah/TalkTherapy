# TalkTherapy social content calendar (SCRUM-503)

Two videos a week, every **Tuesday and Friday**, from the intro (posted Sunday 6 December 2026) up to early access on
**Monday 1 February 2027** and on to the full launch in **April 2027**.

## How we work, week by week

- **Make each week's two videos ahead.** By the weekend before, write the post files (`posts/NNN-*.yml`), render them,
  review the stills and caption together, then post on Tuesday and Friday. Don't build posts further ahead than that:
  the plan below can change as the community responds.
- **Build a tool only when a video first needs it.** Screenshots of the real app (the capture script and the phone-frame
  scene, slice b) are first needed for the client journey on 5 January, so they are built the week before. Everything
  until then is graphics-only, made with what we already have.
- **Honest claims only.** Before writing a post, check the feature exists and is switched on in
  `documentation/features/`. Not to be advertised until they're live: session recording, languages other than English,
  anything clinical or diagnostic, "24/7" or response times. "I need help now" always comes with "In danger? Call your
  local emergency number."
- **Warm and friendly.** People are often reluctant to be open about this. Gentle, plain, judgement-free; never hype.
- **Call to action:** "Follow @mr_robertamoah on TikTok for early access" until the sign-up link exists, then set
  `cta.signup_url` in `config.yml`.
- **Real people.** Quotes, stories or counsellor spotlights only with the person's written consent, and never anything
  that identifies a client.
- **Music varies.** Graphics posts get a warm style automatically, a different one from the post before (the intro
  keeps `warm_pads`). **Walkthrough and journey posts** -- the ones marked "App screenshots" below, starting with
  011 "Your journey: finding support" -- set `music: {style: walkthrough}` (or name `bright_walkthrough` or
  `uplift_pop`) for a brighter, upbeat track. See README.md, "Music".
- **Every video stands on its own (from 005).** Most viewers find one video, not the series. So each one opens with a
  **hook that sells**: the topic as the viewer's own question, tied to how they feel ("Who will I actually be talking
  to when I feel depressed?"). Then config.yml's shared **about** scene says what TalkTherapy is (logo, name, "Talk to a
  verified counsellor, by chat or call."), added automatically after the hook; only then the topic. Captions open the
  same way: the hook, then one line on what TalkTherapy is. A small logo + "TalkTherapy" label sits in the top-left corner
  throughout (`label:` in `config.yml`).
- **Every caption must be readable without pausing.** The generator lengthens scenes to fit their words
  (README.md, "Reading time"); check with `--timing` and cut words if a video runs long.
- **Every post has a cover** (`cover.png`, from 20 Dec): one fixed design, so the videos stand out on the profile
  grid; only the headline (`cover.text`) and the number change. Upload it as the cover when posting.
- Videos and stills stay on your machine (`output/` is gitignored); only the post files go in git.

Status: `posted`, `ready` (rendered, reviewed), `planned`.

## Before early access (to Monday 1 February 2027)

| # | Date | Post | Visuals | Notes | Status |
|---|---|---|---|---|---|
| 001 | Sun 6 Dec | **What is TalkTherapy?** The intro: hard to say out loud, verified counsellors, talk your way, you stay in control, help now, organisations, early access 1 Feb | Graphics | `posts/001-intro.yml` | posted |
| 003 | Thu 10 Dec | **Why we built TalkTherapy.** Finding someone to talk to shouldn't feel this hard; a safe, private place to start | Graphics | Founder's voice, short; `posts/003-why-we-built.yml`. Moved from Tue 8 Dec (not posted then); re-rendered with the new reading time | ready |
| 004 | Fri 11 Dec | **It's okay to talk.** Myth vs fact: talking to someone doesn't mean something is "wrong" with you | Graphics | Gentle, no statistics unless sourced; `posts/004-okay-to-talk.yml`; re-rendered with the new reading time | ready |
| 005 | Tue 15 Dec | **Who you'll talk to.** Every counsellor is checked before they can take anyone on; verification is renewed | Graphics | Source: `scrum-31-counsellor-verification-renewal.md`; `posts/005-who-youll-talk-to.yml`; re-rendered 15 Dec with the selling hook and the about scene | ready |
| 006 | Fri 18 Dec | **Stay anonymous if you'd rather.** Your name stays hidden from others in your therapy if you choose | Graphics | Source: `scrum-71-anonymity-masking.md`; `posts/006-stay-anonymous.yml`; re-rendered 15 Dec with the selling hook and the about scene | ready |
| 007 | Tue 22 Dec | **When the holidays are hard.** It's okay if this season isn't joyful for you; you're not alone | Graphics | Include the emergency-number line; `posts/007-holidays-are-hard.yml` | ready |
| 008 | Fri 25 Dec | **A short Christmas card.** Warm, wordless-ish, "Thinking of you today" | Graphics | `posts/008-christmas-card.yml`, 22 s: the shared about scene (every video stands alone) runs it past the planned 8–10 s | ready |
| 009 | Tue 29 Dec | **Talk your way.** Chat, video or audio calls, or meet in person (adults); one-to-one or in a group | Graphics | `posts/009-talk-your-way.yml`; build slice b (screenshots) this week | ready |
| 010 | Fri 1 Jan | **This year, talk about it.** New year, gentle start; **31 days** to early access | Graphics + countdown | `posts/010-this-year-talk-about-it.yml`; rendered with `--today 2027-01-01` (31 days) | ready |
| 011 | Tue 5 Jan | **Your journey: finding support.** A client finds a counsellor, starts a therapy, first session | App screenshots | First screenshot post (slice b) | planned |
| 012 | Fri 8 Jan | **You can see what we hold about you.** "What we hold about you" and downloading a copy | App screenshots | Source: `scrum-50-your-data.md` | planned |
| 013 | Tue 12 Jan | **Are you a counsellor?** How counsellors join, get verified and find people who've asked for help (incl. "open to offers") | App screenshots | Invite counsellors to early access | planned |
| 014 | Fri 15 Jan | **Young people and guardians.** Under 18? A guardian stays involved and can see and switch things off | App screenshots | Careful, reassuring wording | planned |
| 015 | Tue 19 Jan | **You don't have to do it alone: groups.** Group therapy with a counsellor; stay anonymous in a group | App screenshots | Source: `scrum-72-group-therapy-membership.md` | planned |
| 016 | Fri 22 Jan | **Your organisation can help.** Workplaces and groups covering their members' sessions | Graphics + screenshots | Source: `scrum-420-retainer-group-billing.md` | planned |
| 017 | Tue 26 Jan | **Your questions answered.** Is it private? Who are the counsellors? What does it cost? | Graphics | Check how pricing works before writing the cost answer | planned |
| 018 | Fri 29 Jan | **3 days to go.** What to expect when early access opens | Countdown | Add the sign-up link if it exists | planned |
| 019 | Mon 1 Feb | **Early access is open.** Launch-day post (extra to the Tue/Fri rhythm) | Graphics | Needs the sign-up link or clear "how to join" | planned |

## Early access (February to the April launch)

| # | Date | Post | Visuals | Notes | Status |
|---|---|---|---|---|---|
| 020 | Tue 2 Feb | **Getting started in 3 steps.** Sign up, tell us what you'd like help with, talk | App screenshots | | planned |
| 021 | Fri 5 Feb | **Keep it private, still get offers.** "Open to offers" for private therapies | App screenshots | Source: `scrum-346-open-to-offers.md` | planned |
| 022 | Tue 9 Feb | **"I need help now", explained.** What it does and doesn't do | Graphics + screenshot | Always with the emergency-number line | planned |
| 023 | Fri 12 Feb | **Love, relationships and you.** Gentle Valentine's-week post | Graphics | | planned |
| 024 | Tue 16 Feb | **Your first session: what to expect.** Calm, practical tips | Graphics | | planned |
| 025 | Fri 19 Feb | **Early users: what you told us.** Feedback and what we changed | Graphics | Only with consent; no client details | planned |
| 026 | Tue 23 Feb | **Meet a counsellor.** Spotlight | Graphics / photo | Only with written consent | planned |
| 027 | Fri 26 Feb | **Journaling between sessions.** | App screenshots | Verify the journal feature first (`journal-days-guardian-ui-notes-export.md`) | planned |
| 028 | Tue 2 Mar | **Guardians: how consent works.** | App screenshots | | planned |
| 029 | Fri 5 Mar | **Stress and pressure.** Gentle, practical | Graphics | | planned |
| 030 | Tue 9 Mar | **Talking about grief.** | Graphics | Very gentle | planned |
| 031 | Fri 12 Mar | **Exam season.** For students and parents | Graphics | | planned |
| 032 | Tue 16 Mar | **Your privacy, in plain words.** | Graphics | Match the privacy page (SCRUM-364 review) | planned |
| 033 | Fri 19 Mar | **Counsellors: grow your practice.** | App screenshots | | planned |
| 034 | Tue 23 Mar | **Full launch is coming.** Countdown starts | Countdown | Confirm the April launch date first | planned |
| 035 | Fri 26 Mar | **What's new since early access.** | Graphics + screenshots | Only features that shipped | planned |
| 036 | Tue 30 Mar | **One week to go.** | Countdown | | planned |
| 037 | April (launch day) | **TalkTherapy is here.** Launch post | Graphics | Date to confirm | planned |

## Open questions to settle as we go

- The exact April launch date (needed by mid-March for the countdown).
- The early-access sign-up link (needed by 26 January at the latest).
- Consent for any real quotes or counsellor spotlights (needed before posts 025 and 026).
