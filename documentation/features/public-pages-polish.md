# Public pages polish (SCRUM-528, UI-19)

## What was built

- **Find therapy** (`/public-therapies`): if the list can't be fetched, a red notice says so with a **Retry** button
  (it used to show "No public therapies available" as if there were none). "Load more" uses the shared button style
  with a spinner, and the cards already shown stay visible while the next page loads.
- **About** (`/about`): the endlessly bouncing arrow and the floating, pulsing and spinning background shapes are
  gone. The one-time fade-in on load is kept, but not for anyone whose system asks for reduced motion.
- **Auth pages** (Log in, Register, Forgot password, Reset password, Verify email, Confirm password): each has an
  `<h1>`. The page frame (`GuestLayout`) has a footer with Home, About and **Privacy** links. On Log in, the links and
  the button wrap onto two lines on a phone instead of squeezing into one row.
- **Home** (`/`), signed out: a card at the top with the heading "A safe place to talk." and one line saying what
  TalkTherapy is. The Public Therapies / Public Group Therapies / Posts titles are translatable.
- **Removed**: Breeze's unused `Welcome.vue` page and the public `/testing` route (now 404).

## How to try it

No seeded account is needed for most of this -- use a signed-out browser.

1. `/` signed out: the "A safe place to talk." card is first on the page; sign in and it's gone.
2. `/public-therapies`: cards load. Click **Load more** -- the existing cards stay, the button shows a spinner. To see
   the error: in DevTools, set the network to Offline (or block `/api/therapies/public*`) and reload, or click Load
   more -- a red notice with **Retry**; go back online and click Retry, the list loads.
3. `/about`: nothing keeps moving once the page has loaded. Turn on reduced motion (DevTools > Rendering > Emulate
   CSS prefers-reduced-motion: reduce, or the OS setting) and reload -- no fade-in either, all content visible
   at once.
4. `/login`, `/register`, `/forgot-password`: a heading at the top of the card; a footer under it with Home / About /
   Privacy; Privacy opens `/privacy`. At 390px wide, on `/login` the two links sit on one line and **Log in** is a
   full-width button under them.
5. `/testing` returns 404.

## Test data

- Signed out: no account needed for steps 1-5.
- Signed in (to check the home card disappears, and the confirm-password / verify-email headings): any seeded
  account in `documentation/seeded-data.md`, e.g. `unverified_email_demo` / `password` sees the Verify email page at
  `/verify-email`. Reset password: request a link from `/forgot-password` for a seeded account's email and open it
  from Mailpit (http://localhost:8027).
