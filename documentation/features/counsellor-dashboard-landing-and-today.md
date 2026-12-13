# Counsellor lands on their dashboard, top-level nav, and a "Today" block (SCRUM-518, UI-9)

## What was built

- **Sign-in destination.** A currently verified counsellor who signs in (password, Google, or the two-factor code
  step) lands on `/counsellor/dashboard` instead of `/`. Everyone else -- clients, and unverified, lapsed or revoked
  counsellors -- still lands on `/`. A link opened while signed out (Laravel's intended URL) still wins for everyone.
  One place decides it: `App\Support\SignInDestination::for()`, used by `BeginSignInAction` and
  `TwoFactorChallengeController`.
- **Top-level nav.** The signed-in layout (`AuthenticatedLayout.vue`) now has top-level links: **Home**, then for
  counsellors **My dashboard** and **Calendar**, then **Requests** with the wave-1 count badge (`NavCountBadge`, fed
  by `GET /api/requests/pending-count`). From `lg` they sit beside the logo; from `sm` to `lg` on their own row under
  the bar; on phones at the top of the hamburger menu, in the same order (one `primaryLinks` list drives both). The
  current page's link is marked (`aria-current="page"`). "My Dashboard", "My Calendar" and "Requests" left the
  username dropdown; the old commented-out generic "Dashboard" link is gone, so "Home" vs "My dashboard" is the only
  pairing. The red dot on the username went too (the count is visible on Requests itself); the hamburger's dot stays.
- **Today block** (counsellor dashboard, first, full width): every session of theirs starting today (app timezone),
  earliest first, up to 10, with its time, therapy/group, an "In person" chip and a state chip (Live now, Ready to
  start, Running over, Missed, Held, Abandoned, Not held). Each has **Join** (an online session that starts within 5
  minutes, is in its window, or is running over -- goes to the therapy's or group's chat page, where the status bar
  is) or **Open** (anything else, and every in-person session -- the therapy/group page). The buttons update on the
  shared 15-second clock (`useNow`). Logic: `resources/js/Support/todaySessions.js`.
  Which sessions count as "today" is decided on the server in the **app timezone**, while each session's time is
  shown in the **browser's timezone** -- so a counsellor far from the app timezone can see a session listed under
  Today whose displayed time falls on another calendar day (or miss one that is "today" locally).
- **Later this week** (was "Upcoming sessions (next 7 days)"): sessions after today, up to 7 days from now.
- **Needs your action** now also counts:
  - **Attendance to mark**: in-person sessions of theirs that have started, whose marking window
    (`ATTENDANCE_WINDOW_HOURS` after the end) is open, not closed as failed/abandoned, with someone on the register
    still unmarked. Shown as amber rows with a "Mark" link to the therapy page (where the attendance section is).
  - **Compensation offers**: an organisation's pending compensation-change proposal or counter-offer addressed to
    them (`Request::scopeAwaitingCounsellor()` now includes that type). It shows as the usual request badge.
  The block's `total` is both; `requestsTotal` and `attendance.total` are the parts.
- **Earnings "Payouts" link** goes to `/counsellor/{id}/settings#payouts` (the counsellor settings page since SCRUM-522; see `counsellor-settings-page.md`).

## Test data

All passwords are `password` (see `documentation/seeded-data.md`).

- **Today block, Join and Open**: `status_bar_counsellor` (`SessionStatusBarDemoSeeder`). "Status Bar Live Session"
  and "Status Bar Live Group Session" are in progress (Join); "Status Bar Later Session" starts two hours after
  seeding (Open; under "Later this week" if seeded after 22:00). Top them up with
  `docker compose exec -u www-data php php artisan db:seed --class=SessionStatusBarDemoSeeder`.
- **Attendance to mark**: `michael_chen` (`InPersonAttendanceSeeder`) -- "In-Person Attendance Demo Session" and
  "In-Person Attendance Demo Group Session" ended an hour before seeding with nobody marked. Re-run
  `--class=InPersonAttendanceSeeder` if the 48-hour window has passed.
- **Compensation offer**: `org_demo_counsellor` -- the demo organisation's pending offer (USD 2500). This counsellor
  is not currently verified (seeded without a verification end date), so they still land on `/` after sign-in -- open
  `/counsellor/dashboard` directly.
- **Unchanged landing**: any client, e.g. `john_davis`, lands on `/`.

## How to try it (390px and 1280px)

1. Sign out; sign in as `status_bar_counsellor`. Expected: `/counsellor/dashboard`.
2. Sign out; open `/therapies` while signed out (redirects to login); sign in as `status_bar_counsellor`. Expected:
   back on `/therapies` (the intended URL wins).
3. Sign in as `john_davis` (client) -- lands on `/`; the nav shows Home and Requests only.
4. As `status_bar_counsellor` at 1280px: the bar shows Home, My dashboard (underlined, current), Calendar, Requests
   (with a count if any are waiting). The username dropdown no longer lists dashboard, calendar or requests. At 390px
   open the hamburger: the same four, same order, at the top. Requests opens the requests dialog in both.
5. Dashboard: "Today" is first. The two live sessions show "Live now" and **Join** -> the therapy chat / group chat.
   "Status Bar Later Session" shows **Open** -> the therapy page.
6. Sign in as `michael_chen`: "Needs your action" lists "Mark attendance: In-Person Attendance Demo Session" (and the
   group one); "Mark" opens the therapy/group page. Mark everyone there, come back: the rows are gone and the count
   drops.
7. As `org_demo_counsellor`, open `/counsellor/dashboard`: "Needs your action" shows the organisation's compensation
   offer badge with accept/reject.
8. Earnings -> "Payouts": the counsellor profile opens scrolled to the Payouts card.

## Tests

- `tests/Feature/Auth/SignInDestinationTest.php` -- verified counsellor, unverified/lapsed counsellor, client,
  intended URL, two-factor step.
- `tests/Feature/CounsellorDashboardTodayTest.php` -- Today ordering and bounds, Later this week, attendance to mark
  (1:1 and group, every exclusion), compensation offers.
- `tests/Feature/SessionStatusBarDemoSeederTest.php` -- the later-today seeded session.
- `tests/js/todaySessions.test.mjs` -- Join/Open and where each goes.
