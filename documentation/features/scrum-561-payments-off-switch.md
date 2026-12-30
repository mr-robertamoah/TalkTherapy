# The "payments off" switch: simulated payments (SCRUM-561, TT-7.12)

For the February 2027 first-access test, a testing server can run with **payments off**. Every paid feature works,
and nothing is charged or paid out. Clients get paid therapies, sessions and group places for free. Counsellors and
organisations see earnings and can withdraw them. Organisations register a card and get invoices, and refunds go
through every step. Every money record made this way is marked **simulated**, labelled wherever it is shown, and
kept out of every real total. Nothing is ever sent to Paystack.

Built in eight milestones: M1 SCRUM-563 (foundation), M2 SCRUM-564 (client checkout), M3 SCRUM-565 (earnings and
payouts), M4 SCRUM-566 (organisation billing), M5 SCRUM-567 (organisation revenue and payouts), M6 SCRUM-568
(refunds), M7 SCRUM-569 (admin finance, audit, webhook, email label), M8 SCRUM-570 (demo data, this document,
switch-flip tests). The judgment calls are in `documentation/decision-log.md`, under each ticket.

## What the switch does

- **One switch: `PAYMENTS_SIMULATED`** (`config('payments.simulated')`, default `false`). Code always asks
  `App\Support\SimulatedPayments::isOn()`, never the config directly.
- **It is only allowed on a testing server.** `APP_ENV` must be exactly `local`, `testing` or `staging`, **and** neither
  Paystack key may be live (`PAYSTACK_SECRET_KEY` not `sk_live_...`, `PAYSTACK_PUBLIC_KEY` not `pk_live_...`). Anywhere
  else the app refuses to boot with the switch on. Recovery steps are in
  `documentation/operations/production-checklist.md` ("Simulated payments are off").
- **The record decides, not the switch.** Each money row has an `is_simulated` flag, set once when the row is made and
  never changed. Child rows copy it from their parent: earnings from the payment, refunds from the payment, a
  settlement from its invoice. A therapy or group started while the switch was on carries `payments_simulated_at`, and
  stays free after the switch goes off (`SimulatedPayments::appliesTo()`).
- **Nothing reaches Paystack.** Simulated records go to `SimulatedPaystackClient`, which never makes an HTTP call.
  Every simulated identifier carries the `sim_` marker (`sim_<uuid>`, `payout_sim_...`, `org_payout_sim_...`,
  `RCP_sim_...`, `AUTH_sim_...`, `org_settlement_sim_...`, `refund_sim_...`), and the real client refuses any identifier
  with it. While the switch is on, the real client refuses every call.
- **Every page says so.** While the switch is on, an amber bar at the top of every page reads "Testing: payments are
  off. Nothing is charged and no money is paid out...". Simulated rows carry a "Simulated" badge.

What each flow does while payments are simulated:

| Flow | What happens |
|---|---|
| **Client checkout** (M2) | The price shows as "GHS 120.00, free during testing" with **Continue** instead of Pay. No checkout page opens: the app records a simulated success and grants access as a real payment would. Earnings, the platform fee and any organisation revenue share are made, all simulated. The receipt PDF says "Simulated receipt ... No money was taken". |
| **Counsellor payouts** (M3) | Setting up a payout destination makes no Paystack call. Any number is accepted as "Simulated account" at "Simulated bank", with a violet warning not to enter real details. Withdraw pays out the **simulated** balance only. The payout ends SUCCEEDED, "Simulated: not sent". `/counsellor/{id}/earnings` shows a "Simulated balance" section and labels simulated rows. The CSV puts them in their own section. |
| **Organisation billing** (M4) | Card registration makes no checkout and saves a "Simulated" card (no pending credit). Pay-per-use charges and retainer invoices are simulated. A simulated invoice settles without a card, as "Simulated invoice: nothing to pay". The reconciliation page, CSV and invoice PDF show simulated records in their own "Simulated records" section. |
| **Organisation revenue and payouts** (M5) | Revenue shares from simulated payments are simulated. The revenue page has a "Simulated revenue" section. A simulated payout account still goes through the administrators' review, but is usable as soon as it is approved (no 72-hour wait). Withdraw on the dashboard pays out the simulated balance, ending "Simulated: not sent". |
| **Refunds** (M6) | A client asks, an administrator approves, and the refund completes at once: "Simulated refund: no money moved." Earnings are reversed and stars taken back, as for a real refund. A **real** payment's refund can't be approved while the switch is on (409). It waits until the switch is off. |
| **Admin finance** (M7) | Every admin figure and list is real records only. Simulated ones are in a labelled "Simulated" section on the overview, the payouts page (a **Simulated** tab), refund requests and organisation billing. The section shows only while the switch is on or once a simulated record exists. |
| **Emails** (M7) | Every email about a simulated record has a subject starting `[Simulated] ` and a first line: "Simulated: payments are simulated on this server, so this is about a simulated record. No real money moved, and nothing was sent to Paystack." Security alerts (a payout destination or payout account changed) keep their warning first, and the label comes last. It says the change itself is real. |
| **Webhook and audit** (M2, M7) | A Paystack webhook naming any simulated record is ignored and logged. `php artisan payments:audit-paid-therapies` lists simulated therapies under their own heading and never counts them in its exit code. |

