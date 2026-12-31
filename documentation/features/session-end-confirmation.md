# Session end confirmation: automatic after 72 hours, with disputes and an admin queue (SCRUM-558)

Ending a session takes two people: one asks to end it (the session waits in `HELD_CONFIRMATION`), and someone on the
other side confirms it. Before SCRUM-558, a session nobody confirmed stayed in that state for good, unbilled. It also
blocked its therapy from being ended or deleted. Now:

- the platform confirms it automatically 72 hours after its end was asked for, with one reminder 24 hours before;
- what mustn't be billed without a person goes to an administrator's review instead;
- anyone in the session can say "Something's wrong with this session", which sends it to an administrator;
- uninvolved administrators decide held or abandoned in "Sessions awaiting a decision".

Shipped in the same PR as SCRUM-587 (administrators as clients), at the user's request.

| Milestone | Commit | What |
|---|---|---|
| M4 | `0f5b1212` | The hourly sweep, the reminder, the review record, the kill switch |
| M5 | `5b77733e`, `5b8a9907` | Disputes, the admin queue and decisions, retention of the person's words; an open review freezes the end |
| M6 | this commit | Demo seed and this document |

## The rules

- **72 hours / 24 hours.** An hour-by-hour sweep (`auto-confirm-session-ends`, at :17) looks at every waiting session
  (not a quick help chat's):
  - Asked for at least 72 hours ago (`SESSION_END_AUTO_CONFIRM_HOURS`): confirmed by the platform. That is the same
    change as a person confirming it, so it is **billed once** and earns its star.
    - Everyone in it (a minor's guardians too) is told it was confirmed automatically.
    - A client can still ask for a refund or report it; a counsellor can report it. Nothing reopens it.
  - Within 24 hours of that deadline (`SESSION_END_REMINDER_HOURS`): one reminder to the side that has to confirm it.
- **Sent to an administrator instead, never billed by the platform:**
  - its counsellor is suspended, or a minor client or member is paused for a missing guardian (`cannot_proceed`);
  - whoever asked to end it, or everyone who could confirm it, has closed their account (`party_gone`);
  - it was already waiting when this shipped (no request time) and ended more than 7 days before
    (`SESSION_END_BACKLOG_DAYS`; `backlog`). One that ended within 7 days gets a fresh 72-hour window instead.
- **"Something's wrong with this session."** Anyone the end's notices go to can raise it while the session waits for its
  end: the client, the counsellor, a group's members, and a minor's guardians. They write what went wrong (10–1000
  characters).
  - It opens a review (`disputed`).
  - The others are told a concern was raised, never who raised it or what they wrote.
  - It is limited to 5 per 10 minutes per person.
- **While a review is open the end is frozen.** Nobody confirms, abandons or restarts the session, administrators
  included: they decide it from the queue. The sweep skips it, and no deadline applies.
- **Deciding.** Only an administrator the session doesn't involve can decide it. That excludes anyone in the session or
  a guardian of someone in it (SCRUM-587), and anyone whose own counsellor, or one caring for them, counsels it.
  - **held:** confirmed, billed once, with its star. This is allowed even when the therapy can't go on; the page warns.
  - **abandoned:** closed with no billing, and any star is revoked. The client is pointed to their payments page to ask
    for a refund. **Nothing is refunded automatically.**
  - A reason (10–1000 characters) is required. Everyone is told the outcome, never who decided or why.
  - A session that stops waiting some other way, or is deleted, closes its review undecided ("closed undecided").
- **Wait, don't self-handle.** Alerts (in-app and email, one per review per administrator) go only to uninvolved
  administrators. With none, they go to the support address (`SUPPORT_EMAIL`). An involved admin never sees the review in
  their queue; it counts under "Waiting for another administrator".
- **Kill switch.** `SESSION_END_AUTO_CONFIRM_ENABLED=false` stops the sweep. A run that sees it off records when. The
  first run after it is back on gives every lapsed session a fresh window, instead of confirming and billing them all at
  once. Details and caveats: `documentation/operations/production-checklist.md`.

## Test data

Local and CI (testing) only (`DatabaseSeeder` -> `AdminClientAndSessionEndDemoSeeder`). Passwords are `password`. See
`documentation/seeded-data.md` ("Administrators as clients and session end confirmation").

All of these are in **"Video Call Demo Therapy"**: client `video_call_demo_client`, counsellor
`video_call_demo_counsellor`, who asked for each end.

| Session | State when seeded | What the next hourly run does |
|---|---|---|
| "Session End Demo: waiting 60 hours" | End asked for 60 hours ago; deadline in 12 hours | Sends the client the one reminder, with the deadline |
| "Session End Demo: past its deadline" | End asked for 76 hours ago | Confirms it automatically (held). Both sides are told. |
| "Session End Demo: disputed" | End asked for 30 hours ago, with an **open review** the client raised ("The call dropped after ten minutes...") | Nothing. It waits for an administrator. |
| "Session End Demo: waiting since before" | No request time, ended 10 days ago | Sends it to review (`backlog`). Uninvolved administrators are alerted. |

Plus "Admin Client Demo: disputed end" (see `documentation/features/admins-as-clients.md`). Its client
`suspension_demo_normal_admin` is an administrator who can't decide it; `suspension_demo_admin` (super) can, and so can
`mr_robertamoah`.

To add only this data to an existing local database:
`docker compose exec -u www-data php php artisan db:seed --class=AdminClientAndSessionEndDemoSeeder`.
- Running it again makes a fresh copy of a demo session only once the last one has moved on (confirmed, decided, sent to
  review).
- In the Docker stack the scheduler (the `queue` container) runs the sweep at :17 past every hour on its own. Check the
  table soon after seeding, or run it yourself (below).

## How to try it

The app runs at http://localhost:8000. Emails are caught by Mailpit: http://localhost:8027.

### The sweep

Run it now rather than waiting for :17:

```bash
docker compose exec -u www-data php php artisan schedule:test --name=auto-confirm-session-ends
# or
docker compose exec -u www-data -e HOME=/tmp php php artisan tinker --execute="App\Actions\SessionEnd\AutoConfirmSessionEndsAction::new()->execute();"
```

Expected:
- "past its deadline" is now held, and `video_call_demo_client` and `video_call_demo_counsellor` each have an email
  "A session's end was confirmed automatically".
- The client has the reminder for "waiting 60 hours".
- "waiting since before" is in the admin queue as "Waiting since before automatic confirmation", and every uninvolved
  administrator got "A session's end needs a decision".
- "disputed" is unchanged.

### What participants see

On the therapy page's session list, and in the session bar (therapy page and chat page) when it shows that session, a
session waiting for its end carries one line:
- "Confirms automatically on {day, date, time and time zone} unless someone confirms it or raises a concern." This is in
  the viewer's own time. For example "Session End Demo: waiting 60 hours" shows a date about 12 hours after seeding.
- "An administrator is deciding this session's end." while a review is open, for example on "Session End Demo:
  disputed".

Nothing is shown while automatic confirmation is switched off, or for a session with no recorded request time.

### Raising a concern

1. Sign in as `video_call_demo_client` and open "Video Call Demo Therapy" (`/therapies/{id}`, or its chat page).
   - The session bar shows a live session first: the seeded "Video Call Demo Session" stays `IN_SESSION` until someone
     ends it. End it first: the counsellor ends it, then the client confirms.
   - The bar then falls back to the latest session waiting for **this viewer** to confirm, which is "waiting 60 hours"
     ("disputed" already has a review, so it isn't offered).
   - Open the bar's "⋯" menu. A session's end is confirmed from the bar; a concern is raised from the same menu.
2. Choose "Something's wrong with this session", write what went wrong, and send.
   - Expected: "Sent. An administrator will look at this session." The option disappears.
   - The counsellor is told "A concern was raised about a session's end", without the words or who.
   - Administrators are alerted.

### Deciding (the admin queue)

1. Sign in as `suspension_demo_admin` (or `mr_robertamoah`). Open Admin -> Requests to resolve -> "Sessions awaiting a
   decision" (`/administrator/session-end-reviews`).
   - The list has 20 a page, with filters for status (waiting by default; decided; closed undecided), reason and date.
   - Search takes a reference such as `SER-1A2B3C4D`.
2. Open "Session End Demo: disputed".
   - Expected: the client's words, who raised it (by alias in an anonymous therapy), and a timeline.
   - Opening it is recorded in the admin read log (Admin -> Content accesses, and the client's "What we hold about
     you").
3. Decide "abandoned" with a reason.
   - Expected: the session is abandoned and not billed. The client's notice links to their payments page to ask for a
     refund; the counsellor's doesn't.
   - The review shows who decided, when and why. Neither side is told who or why.
4. As `suspension_demo_normal_admin`, the same list leaves out "Admin Client Demo: disputed end": they are its client.

### The frozen end

While "Session End Demo: disputed" is open, posting to its end, abandon or start endpoints is refused:
- for the client: "An administrator is deciding this session's end.";
- for an uninvolved administrator: "This session's end is waiting for a decision. Decide it from Sessions awaiting a
  decision."

## Privacy

- The person's words (`note`) and the administrator's reason (`decision_reason`) are encrypted at rest.
- Once a review is closed, its words and who raised them are cleared after `SESSION_END_REVIEW_NOTE_RETENTION_DAYS`
  (365 by default, at least 30), by a daily run at 03:25. The review row stays as the audit of the session's billing.
  The privacy policy's retention list says so.
- Closing an account clears that person's words at once. Their data copy lists their concerns (`sessionEndConcerns`):
  their words, the status and the decision, never the deciding admin or the reasons.

