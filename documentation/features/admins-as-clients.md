# Administrators as clients (SCRUM-587)

An administrator (normal or super) can now be a client and get therapy like anyone else. They can't use their admin
powers on their own care: their therapies and groups, their counsellors, their money, or messages about them. Another
administrator handles those. Shipped in the same PR as SCRUM-558 (session end confirmation), at the user's request.

| Milestone | Commit | What |
|---|---|---|
| M1 | `97d91104` | `AdminAuthority` / `AdminInvolvement`: one rule for "acts as an administrator here", plus two ratchet tests |
| M2 | `62483802` | Admins are clients in their own care: session, therapy and payment guards; date of birth and verified email required; admin buttons decided by the server |
| M3 | `b0ead7d1` | No action on their own counsellors, requests, refunds, reports, suspensions or support messages; badges leave those out |
| M6 | this commit | Demo seed and this document |

## The rules

- **Involvement.** An administrator is *involved* in a therapy or group when they or a ward take part in it: as its
  client, a current or former member, its counsellor or creator, or a guardian of its client or a member. For anything
  involved they get exactly what a client, guardian or counsellor gets. No admin path, and no message that mentions
  one. This covers reading messages, confirming, abandoning or restarting sessions, deleting the therapy, and the admin
  buttons on the page (`viewerActsAsAdmin`).
- **Counsellor lock (only while care is active).** A counsellor currently caring for the admin or a ward is
  off-limits, and so are the admin's own and a ward's counsellor profiles. "Caring" means a not-ended individual therapy
  with them, or a not-ended group they counsel (active) or created. This covers verification, recognition, fee waivers,
  pricing, payouts, profile edits, statistics, reports and suspensions about them, and their account (edit, delete,
  two-factor reset). The refusal says: "You're a client of this counsellor, so another administrator has to handle
  this." The lock lifts when the care ends.
- **Money and messages.** Requests and refunds from or about the admin, a ward or their care counsellor, and support
  messages from or about them, are shown as "involved" with no details. They are left out of searches and filters, and
  can't be answered.
- **Wait, don't self-handle.** When every administrator is involved, nothing is handed back to the involved one. Items
  wait. Alerts go to the uninvolved administrators only, or to the support address (`SUPPORT_EMAIL`) when there are none.
  The admin overview shows the involved admin a "Waiting for another administrator" count instead.
- **Becoming a client.** An administrator asking for therapy, or starting a group as a client, needs a date of birth and
  a verified email, like anyone else.
- **Organisations** aren't care. A platform admin can't act on an organisation they or a ward run or belong to (retry
  an invoice, lift a billing suspension, review its payout account, pay it out).

## Test data

Local and CI (testing) only (`DatabaseSeeder` -> `AdminClientAndSessionEndDemoSeeder`). Passwords are `password`. See
`documentation/seeded-data.md` ("Administrators as clients and session end confirmation").

| Account or record | Use it for |
|---|---|
| `suspension_demo_normal_admin` (normal administrator) | The administrator who is a client. Client of **"Admin Client Demo Therapy"**, with `admin_client_demo_counsellor`. |
| `admin_client_demo_counsellor` (Dr. Abena AdminClient, verified) | Their counsellor. Locked for `suspension_demo_normal_admin` while the therapy is active. |
| "Admin Client Demo: held session" | Held a week ago, in that therapy. |
| "Admin Client Demo: disputed end" | Waits for its end (asked for by the counsellor 80 hours ago) with an **open review the admin raised as the client**. It isn't confirmed automatically while that is open. |
| `suspension_demo_admin` (super administrator, uninvolved) | Sees and decides that review, and can act on Dr. Abena AdminClient. |

To add only this data to an existing local database:
`docker compose exec -u www-data php php artisan db:seed --class=AdminClientAndSessionEndDemoSeeder`.

## How to try it

The app runs at http://localhost:8000. Emails are caught by Mailpit: http://localhost:8027.

1. **A client's page, not an admin's.** Sign in as `suspension_demo_normal_admin` and open "Admin Client Demo Therapy"
   (from their therapies list, or `/therapies/{id}`).
   - Expected: the page shows client actions only. There is no admin "delete" panel and no admin "Close session".
   - The disputed session offers no "Confirm end", and no "Something's wrong with this session" (a review is already
     open). In the session list it reads "An administrator is deciding this session's end."
   - Ending or deleting it through the API is refused with the same message.
2. **Their review isn't theirs to decide.** As the same admin, open Admin -> Requests to resolve -> "Sessions awaiting a
   decision" (`/administrator/session-end-reviews`).
   - Expected: "Admin Client Demo: disputed end" is **not listed**, and the overview counts it under "Waiting for
     another administrator".
   - Pasting its review URL (copied from step 3) gives "That review no longer exists."
3. **Another administrator decides.** Sign in as `suspension_demo_admin` and open the same list.
   - Expected: the review is listed (reason "A concern was raised"). Its page shows the client's words, and opening it
     is recorded in the admin read log.
   - Decide "held" or "abandoned" with a reason of at least 10 characters.
   - Expected: the client and the counsellor get an in-app notice and an email (Mailpit) about the outcome, which never
     says who decided or why.
4. **The counsellor lock.** As `suspension_demo_normal_admin`, open Admin -> Counsellors
   (`/administrator/counsellors`) and find Dr. Abena AdminClient.
   - Expected: the row is marked as involved and offers no actions. Direct requests (verify, fee waiver, payout) are
     refused with "You're a client of this counsellor, so another administrator has to handle this."
   - As `suspension_demo_admin`, the same row has its usual actions.
5. **The lock lifts when care ends.** End "Admin Client Demo Therapy" as its client (after the disputed session has been
   decided), then try step 4 again.
   - Expected: the counsellor is no longer locked for that admin.

## Privacy and audit

- An involved row in an admin list shows no sender, date or amount, so it can't be read around the mask.
- Every admin read of therapy content or a participant's words still goes to the read log, as before, and only an
  uninvolved administrator can make one.

## Follow-ups

- SCRUM-589: the failed-refunds list and payout history still show the admin's own-care rows (read-only; every action
  on them is refused). `User::lacksGuardianCover` still exempts administrators, so a minor admin-client would skip the
  guardian-cover rule.
