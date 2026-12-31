# Support inbox and help center: "Contact us" reaches someone (SCRUM-560)

Before SCRUM-560, a "Contact us" message went into a table nobody read. Any signed-in account could list every message
through an API, and the privacy page gave a personal Gmail address. Now:

- there is one support address;
- messages land in an audited admin inbox;
- administrators are alerted, and the sender gets a reference number and a confirmation email;
- administrators reply by email;
- a `/support` page (FAQ, guided tours, a crisis pointer and the form) is linked from every page, from error messages
  that say "contact support", and from emails;
- handled messages are deleted after a year, and closing an account erases the person's messages.

| Milestone | Ticket | PR | What |
|---|---|---|---|
| M0 | bugfix/contacts-api-leak | #458 | `GET /api/contacts` (every message, to any signed-in account) and the sender edit/delete routes removed |
| M1 | SCRUM-579 | #459 | One support address: `SUPPORT_EMAIL`, falling back to `MAIL_FROM_ADDRESS` |
| M2 | SCRUM-580 | #460 | Message status, history and the admin inbox (`/administrator/support-messages`), every opening audited |
| M3 | SCRUM-581 | #461 | Confirmation email, admin alerts (in-app for all types, email for HELP), honeypot, rate limits |
| M4 | SCRUM-582 | #462 | Administrators reply by email (and in-app for accounts); a failed email is marked |
| M5 | SCRUM-583 | #463 | The `/support` page, one shared form in both layouts, footer fixed, "contact support" links |
| M6 | SCRUM-584 | this PR | Retention, failed-jobs pruning, account erasure, privacy wording, demo seed, this document |

Not part of this epic: the Terms page (SCRUM-586, its footer link is hidden until then), and the sender's own
messages and replies in "What we hold about you" and in their data copy (SCRUM-585).

## Test data