**When the switch goes off:**

- Real payments resume.
- A therapy or group started while it was on stays free.
- A simulated payment still unlocks what it paid for.
- A real checkout that was in flight when the switch went on is completed as a **real** payment by Paystack's webhook.
- Simulated balances are never paid out, and no money is owed for them:
  - **Organisations:** the revenue page's simulated balance reads "Never paid out (payments are no longer simulated)",
    and the admin payouts page's simulated list reads "Never paid out: payments are no longer simulated".
  - **Counsellors:** the simulated earnings stay on `/earnings`, labelled "This is what you would have been paid".
    Withdraw is turned off while the payout destination is a simulated one, with the reason "This payout destination
    was set up while payments were simulated, so no real money can be paid to it. Set it up again with your real
    details." Once it is set up again with real details, Withdraw pays the **real** balance only.
- A simulated organisation payout account must be added again with real details (back through review and the full
  wait after approval).
- A simulated card counts as no card for real charges.

The production checklist's "Moving a server from simulated to real billing" lists the steps.

## Turning it on

- **On the testing server:** the env, email, worker and rollback steps are in
  `documentation/operations/production-checklist.md`, "The testing server for the first-access test (SCRUM-570)".
  In short: `APP_ENV=staging`, `APP_DEBUG=false`, `PAYMENTS_SIMULATED=true`,
  `PAYMENTS_ORGANIZATION_REVENUE_SHARE_ENABLED=true`, Paystack test keys or none, real email, and a running worker.
  **No demo data is seeded there** (part (a) below).
- **Locally:** set `PAYMENTS_SIMULATED=true` (and `PAYMENTS_ORGANIZATION_REVENUE_SHARE_ENABLED=true`) in `.env.docker`,
  then `docker compose up -d --force-recreate php queue reverb`. The `queue` container runs simulated payouts, refunds
  and settlements, and Mailpit (http://localhost:8027) catches their emails.
- **Check:** the amber "Testing: payments are off." bar is at the top of every page.
- **Turning it off** (rollback): `PAYMENTS_SIMULATED=false`, then recreate the containers. Simulated rows stay as they
  are: labelled, out of every real total, never paid out, never sent to Paystack.

## (a) On the test server: testers' own accounts

The test server has **no demo accounts** (the user, 2026-12-30). The only seeded account is a platform administrator,
made by the admin bootstrap (SCRUM-572). Testers sign up themselves. Until SCRUM-573 lets the administrator create and
verify users, counsellors and guardianships from the admin area, the administrator verifies what testers ask for
through the normal requests (**Administrator -> Requests**): counsellor verification, organisation verification and
age verification.

Every flow below starts from a fresh account. Success for each is the same: the flow runs end to end, every money row
carries the **Simulated** badge or label, no page asks for real card or bank details, and any email about it has a
subject starting `[Simulated] `.

1. **Accounts.** A tester signs up as a client. Another signs up and applies to be a counsellor. The administrator
   approves the counsellor's verification request. For organisation flows, a tester creates an organisation (provider
   and consumer), and the administrator verifies it.
