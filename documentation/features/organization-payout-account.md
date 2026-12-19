# Organisation payout account (SCRUM-544, P8-4)

A provider organisation that takes a revenue share of its counsellors' earnings (SCRUM-541/542) needs somewhere to be
paid. This adds that account: an **owner** adds or changes it, Paystack resolves it, and a **platform administrator**
approves or rejects it after checking that the account name matches the organisation's legal name. Payouts to
organisations come in P8-5; this ticket only stores and reviews the account.

## What was built

- **One account per organisation** (`organization_payout_accounts`): bank account (NUBAN) or mobile money, the bank or
  network, Paystack's account name, the **masked** number only (`**** 1234` -- the full number goes to Paystack and is
  never stored or shown), the currency, Paystack's recipient code, and an optional **tax identification number**
  (encrypted at rest).
- **Owner only.** Only an OWNER of a **verified provider** that hasn't been deleted can add or change it. Org ADMINs see
  it but can't change it and never see the tax number. Members, outsiders and platform admins can't set it.
- **Review.** Every new account and every change starts at **Waiting for review** (`PENDING_REVIEW`), with the last
  decision cleared. A platform admin approves it, or rejects it with a reason, on the admin payouts page. Administrators
  review; nobody but an owner can edit. The review row shows Paystack's account name beside the legal name **as
  verified** (from the accepted verification request) and the current legal name, flagged when they differ; the
  "matches / differs" hint compares with the verified name. A platform admin who helps run the organisation (or
  submitted the account) can't review it, and an account whose submitter is no longer an owner can only be rejected --
  the row says why its buttons are disabled. The tax number shows masked (last 4) to platform admins; owners see it in
  full. Past the oldest 50 waiting, the list says "Showing the oldest 50 of N".
- **The wait.** An approved account can be used for payouts only from `usable_from` = approval time +
  `PAYMENTS_ORGANIZATION_PAYOUT_ACCOUNT_WAIT_HOURS` (default 72, never less than 24).
  `OrganizationPayoutAccount::isUsableForPayouts()` is the check P8-5 will use.
- **Limits.** An organisation's account can be submitted at most 5 times an hour, and each person can resolve at most 30
  accounts a day with Paystack (counsellor payout destinations and organisation accounts together). A failed form never
  flashes the account number or tax number back into the session.
- **Audit and notifications.** Each event (created, changed, approved, rejected) is a row in
  `organization_payout_account_events` (append-only, like `organization_billing_suspension_events`), and every owner and
  admin of the organisation is notified (in-app, plus email when their email is verified; always sent). On added and
  changed, the organisation's contact email (its profile's email) is emailed too. Platform admins are notified when an
  account is added or changed and waits for review -- not again for a re-submission while it is still waiting. Each
  event row snapshots the revision, masked number, bank, account name and the organisation's legal name at that moment. Notifications carry the masked number, bank,
  status and rejection reason only -- never the full number or the tax number.
- **Feature flag.** Everything is behind `PAYMENTS_ORGANIZATION_REVENUE_SHARE_ENABLED`: with it off, both routes are a
  404 and neither page shows the section.

Also in this change, on the counsellor settings page's **Payouts** section:

- "Set up a payout destination first." under the disabled Withdraw button is now a button that opens the same payout
  destination form as the section's Edit button.
- "Not in your payout currency" no longer shows under the pending balance when no payout destination exists (also on
  the full earnings page). A balance is labelled withdrawable or not only once there is a payout currency, and a lone
  balance in the currency the Available Balance already shows isn't repeated.

## Routes

| Method | Path | Name | Who |
|---|---|---|---|
| POST | `/organizations/{organizationId}/payout-account` | `organizations.payout_account.store` | an owner (throttled 10/min) |
| POST | `/administrator/organization-payout-accounts/{accountId}/review` | `admin.organization_payout_accounts.review` | a platform admin; body `decision` (`approve`/`reject`), `reason` (required to reject), `revision` (the one shown) |

The account is shown on the existing organisation dashboard (`/organizations/{id}/dashboard`) and the admin payouts
page (`/administrator/payouts`).

## How to try it

1. Turn the flag on in `.env.docker`: `PAYMENTS_ORGANIZATION_REVENUE_SHARE_ENABLED=true` (optionally
   `PAYMENTS_ORGANIZATION_PAYOUT_ACCOUNT_WAIT_HOURS=72`), then `docker compose up -d --force-recreate php queue`.
