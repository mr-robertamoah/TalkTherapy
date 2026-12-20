# Organisation payouts (SCRUM-545, P8-5)

A provider organisation's revenue share of its counsellors' personal-payment earnings (SCRUM-542) builds up as
PENDING `organization_earnings`. This pays it out: an **owner** withdraws it from the organisation dashboard, or a
**platform administrator** starts a payout on the organisation's behalf from the admin payouts page. The money goes to
the organisation's approved payout account (SCRUM-544) through a Paystack Transfer, sent the same way counsellor
payouts are.

## What was built

- **Who.** An OWNER of the organisation, or a platform administrator on its behalf. Org ADMINs see the Payouts section
  read-only (no Withdraw button); anyone else gets the same 403 whether or not the organisation exists.
- **What is paid.** Every PENDING share in the payout account's currency (other currencies are listed as not payable to
  that account and stay PENDING). Never a share whose payment has a refund PENDING/PROCESSING/SUCCESS, or whose
  counsellor earning is REVERSED. The minimum payout per currency is the counsellor one
  (`SettingsService::getMinimumPayoutAmount`, default GHS 50.00) -- **no administrator bypass**.
- **Holds.** No payout can be started, and a queued one is not sent, while (one sentence each on the dashboard):
  - the organisation is not verified, soft-deleted or not a provider (`canTakeRevenueShare()`);
  - its billing is suspended (only a failed retainer invoice suspends billing; only a platform admin lifts it);
  - it has no payout account, the account is not APPROVED, or it is still inside its wait after approval
    (`isUsableForPayouts()`).
  Nothing is netted against invoices. A counsellor's suspension does **not** hold the organisation's payout.
  The rule is `GetOrganizationPayoutHoldAction`.
- **One claim per share.** `TriggerOrganizationPayoutAction` claims in one transaction, locking the organisation row
  first, then the candidate shares' refunds (shared lock), their counsellor earnings, then the shares themselves (each
  by id) -- the refund reconciliation's order, so the two can't deadlock. Claimed shares move to PROCESSING with the
  payout's id; a second request (another owner, an administrator, a double-click) finds nothing left.
- **The payout row** (`organization_payouts`): reference `org_payout_<uuid>`, amount (minor units), currency, status
  (PENDING, PROCESSING, SUCCEEDED, FAILED -- the counsellor payout statuses), who started it, and the payout account's
  `revision` and `recipient_code` when it was started. History in `organization_payout_status_histories`; each share's
  changes in `organization_earning_status_histories` (source PAYOUT, or REFUND_RECONCILIATION for a reversal).
- **Sending** (`ProcessOrganizationPayoutJob`, queued after the claim commits; retried after 30 s, then 2 minutes).
  Before calling Paystack it checks again: organisation payouts are still switched on; and, in one transaction under
  the organisation's and then the account's lock, no share's payment is being refunded (refunds and counsellor earnings
  read with shared locks), no hold applies, and the account is still at the **same revision and recipient** the payout
  was started with (a changed account, even one approved again since, is never paid to). Otherwise the payout is
  recorded FAILED with a fixed reason ("Not sent: ...") and its shares released. The
  Paystack call itself is `SendPaystackTransferAction`, pulled out of `ProcessCounsellorPayoutJob` (whose behaviour is
  unchanged): a 5xx retries the same reference, a first-time 4xx fails, and a payout that may already have reached
  Paystack is never sent again -- Paystack is asked about the reference instead.
- **Settling** (`RecordOrganizationPayoutStatusAction`, from the job or the `transfer.*` webhook). Only shares still
  PROCESSING and tied to that payout move: SUCCEEDED -> PAID_OUT; FAILED -> back to PENDING, except a share whose
  payment was refunded meanwhile, which becomes REVERSED. SUCCEEDED and FAILED are final.
- **Webhook routing.** `ProcessPaystackWebhookJob` sends a `transfer.*` event whose reference starts `org_payout_` to
  organisation payouts; anything else goes to counsellor payouts as before. An unknown reference is ignored. For both
  kinds, an event whose `amount` or `currency` isn't the payout's is never recorded: it is logged and the job fails
  (the failed-job alert), leaving the payout as it was.
- **Notifications.** When a payout is sent or fails, every owner and admin gets `OrganizationPayoutStatusNotification`
  (in-app, plus email when their email is verified; always sent). It says only the amount, currency, status and date --
  no client, therapy, counsellor, reference or Paystack reason.
- **Feature flag.** Behind `PAYMENTS_ORGANIZATION_REVENUE_SHARE_ENABLED` (the `org_revenue_share` middleware): with it
  off both routes are a 404 and neither page shows the sections, and a payout still queued that never reached Paystack
  is not sent: it is recorded FAILED ("Not sent: organisation payouts are switched off.") and its shares come back.
  The webhook is never gated, so payouts already in flight still settle. **It must stay off in production until
  SCRUM-553.**

- **The full history** (every share as monthly totals per counsellor, every payout with why it failed) is on the
  revenue page, linked from the Payouts section -- see `documentation/features/organisation-revenue-page.md`
  (SCRUM-546).

## Routes