2. **Client checkout.** The client and the counsellor start a therapy with a price, as they normally would. Its
   payment section shows "<price>, free during testing" and **Continue**. Pressing it opens no Paystack page. The
   therapy is paid, and `/payments` lists a simulated payment whose receipt says "Simulated receipt ... No money was
   taken".
3. **Counsellor payout.** The counsellor opens the settings page's **Payouts** section and sets up a payout destination
   with any number (a violet warning says not to use real details). It is saved as "Simulated account" at "Simulated
   bank". The balance from step 2 shows with the Simulated badge. **Withdraw** makes a payout that ends "Simulated: not
   sent".
4. **Organisation billing.** An owner of the verified organisation opens **Payment method** and registers a card: no
   checkout opens, and the card is saved as "Simulated". Members on a retainer have their held sessions billed to a
   simulated invoice. The reconciliation page lists them under "Simulated records". Once the month has closed, the
   daily settlement settles the invoice as "Simulated invoice: nothing to pay".
5. **Organisation revenue and payout.** The counsellor joins the organisation, and agrees terms with a revenue share.
   Payments for their therapies then make simulated shares, shown on the revenue page under "Simulated revenue". The
   owner adds a payout account (any number, saved as simulated). The administrator approves it on **Administrator ->
   Payouts** ("Organisation payout accounts"). It is usable at once, with no wait. **Withdraw** on the dashboard pays
   out the simulated balance: "Simulated: not sent", and a `[Simulated]` email to the owners.
6. **Refund.** The client asks for a refund of a simulated payment, with a violet note that no money goes back. The
   administrator approves it in the **Simulated** section of **Administrator -> Refund requests**. It completes at
   once: "Simulated refund: no money moved." The counsellor's earning is reversed. The client gets a `[Simulated]`
   email.
7. **Admin sections.** On the overview, **Payouts** (Simulated tab), **Refund requests** and **Organisation billing**,
   everything above is in the labelled Simulated section, and nothing of it is in a real figure.

## (b) Locally: the seeded demo accounts (developers and QA)

`SimulatedPaymentsDemoSeeder`, called last from `DatabaseSeeder`, **local and CI only**: it is never run on the test
server. Every account below is an adult with a verified email and the password `password`. The administrator is the
super administrator `mr_robertamoah` (password from `SUPER_PASSWORD`). The demo organisation's payout-account approval
is attributed to the first super administrator that isn't suspended (local data only). Full list:
`documentation/seeded-data.md`, "Simulated payments".

The seeder makes every row with the app's own actions, with the switch on for the seeder only. The rows are exactly
what the flows make, whether or not the switch is on locally. No email is sent while seeding. Amounts assume the
default 10% platform fee.

### Test data

| Account | What it shows |
|---|---|
| `simpay_demo_client` | Four therapies with Dr. SimPay Counsellor, all started while simulated: **"Simulated Payments Demo -- Paid Therapy"** (GHS 150, paid, already started, access granted); **"... -- To Pay"** (GHS 120, not paid: the checkout to walk through); **"... -- Refund Requested"** (GHS 100, paid, refund request waiting for an administrator); **"... -- Earlier Therapy"** (GHS 150, paid two weeks ago). `/payments` lists the three payments, each labelled Simulated. |
| `simpay_demo_counsellor` | Dr. SimPay Counsellor. A simulated payout destination ("Simulated account", usable at once). A simulated payout two weeks ago of GHS 135.00 (GHS 150.00 if that date fell in the seeded fee-free period), "Simulated: not sent". **GHS 225.00 simulated balance** (135.00 + 90.00) ready to withdraw. |
| `simpay_demo_org_owner` | Owner of **"Simulated Payments Demo Organisation"** (verified, provider and consumer). It has a simulated payout account (approved three weeks ago, usable), a simulated card, and **GHS 72.00 of simulated revenue share** ready to withdraw. A simulated payout of GHS 72.00 two weeks ago. Last month's simulated retainer invoice is **settled** ("nothing to pay"), and this month's is **open**. |
| `simpay_demo_org_counsellor` | Dr. SimPay OrgCounsellor, ACTIVE at the organisation on GHS 50.00 fixed terms with a 20% revenue share. |
| `simpay_demo_org_client` | Pays Dr. SimPay OrgCounsellor personally, per session (GHS 200). Four sessions paid: two two weeks ago (their shares were paid out), two now (GHS 36.00 of share each, still pending). |
| `simpay_demo_org_member` | On the organisation's retainer. "Simulated Payments Demo -- Retainer Therapy" has one session held last month and one this month, each a line on a simulated invoice. |