Local and CI (testing) only (`DatabaseSeeder` -> `SupportInboxDemoSeeder`, never on a server). Passwords are `password`, except
`mr_robertamoah`, which uses `SUPER_PASSWORD` from `.env.docker`. See `documentation/seeded-data.md` ("Support
inbox").

| Account or record | Use it for |
|---|---|
| `mr_robertamoah` (or any administrator, for example `suspension_demo_normal_admin`) | The inbox, replies, mark handled or reopen. All administrators can read it. |
| `video_call_demo_client` | A signed-in sender. They have an open message about "Video Call Demo Therapy", and can attach that therapy to a new one. |
| `dobchange_demo_no_guardian` | A sender whose message was handled, with a reply in its history. |
| Guest "Ama Support Guest" (`ama.support.guest@example.com`) | The open HELP message at the top of the inbox. |
| Guest "Kofi Old Sponsor" (`old.sponsor.guest@example.com`) | A message handled 400 days ago. The next retention run deletes it. |

To add only these messages to an existing local database:
`docker compose exec -u www-data php php artisan db:seed --class=SupportInboxDemoSeeder`. Running it again changes
nothing, except that the 400-day-old message is made again once the prune has deleted it.

## How to try it

Emails are caught by Mailpit: http://localhost:8027.

### Sending a message (guest and signed in)

1. Signed out, open http://localhost:8000/support. The crisis card ("I need help now") is at the top, then the FAQ, the
   guided tours and the form at `#contact` (http://localhost:8000/support#contact). The form is also reachable as
   "Contact us" from the footer of every page, including the login and register pages.
2. Choose a type, such as "Problem using TalkTherapy" (`HELP`), fill in a name, email and a message of at least 10
   characters, and send. The form shows the reference, for example `SUP-000005`.
3. In Mailpit: the guest's confirmation has the type and reference only (no message text, no name), the support
   address and a link to `/support#contact`. Each verified administrator gets a "New support message" email (HELP
   only), with the reference and a link, never the text or the sender.
4. Sign in as `video_call_demo_client` and open http://localhost:8000/support?topic=HELP&therapy=<id>#contact, where `<id>`
   is the id of "Video Call Demo Therapy" from its URL. HELP is selected and "Your therapy: Video Call Demo Therapy" is
   attached (removable). Name and email come from the account and can't be edited. Something the sender doesn't take part
   in, or in which they are anonymous, is never attached.

### The inbox (administrators)

1. Sign in as `mr_robertamoah` and open Admin -> Support messages
   (http://localhost:8000/administrator/support-messages). The sidebar badge and the overview's to-do count the open
   messages. Rows show the type, reference, sender, status and date, never the message's words. Open HELP messages come
   first, then other open messages (oldest first), then handled ones. You can filter by status and type, search by name,
   email or reference, and filter by date.
2. Open a message: its full text, sender, what it is about ("Therapy #12", never a private therapy's name) and its
   history. Each opening is recorded in the read log (Admin -> Read log, super administrators only; resource `contact_message`). A signed-in sender sees it on
   "What we hold about you".
3. Reply: the sender gets an email from "TalkTherapy support" (Reply-To the support address, never the
   administrator's name). The original message is repeated only to an account with a verified email. An account also
   gets an in-app notice. If the email couldn't be sent, the reply shows "Email not delivered".
4. Mark handled, then Reopen: both are recorded in the history with who and when.

### Retention and erasure (SCRUM-584)

1. Run the retention job now:
   `docker compose exec -u www-data php php artisan schedule:test --name=prune-contact-messages`. The seeded message
   from "Kofi Old Sponsor" (handled 400 days ago) and its history are gone from the inbox. The open ones and the one
   handled 3 days ago stay. The log has "Support messages pruned." with a count, never the text or the sender.
2. The privacy page (http://localhost:8000/privacy#retention) has the support messages line, ending "deleted 365 days
   after it was marked handled and last answered".
3. Closing an account and its erasure (after `CLOSED_ACCOUNT_RETENTION_DAYS`, `anonymise-closed-accounts` at 01:30)
   deletes every support message the person sent, with its history and replies. That includes messages sent from their
   counsellor profile, and guest messages from the account's email address if that address was verified. What an administrator did on other people's messages stays and shows "Deleted user" once that
   administrator's own account is erased.

## Limits and throttles

| What | Limit |
|---|---|
| Sending (`throttle:contact-messages`) | 5 a minute and 20 a day, per account when signed in, per network address for a guest |
| Confirmation emails to an unproven address (a guest, or an account with an unverified email) | 3 a day per address (normalised: case, `+tag`, Gmail dots), 500 a day in total. Over either cap the message is stored and only the email is skipped |
| Honeypot field `website` | When filled: a normal-looking reference, nothing stored, logged without the words |
| Message | 10 to 5000 characters; name 2 to 100; organisation up to 150; email up to 255 |
| Admin pages | Inbox and message page 60 a minute, status changes 30 a minute, replies 20 a minute (per administrator) |

## Configuration

| Env var | Default | What |
|---|---|---|
| `SUPPORT_EMAIL` | `MAIL_FROM_ADDRESS` | The support address shown on the privacy page, in emails and as Reply-To. An invalid value falls back too |
| `CONTACT_MESSAGE_RETENTION_DAYS` | 365 | Days after a message was marked handled and last answered before it is deleted. Under 30 the run is refused and an error logged |

Also in `config/support.php`, not env: `guest_confirmations_per_day` (3) and `guest_confirmations_global_per_day` (500).

Scheduled jobs (`routes/console.php`, daily, on one server):

- `prune-contact-messages` at 03:15 deletes handled messages past the retention.
- `prune-failed-jobs` at 03:45 runs `queue:prune-failed --hours=720`: failed queue jobs older than 30 days. A failed
  confirmation or reply keeps the guest's address in its payload.

## Privacy notes

- Only administrators read messages. Every opening is recorded, and the sender can see those records (when signed in).
- Alerts carry the type and reference only, never the words or who sent it. Message text is never logged.
- A guest's address is unverified: emails to it never repeat what was typed (no "you wrote", no name).
- A message is about a therapy, group or session only when the sender takes part in it and isn't anonymous in it. It
  is never about an urgent help chat.
- Open messages are kept until handled. A handled one is deleted with its history and replies a year after it was
  handled and last answered. A later reply, or reopening it, restarts that clock. Records of administrators opening it stay (the read log is append-only)
  and then name "a deleted support message". The in-app notices about it hold only its type and reference and follow
  the notification retention.
- Closing an account erases the person's messages and the replies to them when their details are erased, including
  guest messages from the account's address if it was verified (an unverified address could be someone else's).
  Other people's messages about a therapy the person was in are theirs, and are kept until their own retention.