| Method | Path | Name | Who |
|---|---|---|---|
| POST | `/organizations/{organizationId}/payouts` | `organizations.payouts.store` | an owner (throttled 6/min) |
| POST | `/administrator/organizations/{organizationId}/payouts` | `admin.organization_payouts.store` | a platform admin (throttled 6/min) |

The Payouts section is on the organisation dashboard (`/organizations/{id}/dashboard`), under the Payout account
section. The admin's **Organisation payouts** section is on `/administrator/payouts`.

## How to try it

1. Turn the flag on in `.env.docker`: `PAYMENTS_ORGANIZATION_REVENUE_SHARE_ENABLED=true`, then
   `docker compose up -d --force-recreate php queue` (the queue worker sends the transfer).
2. If your database predates this change:
   `docker compose exec -u www-data php php artisan migrate` then
   `docker compose exec -u www-data php php artisan db:seed --class=OrganizationPayoutDemoSeeder`.
3. **Owner:** log in as `orgpayouts_demo_owner` / `password`, open My Organisations, then
   **"Organisation Payouts Demo Clinic -- Ready"**. The **Payouts** section shows **GHS 63.00** available, "The minimum
   payout is GHS 50.00.", and one past payout (GHS 72.00, Sent). The GHS 18.00 share whose payment is being refunded is
   not counted. Click **Withdraw**: a dialog asks to confirm "Withdraw GHS 63.00".
4. **What happens in development.** There is no Paystack key, so Paystack refuses the transfer. After the queue runs
   the job (refresh the page), the new payout shows **Failed**, and GHS 63.00 is available again (the shares went back
   to PENDING). The owner and the admin get a "An organisation payout failed" notification (bell, and Mailpit at
   http://localhost:8027). With Paystack test keys the transfer goes through instead: the payout shows Sending, then
   Sent (or Sent straight away in test mode), and the shares become PAID_OUT. If the php/queue containers can't reach
   Paystack at all (no internet), the outcome is unknown rather than refused: the payout stays **Requested**, its shares
   stay claimed, and the job is retried and then reported as a failed job -- the same as for counsellor payouts.
5. **Held:** open **"Organisation Payouts Demo Clinic -- Waiting"** (same owner). It says "Payouts are on hold until the
   waiting period after the payout account was approved has passed." and Withdraw is disabled.
6. **Org admin:** log in as `orgpayouts_demo_admin` / `password` and open the Ready clinic: the same figures, no
   Withdraw button -- "Only an owner can withdraw."
7. **Platform admin:** log in as the super admin (`mr_robertamoah`), open **Administrator -> Payouts**. **Organisation
   payouts** lists both clinics: Ready with GHS 63.00 and a **pay out** button (confirm first), Waiting with its hold.
   **Recent organisation payouts** shows each payout with who started it, its reference and any failure reason.

## What success looks like

- A payout's shares move PENDING -> PROCESSING -> PAID_OUT (or back to PENDING if it fails), each with a history row.
- A share whose payment is being refunded is never in a payout; one refunded while its payout waited ends REVERSED.
- Nothing is sent while a hold applies, or to an account changed since the payout was started.
- With the flag off, both routes answer 404 and neither page shows the sections.

## Test data

Seeded by `OrganizationPayoutDemoSeeder` (local/testing only; skipped once `orgpayouts_demo_owner` exists). All passwords
`password`; see `documentation/seeded-data.md`. Every share is 20% of a GHS payment after a 10% fee.

| Account / record | Use it for |
|---|---|
| `orgpayouts_demo_owner` | Owner of both clinics below -- withdraw. |
| `orgpayouts_demo_admin` | ADMIN (not owner) of "-- Ready" -- read-only view. |
| `orgpayouts_demo_counsellor`, `orgpayouts_demo_counsellor2` | The counsellors whose earnings the shares come from (Ready, Waiting). |
| `orgpayouts_demo_client` | The client who paid. |
| "Organisation Payouts Demo Clinic -- Ready" | Approved GHS account past its wait; PENDING shares GHS 27.00 + 36.00 (GHS 63.00 available); a GHS 18.00 share with a refund in progress (not claimable); a SUCCEEDED payout of GHS 72.00 a week ago with its two shares PAID_OUT. |
| "Organisation Payouts Demo Clinic -- Waiting" | Account approved an hour before seeding (held); GHS 54.00 PENDING. |
| `mr_robertamoah` (super admin) | The admin payouts page. |

## Tests

`tests/Feature/OrganizationPayoutTest.php` (owner / org admin / outsider / another organisation's owner / platform admin; the minimum with no bypass;
every hold when starting and before sending; a counsellor's suspension not holding; one claim per share; the claim's
locks and their order, asserted through a grammar that writes each lock as an SQL comment (claim, and the job's
pre-send check and settling); the flag switched off while a payout is queued; webhook amount/currency mismatches for
organisation and counsellor payouts; the 4xx-after-send lookup; refunded and reversed shares never claimed, and pay-then-refund
never paying the clinic; account revision/recipient changes; maybe-sent payouts never re-sent; 4xx/5xx/async answers;
webhook routing by prefix and settling only the payout's own PROCESSING shares; final statuses; notification content;
flag off; dashboard and admin props; the seeder). `tests/Unit/ProcessCounsellorPayoutJobTest.php` and
`tests/Feature/PaystackWebhookTest.php` pass unchanged (counsellor behaviour).
