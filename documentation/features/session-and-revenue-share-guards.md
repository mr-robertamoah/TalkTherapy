# Session undo guards (SCRUM-556) and the revenue-share cooldown (SCRUM-551)

Two guard fixes, shipped together. The judgment calls behind both are in `documentation/decision-log.md`, under
"SCRUM-556 / SCRUM-551".

## SCRUM-556: a session that really happened can't be undone

### What changed

- **Abandoning.** `POST /api/sessions/{id}/abandon` (and `/sessions/{id}/abandon`) now returns **422** for a client,
  member or counsellor when the session:
  - is waiting for its end to be confirmed (`HELD_CONFIRMATION`): "This session is waiting for its end to be
    confirmed, so it can no longer be abandoned.";
  - is running (`IN_SESSION`) and past its end time: "This session has passed its end time, so it can no longer be
    abandoned. End it instead."

  Before, the "before its end time" rule was only in the page. Abandoning sets the session's end, so a session that
  really happened could never be held, billed or starred afterwards. A session not yet started (`PENDING`,
  `IN_SESSION_CONFIRMATION`) can still be abandoned at any time. A session already failed or abandoned can't be
  abandoned again ("This session has already finished, so it can no longer be abandoned.").
- **Ending or deleting the therapy.** Ending or deleting a 1:1 therapy or a group closes its open sessions, so it is now
  refused (**422**, "A session here is waiting for its end to be confirmed, or has run past its end time. End or confirm
  the session first.") for anyone but an administrator while one of its sessions is `HELD_CONFIRMATION`, or `IN_SESSION`
  past its end time. Nothing changes when it is refused. A session running before its end is still closed (abandoned) by
  ending or deleting the therapy, as before. Account deletion is not affected.
- **The notification** for an abandoned session says "has been closed by an administrator. It is marked abandoned and is
  not billed." when an administrator who isn't taking part closed it.
- **Starting again.** `POST .../in_session` now returns **422** for a participant when the session is
  `HELD_CONFIRMATION` ("... so it can't be started again.") or already `FAILED` / `ABANDONED` ("This session has already
  finished, so it can't be started again."). `HELD` was already refused. Before, from `HELD_CONFIRMATION` it moved the
  session back to `IN_SESSION_CONFIRMATION`, which can't be ended, only failed.
- **There is no "decline the end".** The pages never offered one (the start button only shows for `PENDING` and
  `IN_SESSION_CONFIRMATION`). Someone asked to confirm an end confirms it, or leaves it. `.../fail` was never a way
  round this: it only ever accepts `PENDING` and `IN_SESSION_CONFIRMATION`.
- **Administrators are not limited by these rules**, and they can close a stuck session. If a 1:1 counsellor is
  suspended while a session is running or waiting for its end to be confirmed, nobody can end it (ending checks that
  the counsellor is available, for everyone). An administrator can now abandon it even after its end time and while the
  counsellor is suspended. It closes as **Abandoned**: never billed, no star. Nothing does this automatically.
  - On the therapy page, an administrator gets **Actions -> Close session** on the card of a session that is running,
    waiting to start or waiting to end (the "Upcoming and recent sessions" list). It asks first.
  - If the administrator takes part in the session (for example as a group member), the status bar's "Abandon" also
    shows for them after the end time and while it waits for its end, matching the server.
- All status checks run under the session's row lock, against the status as it is at that moment.

### How to try it

Seed (`DatabaseSeeder` includes it, or
`docker compose exec -u www-data php php artisan db:seed --class=SessionAndRevenueShareGuardsDemoSeeder`), then sign in
at http://localhost:8000/login. The demo accounts' password is `password`.

1. **Running past its end.** Sign in as `guards_demo_client` and open "Guards Demo Therapy -- Running Past End". The
   status bar says the session is running over. The menu offers **End session**, and **no Abandon**. A direct
   `POST /api/sessions/{id}/abandon` gets the 422 above.
2. **Waiting for its end to be confirmed.** Open "Guards Demo Therapy -- Waiting To End" as `guards_demo_client`. The
   counsellor has ended it. The only action is **End session for you** (confirm). Direct posts to `.../in_session`,
   `.../abandon` and `.../fail` all get 422, and the session stays waiting. Confirm it, and it is **Held**.
3. **Admin closes a stuck session.** Open "Guards Demo Therapy -- Suspended Counsellor". Its counsellor
   (`guards_demo_suspended_counsellor`) is suspended, and its session is waiting for its end. As `guards_demo_client`,
   **End session for you** fails (the server answers 403 "This counsellor is not available right now."; the page shows
   its usual "couldn't end" alert). Sign in as the super administrator (`mr_robertamoah`, password in
   `documentation/seeded-data.md`), open the same therapy, find the session under "Upcoming and recent sessions", click
   **Actions -> Close session**, confirm. The card shows **Abandoned**.

4. **Ending or deleting the therapy is refused.** As `guards_demo_client`, open "Guards Demo Therapy -- Waiting To End"
   (after re-seeding, if you confirmed it) and choose to delete the therapy. It is refused with "End or confirm the
   session first." (The demo therapies are one-off, so "end therapy" isn't offered; a direct
   `DELETE /api/therapies/{id}` or `POST /api/therapies/{id}` shows the same 422.)

Run the seeder again to put all three sessions back (see Test data).

## SCRUM-551: a cooldown after a counsellor turns down a revenue share

### What changed

A counsellor shares their personal earnings with at most one organisation at a time, and a share offer still waiting
for an answer holds that place. So an organisation could keep an offer standing, and offer again right after each
"no", to keep the counsellor from agreeing a share with anyone else.

The one-share rule stays. In addition, **once the counsellor turns down (rejects) terms carrying a share that an
organisation offered them, that organisation can't offer them a share again for 14 days**, whether by a new proposal or
by a counter-offer. The counsellor is free the moment they say no.

- Other organisations can offer the counsellor a share during those 14 days.
- Terms without a share can always be offered.
- Only the counsellor's own "no" starts it. A counter-offer from the counsellor, an offer that expired unanswered, the
  organisation turning down the counsellor's terms, or an affiliation ending do not.
- The counsellor's own counter-offer with a share is never blocked.
- The refusal (422) says: "This counsellor recently turned down a revenue share from your organisation. You can offer
  them a share again from {date and time}. Terms without a share can be offered now." It is about that organisation's own
  offer only. Whether the counsellor shares with someone else is never revealed. After the cooldown, the usual
  "A revenue share can't be agreed for this counsellor right now." applies when it should.
- The length is `ORG_REVENUE_SHARE_REJECTION_COOLDOWN_DAYS` (config `organization.revenue_share_rejection_cooldown_days`,
  default `14`, `0` turns it off).

### How to try it

Same seeder as above.

1. **Cooling off.** Sign in as `guards_demo_org_owner`, open "Guards Demo Provider Organisation"'s dashboard
   (`/organizations/{id}/dashboard`). Under Affiliated Counsellors, **set terms** for Dr. Guards Share with a share of 10.
   It is refused with the cooldown message, naming a date 12 days from seeding. Send the same terms with the share field
   empty: it works.
2. **Another organisation.** Sign in as `guards_demo_org2_owner`, open "Guards Demo Second Provider Organisation"'s
   dashboard, **set terms** for Dr. Guards Share with a share of 10. It is sent. Sign in as
   `guards_demo_share_counsellor` and accept it on My Organizations (`/organizations/mine/dashboard`).
3. **Start a cooldown yourself.** As `revshare_demo_owner` (from `RevenueShareTermsDemoSeeder`), set terms with a share
   for Dr. RevShare New. Sign in as `revshare_demo_new_counsellor` and **reject** it. Back as `revshare_demo_owner`, a new
   share for them is refused with the cooldown message. If the counsellor had **counter-offered** instead, no cooldown
   starts.

## Test data

`SessionAndRevenueShareGuardsDemoSeeder` (local and testing only). All accounts are adults with the password `password`.

| Account | Use it for |
|---|---|
| `guards_demo_client` | The client of all three demo therapies: abandon refused past the end, start/abandon/fail refused while the end waits, end refused while the counsellor is suspended. |
| `guards_demo_counsellor` | "Dr. Guards Counsellor": counsellor of "Running Past End" and "Waiting To End" (they ended the second one). |
| `guards_demo_suspended_counsellor` | "Dr. Guards Suspended": counsellor role suspended for 30 days; counsellor of "Suspended Counsellor". |
| `mr_robertamoah` (super admin) | Closing the stuck session in "Suspended Counsellor". |
| `guards_demo_org_owner` | Owner of "Guards Demo Provider Organisation", cooling off: Dr. Guards Share turned its 10% share down 2 days before seeding. |
| `guards_demo_org2_owner` | Owner of "Guards Demo Second Provider Organisation": can offer Dr. Guards Share a share now. |
| `guards_demo_share_counsellor` | "Dr. Guards Share": ACTIVE with both organisations on free terms, no share. |

| Therapy | Session state after seeding |
|---|---|
| "Guards Demo Therapy -- Running Past End" | Online, `IN_SESSION`, its end 10 minutes before seeding. |
| "Guards Demo Therapy -- Waiting To End" | Online, `HELD_CONFIRMATION` (ended by the counsellor), its end 10 minutes before seeding. |
| "Guards Demo Therapy -- Suspended Counsellor" | Online, `HELD_CONFIRMATION` (ended by the suspended counsellor), its end 10 minutes before seeding. |

Running the seeder again resets each session (status, times, who asked), moves the turned-down offer back to 2 days
ago, and closes any pending offer on Dr. Guards Share's two affiliations. Full roster: `documentation/seeded-data.md`.

## Tests

- `tests/Feature/SessionUndoGuardsTest.php`: every refused route (abandon on `HELD_CONFIRMATION` before and after the
  end, abandon on `IN_SESSION` past the end, `in_session` from `HELD_CONFIRMATION`/`FAILED`/`ABANDONED`, the whole
  step-back route including `/fail`), every still-allowed case (participant abandon before the end while pending,
  running or waiting to start; abandon of a never-started session past the end; administrator abandon past the end and
  on `HELD_CONFIRMATION`; administrator abandon with the counsellor suspended; administrator `in_session` from
  `HELD_CONFIRMATION`; normal start and confirm), and the seeder.
- `tests/Feature/SessionUndoGuardsTest.php` also covers: abandoning a failed or abandoned session refused; the
  administrator-closed notification wording; ending and deleting a 1:1 therapy and a group refused for the client /
  counsellor while a session waits for its end or runs past it, allowed for an administrator, and still allowed with a
  session running before its end or nothing open.
- `tests/Feature/RevenueShareCooldownTest.php`: re-proposing within 14 days refused, allowed after; without a share
  allowed; another organisation allowed and can be accepted; no leak of another organisation's deal; the organisation's
  counter refused and the counsellor's own counter allowed; counter-offer, expiry, the organisation's own rejection and
  rejecting terms without a share start no cooldown; the organisation can't counter its own offer to get round it; the
  config value (and 0 = off). The date in the message is in the app's timezone.
- `tests/js/sessionStatus.test.mjs`: the administrator's abandon gate.
