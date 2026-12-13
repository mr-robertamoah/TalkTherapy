# Calendar: agenda view on phones, accessible controls, open the session (SCRUM-521, UI-12)

## What was built

- **Phone agenda.** Below the `sm` breakpoint (640px) `/counsellor/calendar` shows an agenda list instead of the
  week/month grid: one card per day that has sessions (e.g. "Monday 14 Dec", with a "today" mark), each day's sessions
  in time order as full-width rows. Nothing scrolls sideways at 390px. In the month view the agenda lists only that
  month's days (the grid's dimmed padding days from the weeks around it aren't listed twice). Days without sessions are
  left out; an empty range says "no sessions in this range".
- **Grids from `sm` up.** The week grid (7 columns) and month grid are unchanged in layout, except that a month day
  is no longer capped to a 110px scroll box: the row grows with its sessions, so every one stays visible and
  reachable.
- **Events are buttons.** `CalendarEvent.vue` is a `<button type="button">`: Tab reaches it, Enter/Space opens it, it
  has a visible focus ring, and its accessible name reads e.g. "9:00 AM, Calendar Demo: Morning check-in, Calendar
  Demo Therapy (individual, pending). Open session".
- **Named controls.** The arrows are "Previous week"/"Next week" (or "...month" in the month view); the week/month
  toggle is a labelled group with `aria-pressed`; both filters have visible labels ("Session type", "When") tied to
  their `<select>`s; the range label is `aria-live="polite"` so a screen reader hears the new range after an arrow.
- **Clicking an event opens that session.** It goes to the therapy (or group) page with `?session=<id>`
  (`/therapies/12?session=345`, `/group-therapies/7?session=346`). The page fetches that session from the existing
  `GET /api/sessions/{id}` (`api.sessions.show`) -- the same access rules as everywhere else
  (`EnsureUserCanAccessTherapyContentAction`) -- checks that it belongs to this therapy, and opens its details dialog
  (`SessionModal`, the same one "show details" opens). A session the viewer can't see, or from a different therapy,
  opens nothing and shows "That session could not be opened...". No new route or backend change.
- Strings are in a new `lang/en/calendar.php` group.

Pure logic lives in `resources/js/Support/calendarAgenda.js` (Node tests: `tests/js/calendarAgenda.test.mjs`):
`filterCalendarSessions`, `groupEventsByDay`, `calendarEventTarget`, `linkedSessionId`, `sessionBelongsTo`. The
therapy page's part is `resources/js/Composables/useLinkedSession.js`. `useCalendar`'s API is unchanged.

## How to try it

### Test data

`calendar_demo_counsellor` / `password` (Dr. Calendar Counsellor, seeded by `CalendarDemoSeeder`, see
`documentation/seeded-data.md`). Their sessions, relative to when the seeder ran: **tomorrow** 09:00, 11:00 (group)
and 15:00 (a long name); in two days 10:00; yesterday 10:00 (held); three days ago 16:00 (group, held); in nine days
and in twenty days 10:00. If the database was seeded a while ago, re-run
`docker compose exec -u www-data php php artisan db:seed --class=CalendarDemoSeeder` to bring them back around today.
Tomorrow may fall in next week (if today is Saturday): press "Next week".

### Phone (390px wide)

1. Log in as `calendar_demo_counsellor`, open **Calendar** in the nav (or `/counsellor/calendar`).
2. Expected: no horizontal scrollbar; the toolbar wraps (arrows + "today" + range, then the week/month toggle, then the
   two labelled filters side by side). Below it a list of day cards; tomorrow's card lists three sessions (09:00,
   11:00 group, 15:00 -- the long name truncated with an ellipsis).
3. Switch to **month**: the list shows every day of this month with sessions (next month's 20-days-out session appears
   after "Next month").
4. Set "Session type" to group, "When" to past: only "Past group circle" remains.
5. Tap a session: the therapy (or group) page opens with that session's details dialog showing.

### Desktop (1280px)

1. Same account and URL: the 7-column week grid. Tab from the arrows through the toggle and filters into the grid:
   every session gets a visible focus ring; Enter opens it the same way as a click.
2. With a screen reader (or the browser's accessibility tree): the arrows read "Previous week"/"Next week" (or month),
   the selects "Session type"/"When", an event its time, name, therapy, kind and status.
3. Month view: a day with several sessions grows taller instead of scrolling inside the cell.

### Refused / edge cases

- Open a session link for something you can't see, e.g. as `calendar_demo_client` visit
  `/therapies/<Calendar Demo Therapy id>?session=<a Calendar Demo Group session id>`: the page loads, no dialog opens,
  and the alert says the session could not be opened.
- `?session=abc` or `?session=0` is ignored.

## Tests

- `tests/Feature/CalendarSessionLinkTest.php`: the calendar events carry the session and therapy ids the link is built
  from; the therapy page loads with `?session=`; `api.sessions.show` returns the session with its `for`/`forType`
  (individual and group) for the counsellor, 404 for another counsellor on a private therapy, 401 for a guest; the
  demo seeder is idempotent and puts three sessions on tomorrow.
- `tests/js/calendarAgenda.test.mjs`: day grouping and ordering, month bounds, filters (a running session counts as
  upcoming), link targets, `?session=` parsing, the belongs-to check.