2. Seed the demo data if your database predates this change:
   `docker compose exec -u www-data php php artisan migrate` then
   `docker compose exec -u www-data php php artisan db:seed --class=OrganizationPayoutAccountDemoSeeder`.
3. **Owner, adding:** log in as `orgpayout_demo_owner` / `password`, open My Organisations, then the
   **"Payout Account Demo Clinic -- New"** dashboard. The **Payout account** section says "No payout account yet." Click
   **Add payout account**. The form names the legal name the account must match. Submitting needs Paystack's test
   keys to resolve a real test account (`PAYSTACK_SECRET_KEY` in `.env.docker`); with a working key you land back on
   the dashboard with "Waiting for review".
4. **Owner, the other states:** the **-- Pending**, **-- Approved** and **-- Rejected** clinics show each state: the
   approved one says "Approved. Payouts can be sent to it from ..." (about 71 hours after seeding), the rejected one
   shows the reason. The owner sees the tax identification number (Pending: `C0012345678`) and a **Change payout
   account** button, which warns that a change goes back to review.
5. **Org admin (not an owner):** log in as `orgpayout_demo_admin` / `password` and open **"Payout Account Demo Clinic --
   Pending"**. The account shows with the masked number, but no tax number and no button -- "Only an owner can add or
   change the payout account."
6. **Platform admin:** log in as the super admin (`mr_robertamoah`), open **Administrator -> Payouts**. **Organisation
   payout accounts** lists the pending clinic, with its verified legal name (and the current one) beside Paystack's
   account name ("matches verified name"), and the tax number as `**** 5678`.
   **approve** asks to confirm; **reject** needs a reason. Afterwards the row leaves the list, and the owner and admin
   get a notification (bell, and Mailpit at http://localhost:8027).

## SCRUM-553 follow-up

Only an owner can change the legal name or registration number now. On a verified organisation, a change sends the
payout account back for review and is recorded and announced. The review row has a **Checks** column that lists owner
and admin changes since the last approval or verification (at least 90 days) and flags an account also used by another organisation or a counsellor. The
account can't be changed (or approved) for 72 hours after an owner or admin is removed or demoted, and such a change
sends it back for review too. See
`documentation/features/organisation-identity-hardening.md`.

## What success looks like

- After approval the dashboard says when payouts can start (approval + the wait); after rejection it shows the reason.
- `organization_payout_account_events` gains one row per event, with the actor (and the reason for a rejection).
- No full account number anywhere: not in the database, the page props, or any notification.
- With the flag off, both routes answer 404 and neither page shows the section.

## Test data

Seeded by `OrganizationPayoutAccountDemoSeeder` (local/testing only; skipped once `orgpayout_demo_owner` exists). All
passwords `password`; see `documentation/seeded-data.md`. Each clinic has an accepted verification request carrying its
legal name, so the review compares with a verified name.

| Account / record | Use it for |
|---|---|
| `orgpayout_demo_owner` | Owner of all four clinics below -- add, see and change accounts. |
| `orgpayout_demo_admin` | ADMIN (not owner) of "-- Pending" -- read-only view, no tax number. |
| "Payout Account Demo Clinic -- New" | Verified provider, no account yet. |
| "Payout Account Demo Clinic -- Pending" | GCB Bank `**** 4821`, waiting for review, TIN `C0012345678` (admins see `**** 5678`). |
| "Payout Account Demo Clinic -- Approved" | MTN Mobile Money `**** 3907`, approved an hour before seeding (still inside the 72-hour wait). |
| "Payout Account Demo Clinic -- Rejected" | GCB Bank `**** 1150`, account name "Kwame Mensah", rejected with a reason. |
| `mr_robertamoah` (super admin) | Reviewing on `/administrator/payouts`. |

## Tests

`tests/Feature/OrganizationPayoutAccountTest.php` (owner-only, eligibility, flag off, change resets review, approve /
reject rules incl. a submitter no longer an owner, the wait and its 24-hour minimum, events and their snapshots,
notifications incl. the contact email, the per-organisation and per-person limits, no flashing, masking, tax number
encryption and visibility, verified legal name, the admin row's review flags and count, append-only triggers, the
seeder); `tests/Feature/CounsellorEarningHistoryTest.php` (`hasPayoutDestination`);
`tests/js/counsellorPayouts.test.mjs` (the pending-balance labels).