Seed it on its own (after `migrate`; it needs an administrator to exist, and is skipped once `simpay_demo_client`
exists): `docker compose exec -u www-data php php artisan db:seed --class=SimulatedPaymentsDemoSeeder`.

**Resetting the local demo data.** The seeder never changes data it already made, so after trying the flows (a
withdrawal, an approved refund) start again from a fresh database:
`docker compose exec -u www-data php php artisan migrate:fresh --seed` (it drops every local table, see
`documentation/seeded-data.md`). The seeder refuses outside local and testing, and wherever simulated payments aren't
allowed (another `APP_ENV`, or a live Paystack key), so it can't touch a real server's data.

### Walkthroughs with the seeded accounts

Turn the switch on first (see above), unless a step says otherwise. Use a private window per account.

#### 1. Client checkout

1. Sign in as `simpay_demo_client`. The amber bar is at the top.
2. Open **"Simulated Payments Demo -- To Pay"** (from Therapies). Its payment section shows "GHS 120.00, free during
   testing" and a **Continue** button. Joining its chat first shows the payment-required banner: "Payments are off
   while we test, so this is free. Press Continue."
3. Press **Continue**. No Paystack page opens. You are back on the therapy, which is now paid.
4. Open `/payments`. The new payment is listed with the **Simulated** badge. Download its receipt: the PDF says
   "Simulated receipt ... No money was taken".
5. **Success:** access granted, no checkout page, a simulated payment listed. **Paid Therapy** was already paid by the
   seeder: open it and there is no Continue, and its chat opens.
6. Optional, with the switch **off**: "To Pay" still shows "free during testing", because it was started while
   simulated. A new therapy created with the switch off asks for a real payment.

#### 2. Counsellor payout

1. Sign in as `simpay_demo_counsellor` and open the settings page's **Payouts** section (`/counsellor/{id}/settings`).
   The balance is **GHS 225.00** with the Simulated badge, and a note that nothing is sent.
2. Press **Withdraw** and confirm. The payout appears as **SUCCEEDED**, "Simulated: not sent" (once the queue worker has
   run it).
3. Open `/counsellor/{id}/earnings`: the "Simulated balance" section is gone (nothing is left to withdraw). The new payout and the one from two
   weeks ago both read "Simulated: not sent", and their earnings read "Simulated: not paid". Export the CSV: simulated
   rows come after the real ones, in their own section.
4. Optional: set up the payout destination again with any number. It is saved as "Simulated account" at "Simulated
   bank", with no Paystack call. The "payout destination changed" email arrives in Mailpit with the warning first and the
   `[Simulated]` label last.
5. **Success:** the balance goes to zero, and the payout is "Simulated: not sent". With the switch **off**, Withdraw is
   turned off, with the reason "This payout destination was set up while payments were simulated, so no real money can
   be paid to it. Set it up again with your real details." (organisations instead read "Never paid out").

#### 3. Organisation billing and payout

Needs `PAYMENTS_ORGANIZATION_REVENUE_SHARE_ENABLED=true` for the revenue and payout parts.

1. Sign in as `simpay_demo_org_owner` and open the organisation's dashboard (`/organizations/{id}/dashboard`).
2. **Payment method** (`/organizations/{id}/payment-instrument`): the card on file is "Simulated", with the badge, and
   the page says no card is charged. Register again: no checkout opens, and the card is saved straight back as
   simulated.
