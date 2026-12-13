# Session status bar (SCRUM-514, UI-5)

## What was built

Every therapy page and therapy chat page shows its active session in an always-visible **session status bar**
(`resources/js/Components/SessionStatusBar.vue`). It replaces the old green "show session information" pill
(`TherapyActiveHeader.vue`, deleted) and the chat page's "<name> . in session" line and its start / end / abandon /
join-video button row.

- **Where**: straight under the therapy's title on the therapy page (`UnifiedTherapy` through `BaseTherapyLayout`'s
  new `#status` slot), and at the top of the chat (`TherapyChat`, for `Therapy/Chat` and `GroupTherapy/Chat`). A
  counsellor's active case discussion gets its own bar under the session's on the therapy page, and on the discussion
  chat page (`Discussion/Chat`).
- **Look**: a white card with a coloured left edge -- indigo before the start or while nobody has started it, green
  while live, amber once it runs over its end time. On a phone the session's bar sticks to the top of the screen while
  it is live or running over (not before it starts); from `sm` up it scrolls with the page.
- **Status pill**: "Starts in 12 min", "Ready to start · 18 min left" (in its window, nobody has started it yet),
  "Live · 18 min left", "Running 5 min over". The time is in minutes under an hour, then hours under a day, then days,
  whole units rounded down, never negative (`formatDuration` in `resources/js/Support/format.js`). Each bar recomputes
  from the session's own times every 15 seconds, so the session's and the discussion's bars count independently.
- **Presence**: a 1:1 shows "Dr Sarah is online" (or "No one else is online yet"); a group shows a stack of avatars
  (up to five, then "+N"), "3 online" and every online person's name. Names come from the therapy's presence channel
  (`routes/channels.php`), which already sends an anonymous person's name as the masked label "Client (Anonymous
  User)" -- the bar never sees or shows anything else. The avatars are a generic person icon (the channel has no
  pictures, and initials would add nothing). Only participants get presence (the channel is participants-only).
- **Actions**: one main button -- "Open chat" on the therapy page (online sessions), "Join video" on the chat page
  (while the call is open to this person) -- and a "⋯" menu button (`aria-haspopup="menu"`, `aria-expanded`;
  Enter/Space/Down open it on the first item, Up on the last; Up/Down/Home/End move; Escape closes it back onto the
  button; Tab or a click elsewhere closes it). The menu holds "Session details" (the therapy page's existing session
  dialog; the session's name is a button for it too, so it opens with one tap or key press), and "Start session for you" / "End session for you" / "Abandon session" when this person may.
  Abandoning goes through the shared `ConfirmDialog`. The discussion bar's main button opens the discussion chat; its
  menu opens the discussion dialog (which holds the discussion's own start/end/abandon).
- **Feedback**: "starting session", "ending session", "abandoning session" show inside the bar in an
  `aria-live="polite"` status region while the request runs.
- **One set of gates**: `resources/js/Support/sessionStatus.js` `sessionActionGates()` decides start / end / abandon /
  join video for the therapy page's bar and dialog, the chat page's bar, and `TherapyComponent`'s call panel (it was
  copied, slightly differently, in each). `sessionPhase()` decides the pill.

## How to try it

Two browsers (or a normal and a private window), both at http://localhost:8000. Every password is `password`.

### Test data

Seeded by `SessionStatusBarDemoSeeder` (see `documentation/seeded-data.md`, "Session status bar"):

| Use | Account | Where |
|---|---|---|
| 1:1, the counsellor | `status_bar_counsellor` | "Status Bar Demo Therapy" |
| 1:1, the anonymous client | `status_bar_client` | "Status Bar Demo Therapy" |
| Group, its creator/counsellor | `status_bar_counsellor` | "Status Bar Demo Group" |
| Group, members | `status_bar_ama`, `status_bar_kofi` | "Status Bar Demo Group" |
| Group, the anonymous member | `status_bar_anon` | "Status Bar Demo Group" |

Both have a live online session ("Status Bar Live Session", "Status Bar Live Group Session") running from 10 minutes
before seeding to 50 minutes after. Once that hour is over (or after abandoning or ending one), top them up with
`docker compose exec -u www-data php php artisan db:seed --class=SessionStatusBarDemoSeeder`.

Find the ids with
`docker compose exec -u www-data -e HOME=/tmp php php artisan tinker --execute="echo App\Models\Therapy::where('name','Status Bar Demo Therapy')->value('id'), ' ', App\Models\GroupTherapy::where('name','Status Bar Demo Group')->value('id');"`
-- the pages are `/therapies/{id}`, `/therapies/{id}/chat`, `/group-therapies/{id}` and `/group-therapies/{id}/chat`.

### Steps

1. **1:1, live.** Browser A: sign in as `status_bar_counsellor`, open "Status Bar Demo Therapy". Under the title: a
   green-edged card, "Live · NN min left", "Status Bar Live Session", "No one else is online yet", an "Open chat"
   button and a "⋯" button. At 390px wide it is on the first screen and stays stuck to the top while scrolling.
2. Browser B: sign in as `status_bar_client`, open the same therapy. A now reads "Client (Anonymous User) is online"
   -- never the client's name. B reads "StatusBar Counsellor is online".
3. In A, Tab to "⋯" and press Enter: the menu opens on "Session details"; Down/Up move, Escape closes back onto the
   button. Choose "Session details" -- or tap/Enter on the session's name -- and the session dialog opens on a single
   press. "Abandon session" asks first (Cancel
   leaves it running).
4. "Open chat": the chat page shows the same bar at the top, with "Join video" instead of "Open chat". "Join video"
   opens the call panel below and the button goes away while it's open.
5. **Group.** Sign in as `status_bar_ama` in A and `status_bar_kofi` in B (and, in a third window if you can,
   `status_bar_anon`), all on "Status Bar Demo Group". Each sees avatars, "N online" and the others' names; Esi
   appears only as "Client (Anonymous User)". Leaving a page removes that person from the others' bars.
6. **Running over / starting soon.** Move the 1:1 session's times with tinker, then reload:
   - over: `docker compose exec -u www-data -e HOME=/tmp php php artisan tinker --execute="App\Models\Session::where('name','Status Bar Live Session')->latest('id')->first()->forceFill(['start_time'=>now()->subMinutes(70),'end_time'=>now()->subMinutes(5)])->save();"`
     -- amber edge, "Running 5 min over"; the menu offers "End session for you" instead of "Abandon session".
   - a long overrun: `...['start_time'=>now()->subDays(3),'end_time'=>now()->subDays(2)]...` -- "Running 2 days over",
     never a negative number.
   - starting soon: `...forceFill(['status'=>'PENDING','start_time'=>now()->addMinutes(3),'end_time'=>now()->addHour()])...`
     -- indigo edge, "Starts in 3 min", not sticky on a phone. When it passes its start: "Ready to start · NN min
     left", and the menu offers "Start session for you".
   - then re-run the seeder to put a fresh live session back.

## Tests

- `tests/js/format.test.mjs` (`durationParts`, `formatDuration`) and `tests/js/sessionStatus.test.mjs` (`sessionPhase`,
  `sessionActionGates`, `othersOnline`): `npm run test:js`.
- `tests/js/rawTextLint.test.mjs`: `SessionStatusBar.vue` is in `ENFORCED` (all its text is `therapy.status_bar.*`).
- `tests/Feature/SessionStatusBarDemoSeederTest.php`: the seeded sessions are each page's `activeSession`, the
  anonymous client and member are masked on the presence channel, and a re-run tops up a finished session.
