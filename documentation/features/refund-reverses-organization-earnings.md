# Refunds reverse organisation earnings (SCRUM-543, P8-3)

## What was built

Since SCRUM-542 (P8-2) a provider organisation's revenue share of a counsellor's earning from a personal payment is its
own row in `organization_earnings`. Now a **successful refund** of that payment reconciles those rows as well as the
counsellor earnings, by the same rules (proposal section 7):

| Share status when the refund succeeds | What happens |
|---|---|
| PENDING | Becomes **REVERSED**, with a `REFUND_RECONCILIATION` history row ("Reversed -- the payment was refunded."). |
| PROCESSING (in an organisation payout) or PAID_OUT | **Never changed automatically.** Flagged once: a `REFUND_RECONCILIATION` history row with the status unchanged. The organisation's owners and admins and 2 platform admins are told, once. |
| REVERSED | Nothing (final). |

- It runs in `ReconcileRefundedTransactionEarningsAction`, in the same locked database transaction as the counsellor
  earnings (lock order: refund -> counsellor earnings -> organisation earnings), for every successful refund
  (`RecordRefundStatusAction`, from the refund job or the Paystack webhook). A replayed webhook changes nothing and
  notifies no one.
- A failed or still-processing refund changes nothing. While a refund is PENDING/PROCESSING/SUCCESS the share counts as
  "being refunded" (`OrganizationEarning::whereBeingRefunded()` / `whereNotBeingRefunded()`), for organisation payouts
  (P8-5) to skip.
- In a group payment each counsellor's share is handled on its own; only the organisation whose share was already paid
  out is told, and only about its own share.

### The notifications

- **Organisation owners and admins** -- new `OrganizationShareRefundedAfterPayoutNotification` (in-app always, email when
  their address is verified; can't be switched off). Says a payment from a client of one of its counsellors was refunded
  after the organisation's share was paid out or claimed by a payout, with each share's amount, status and the
  counsellor's display name. It **never** includes the client or payer, a therapy or session name, the refund reason or
  the payment reference. In-app: "A refunded payment affects your organisation's share", linking to My Organisations.
- **Platform admins** -- the existing "A Refunded Payment Needs Manual Review" email now also lists flagged
  organisation shares ("Organisation earning #N -- paid out, GHS 18.00, organisation X, from counsellor Y"), and for a
  flagged counsellor earning that had a share, says how much of the payment was the organisation's share and where that
  share stands (e.g. "reversed").

## How to try it

### A refunded payment's share is reversed (seeded)

1. Seed (local only): `docker compose exec -u www-data php php artisan db:seed --class=OrganizationRevenueShareSplitDemoSeeder`
   (part of `DatabaseSeeder`; skipped once `revshare_split_demo_counsellor` exists -- a database seeded before SCRUM-543
   still has the old PENDING share, so seed a fresh database to see this).
2. Look at the clinic's shares (there is no organisation revenue page until P8-6):
   ```bash
   docker compose exec db mysql -utalktherapy -psecret talktherapy -e "
     SELECT oe.id, oe.amount, oe.status, h.status AS history_status, h.source, h.message
     FROM organization_earnings oe
     JOIN organizations o ON o.id = oe.organization_id AND o.name = 'Revenue Share Split Demo Clinic'
     LEFT JOIN organization_earning_status_histories h ON h.organization_earning_id = oe.id
     ORDER BY oe.id, h.id;"
   ```
   Expected: 2700 and 1440 PENDING (each with a GENERATION row), and **1800 REVERSED** with a GENERATION row then a
   `REFUND_RECONCILIATION` row "Reversed -- the payment was refunded.". The counsellor's earning for that payment is
   REVERSED too (`revshare_split_demo_counsellor` / `password` -> earnings page).

### A live refund

With `PAYMENTS_ORGANIZATION_REVENUE_SHARE_ENABLED=true` (see `organization-revenue-share-split.md`, step 5), pay for a
session of `revshare_demo_agreed_counsellor` (15% with "Revenue Share Demo Clinic") with a client's own card in the
Paystack test mode, then refund it (client requests a refund, a platform admin approves it). When the refund succeeds,
the new share goes from PENDING to REVERSED, as above.

### The manual-review path

Nothing can mark a share PROCESSING or PAID_OUT until organisation payouts exist (P8-5), so this path is covered by
tests only (`tests/Feature/RefundReversesOrganizationEarningsTest.php`); emails would appear in Mailpit
(http://localhost:8027).

## Test data

- `OrganizationRevenueShareSplitDemoSeeder` ("Revenue Share Split Demo Clinic"): `revshare_split_demo_owner`,
  `revshare_split_demo_counsellor`, `revshare_split_demo_client` (all `password`) -- the GHS 100.00 refunded therapy
  payment's GHS 18.00 share is REVERSED. See `documentation/seeded-data.md` ("Revenue share split at earning time").
- `revshare_demo_agreed_counsellor` / `password` (SCRUM-541) for a live payment and refund.

## Not in this ticket

- Organisation payouts (P8-5): must claim through `whereNotBeingRefunded()`, leave out shares whose counsellor earning
  is REVERSED, and reverse (not return to PENDING) a refunded share when its organisation payout fails.
- Recovering money from an organisation already paid (a negative adjustment on its next payout) is a later option, not
  in P8 (proposal section 7).

## Tests

- `tests/Feature/RefundReversesOrganizationEarningsTest.php` -- pending reversed with history; processing/paid-out
  flagged once and both notifications sent once; replays; a payment with no share; org-financed refunds unchanged; a
  group with one share; only the right organisation told; a soft-deleted organisation; failed/processing refunds; the
  hold scopes; the manual-review email's share line; the organisation notification's privacy.
- `tests/Feature/OrganizationRevenueShareSplitTest.php` -- the refund and seeder tests now expect REVERSED.
- `tests/Feature/NotificationCenterTest.php`, `tests/Feature/NotificationChoicesTest.php` -- the new notification is
  worded for the center and always sent.