3. **Reconciliation** (`/organizations/{id}/reconciliation`): the real lists and totals have nothing of this
   organisation's, and the "Simulated records" section, with its own totals, lists its simulated records, including the
   two invoices. Last month's invoice reads "Simulated invoice: nothing to
   pay", and its PDF says so too (the filename ends `-simulated`). Export a CSV: the simulated rows follow a
   "Simulated records (no money moved)" row.
4. **Revenue** (`/organizations/{id}/revenue`): "Simulated revenue" shows GHS 72.00 "Would be available to withdraw",
   and last payout of GHS 72.00 reads "Simulated: not sent".
5. **Payouts** on the dashboard: **Withdraw** GHS 72.00 and confirm (the dialog says nothing is sent). The payout ends
   SUCCEEDED, "Simulated: not sent", and the owner gets a `[Simulated]` payout email in Mailpit.
6. **Success:** every money row is labelled Simulated, nothing asks for real card or bank details, and the balance is
   paid out with "Simulated: not sent".

#### 4. Refund

1. As the super administrator, open `/administrator/refund-requests`. The **Simulated** section, below the real lists,
   has the request for "Simulated Payments Demo -- Refund Requested" (GHS 100.00), with the badge.
2. Approve it. The dialog says no money moves. The refund completes at once (on the queue worker).
3. Sign in as `simpay_demo_client`. The therapy's payment section reads "Refunded" and "Simulated refund: no money
   moved." In `/payments`, the refund line is labelled the same way. The `[Simulated]` "refund succeeded" email is in
   Mailpit.
4. Sign in as `simpay_demo_counsellor`: that payment's GHS 90.00 earning is reversed. If you haven't withdrawn yet
   (walkthrough 2), the simulated balance drops by GHS 90.00. If you have, the earning was already "paid out", so it is
   flagged on its history instead (no administrator is told: there is no money to recover).
5. To ask for a refund yourself: as `simpay_demo_client`, open "Paid Therapy" and request one. A violet note says no
   money goes back but every step runs.
6. **Success:** ask, approve and complete all run; the records change as for a real refund; no money moves.

#### 5. Admin sections

Sign in as the super administrator.

1. `/administrator`: the "Platform money" table is real money only. A **"Simulated"** table follows it, with the
   simulated revenue, fees and payouts.
2. `/administrator/payouts`, **Simulated** tab: simulated counsellor payouts (Dr. SimPay Counsellor's), "Simulated
   Payments Demo Organisation" among organisations with a simulated balance (GHS 72.00, with **Pay out** while the
   switch is on), and its simulated organisation payout. The real tabs never list these.
3. `/administrator/refund-requests`: the Simulated section (walkthrough 4).
4. `/administrator/organization-billing`: the billing-problem list counts real invoices only. The Simulated section
   lists the organisation's two simulated invoices: last month's SETTLED ("nothing to pay (simulated)") and this month's
   OPEN.
5. **Success:** no simulated amount is in a real figure, and each simulated one is in its labelled section.

#### 6. Email labels

With the switch on and the queue worker running, these send labelled emails (Mailpit locally): a counsellor's payout
destination changed (walkthrough 2.4), an organisation payout (3.5), a refund approved and completed (4.2), and a refund
requested (the two administrators told). Each subject starts `[Simulated] `. Each body's first line is the simulated
notice. On a security alert, the warning comes first and the notice comes last.

## Tests

`tests/Feature/SimulatedPayments/`: one file per milestone, plus `RealAggregatesIgnoreSimulatedRowsTest.php` (no real
total counts a simulated row) and `SimulatedPaymentsSwitchFlipTest.php` (M8). The M8 file covers:

- a real checkout started with the switch off is completed as a real payment by the webhook after it goes on;
- a therapy started and paid with the switch on stays free after it goes off;
- the demo seeder's rows (with no Paystack call and no email), its admin sections (the organisation's GHS 72.00
  simulated payable balance among them), and a second run;
- its refusals: outside local and testing without `ALLOW_DEMO_SEED`; on staging with the override but a live secret or
  public key; with no administrator;
- a step failing mid-seed: everything is rolled back, and the switch, the queue connection, the clock and
  notifications are put back.
