# Session end and confirm rules (SCRUM-539) and stuck refund alerts (SCRUM-549)

Two small follow-ups, shipped together. The judgment calls behind both are in `documentation/decision-log.md`, under
"SCRUM-539 / SCRUM-549".

## SCRUM-539: who may end a session, and who confirms

Starting and ending a session take two people. One asks: the session goes to `IN_SESSION_CONFIRMATION` or
`HELD_CONFIRMATION`. Someone on **the other side** confirms. A counsellor (or an administrator) confirms a client's or
member's request. A client or member confirms a counsellor's.

### What changed

- **Ending needs a session that started.** `POST /api/sessions/{id}/end` returns **422** ("Only a session that has
  started can be ended.") unless the session is `IN_SESSION`, or `HELD_CONFIRMATION` (confirming the other side's end).
  A finished session gets its own message: "held, so it can no longer be changed" for a held one, "already finished" for
  a failed or abandoned one. This applies to everyone, administrators included. Before, any participant could "end" a `PENDING` or
  `IN_SESSION_CONFIRMATION` session past its end time. Once the other side confirmed, it became `HELD`, which billed it
  and awarded a star for a session that never started. A session nobody started is still closed by the scheduler's
  no-show sweep (`FailUnheldSessionsAction`) or "mark failed".
- **Only the other side is offered the confirm actions.** The session resource now sends `viewerConfirms`, worked out
  for the person viewing it by the server's own rule. It is `true` if they may confirm what is waiting, `false` if not,
  and `null` when nothing is waiting. It is about the viewer only and never names whoever asked. The session status bar
  (therapy and chat pages) offers "Start session for you" / "End session for you" only when it is `true`. The chat's
  "please start/end the session on your end" prompt follows the same flag.
  - In a group, member B is no longer offered to confirm member A's request, which the server always refused.
  - The creator of a counsellor-created group, who isn't in the group's counsellors list, is now offered it.
- **A session waiting for your end confirmation stays on your page.** Once the other side has ended it, it shows in the
  status bar ("Running N min over") on the therapy or group page and its chat, even after a reload, until you confirm.
  It no longer disappears because its end time has passed.
  - It is shown only to someone who may confirm it (the other side), and only if it ended within the last 7 days.
  - Whoever asked, and anyone on their side, doesn't get it as their session.
  - It never blocks creating the next session.
- **Edge cases.** If whoever asked no longer exists, only an administrator can confirm. An administrator who is a member
  of the group (or the client of a 1:1) counts as a member or client, not as staff.
- **Group members can end a session.** Before, only a group's creator, its counsellors and administrators could. In a
  group run by a counsellor, nobody could ever confirm the counsellor's end, because the members are the only other side.
  Members still can't "mark failed".
- **Ending is gated like starting.** While a therapy is paused for a minor's missing guardian, or its counsellor is
  suspended, nobody ends or confirms an end, including the counsellor of a paused 1:1. The page hides "End session"
  while paused.

### How to try it

Seeded by `SessionSideDemoSeeder` (see Test data). Use three browsers or private windows. Each needs its own sign-in.

1. **Starting, in a group.** Sign in as `sessionside_demo_ama` and open "Session Side Demo Group -- Starting". The status
   bar shows "Ready to start" with **Start session for you**. Click it. The session waits for confirmation.
2. Sign in as `sessionside_demo_kofi`, another member, and open the same group. The bar shows the session started, but
   there is **no "Start session for you"**, and no "please start the session on your end" message.
3. Sign in as `sessionside_demo_counsellor` and open the group. **Start session for you** is offered. Click it: the
   session is live (`IN_SESSION`).
4. **Ending, in a group.** As `sessionside_demo_ama`, open "Session Side Demo Group -- Ending". Its session is past its
   end ("Running over"). Click **End session for you** and confirm.
5. As `sessionside_demo_kofi`: no "End session for you". As `sessionside_demo_counsellor`: "End session for you" is
   there. Confirm it, and the session is held.
6. Try the reverse: the counsellor starts or ends, and any member, including the anonymous `sessionside_demo_esi`,
   confirms.

Run the seeder again to reset both sessions (see Test data). The 422 for ending a session that never started is covered
by Pest. The page never offers that action, so trying it needs a direct API call.

## SCRUM-549: refunds stuck in PENDING or PROCESSING

A refund in progress keeps its payment's counsellor earnings out of payouts. Before this change, nothing settled a refund
that stayed `PENDING` or `PROCESSING`, so the earnings were held for good and nobody was told.

### What changed

- A daily scheduled command, **`php artisan payments:alert-stuck-refunds`** (07:00, on one server, without overlapping),
  finds refunds `PENDING` or `PROCESSING` for longer than **`PAYMENTS_STUCK_REFUND_ALERT_AFTER_DAYS`** (default 3) days
  since approval.
- For each one with a Paystack refund id, it asks Paystack (`GET /refund/{id}`, the same lookup and checks
  `ProcessRefundJob` uses). A definite, matching answer ("processed" or "failed") is recorded the usual way, with history
  source `STUCK_LOOKUP`. That releases or reverses the held earnings and tells the client. An unclear answer or a network
  error leaves the refund as it is. A refund with no Paystack id can't be looked up.
- Every platform administrator not involved in the payment gets **one** alert per refund still unsettled. Left out:
  the requester/payer, a counsellor whose earning it holds, and, for an organisation-financed payment, that organisation's
  admins. The alert is an email and an entry in the notification center ("A refund is stuck").
  It never says who the client is, why they asked, or any reference. The email has the refund's internal id, amount,
  status, age, and a link to Admin -> Refund requests. `refunds.stuck_alerted_at` records the alert, so a re-run never
  sends it again. Alerted refunds are still looked up every day.

### How to try it

1. Seed (see Test data), then sign in as the super admin (`mr_robertamoah`) in a browser.
2. Run the sweep: `docker compose exec -u www-data php php artisan payments:alert-stuck-refunds`. On a freshly seeded
   database it prints `{"resolved":0,"alerted":3,"stillStuck":0}`. Three refunds are alerted:
   - the demo refund;
   - `PaymentHistoryDemoSeeder`'s PROCESSING refund (3 months old);
   - `OrganizationReconciliationDemoSeeder`'s PROCESSING refund (4 weeks old).

   None of them has a Paystack refund id, so nothing calls Paystack. The 1-day-old demo refund is under the threshold and
   isn't alerted. On an older local database the count is higher: the demo PENDING refund and
   `OrganizationPayoutDemoSeeder`'s PENDING refund (dated when seeded) pass the threshold after 2 and 3 days.
3. The queue worker sends the alerts. Open Mailpit (http://localhost:8027): "A refund is stuck", with "Refund #<id>: GHS
   120.00, status PROCESSING, approved 5 days ago" and an **Open refunds** button. The bell shows the same alert, with no
   id.
4. Run the command again: `{"resolved":0,"alerted":0,"stillStuck":3}`, and no new email.
5. To try it again, re-run the seeder (below). It puts the demo refunds back as never alerted.

To try a lower or higher threshold, set `PAYMENTS_STUCK_REFUND_ALERT_AFTER_DAYS` in `.env.docker`, then recreate the php
and queue containers.

## Test data

Every account's password is `password` (see `documentation/seeded-data.md`).

- **SCRUM-539**, `SessionSideDemoSeeder`: `sessionside_demo_counsellor` (Dr. SessionSide Counsellor) runs "Session Side
  Demo Group -- Starting" (session "Session Side Starting Session": online, PENDING, live from 5 minutes before seeding
  to 55 after) and "Session Side Demo Group -- Ending" (session "Session Side Ending Session": online, IN_SESSION, its
  end 10 minutes before seeding). The members are `sessionside_demo_ama`, `sessionside_demo_kofi` and
  `sessionside_demo_esi` (anonymous). As in a group made through the app, the creator counsellor is not in the group's
  counsellors list. Reset or refresh with `docker compose exec -u www-data php php artisan db:seed
  --class=SessionSideDemoSeeder`. Do this when the starting session's hour has passed or after trying the flow.
- **SCRUM-549**, `StuckRefundDemoSeeder`: `stuckrefund_demo_client` paid `stuckrefund_demo_counsellor` (Dr. StuckRefund
  Counsellor) twice for "Stuck Refund Demo Therapy". Refund `stuckrefund_demo_refund_stuck` is GHS 120.00, PROCESSING,
  approved 5 days ago, with no Paystack id, so it is alerted without any network call. Refund
  `stuckrefund_demo_refund_recent` is GHS 80.00, PENDING, approved 1 day ago, so it is left alone. Both counsellor
  earnings stay PENDING (held). Reset with `docker compose exec -u www-data php php artisan db:seed
  --class=StuckRefundDemoSeeder`; this resets only these two refunds. The alerts go to the super admin `mr_robertamoah`,
  and to any other seeded admin not involved in the payment (not the requester/payer). The other seeded refunds the
  command also alerts are listed under "How to try it".

On an existing database, run `php artisan migrate` first (`2027_01_01_000004`, `2027_01_01_000005`), then the two
`db:seed --class=...` commands above.
