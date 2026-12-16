# Splitting the organisation's share at earning time (SCRUM-542, P8-2)

## What was built

When a client pays with their own card (a personal payment) for a therapy, a session or a group place, each counsellor's
earning is now split three ways if that counsellor has agreed a revenue share with a provider organisation (SCRUM-541):

```
gross = platform fee + organisation share + counsellor net
```

- The organisation's claim is a new **`organization_earnings`** row (PENDING), written in the same locked database
  transaction as the counsellor earning, with a `GENERATION` row in `organization_earning_status_histories`. It copies
  the exact terms row used, the base amount, the basis points and the currency, so the amount can always be explained.
- The counsellor earning records `organization_share_amount` and `revenue_share_organization_id` (who was paid the
  share -- not `organization_id`, which on payments means who paid), and its `net_amount` is what the
  counsellor is actually paid (payout totals already sum `net_amount`).
- One share per counsellor earning: `organization_earnings.counsellor_earning_id` is unique, and earnings are generated
  once per transaction, so a retry or webhook replay never adds a second one.

### How the share is computed (`ComputeOrganizationRevenueShareAction`, the only place)

1. **Base** = gross - the platform fee that would apply **without** any waiver.
2. **Share** = `intdiv(base x bps, 10000)` (rounded down; the part of a pesewa stays with the counsellor).
3. **Net** = gross - the fee actually taken - share. Nothing is ever paid beyond what was collected.

When a commission-free period (platform-wide or the counsellor's own) waives the fee, the counsellor keeps the whole
waived amount and the share stays the same: GHS 100.00 at 10% fee and 20% share is fee 10.00 / share 18.00 / net 72.00
normally, and fee 0.00 / share 18.00 / net 82.00 while the fee is waived.

### Which terms apply (`ResolveCounsellorRevenueShareTermsAction`)

The counsellor's affiliation must be **ACTIVE**, the organisation a verified provider that isn't deleted
(`Organization::canTakeRevenueShare()`), and the affiliation's latest terms row **in effect when checkout started**
(`effective_from <= transactions.created_at`) must carry a share above 0%. Terms agreed after the payment started
don't reach back to it. And never more than is agreed **now**: the affiliation's current terms must carry a share too,
and the lower of the two applies (so a counsellor re-affiliated on no share, or a smaller one, isn't charged an old
share agreed before their affiliation ended).

No share is ever taken on:
- an organisation's card charge, an old organisation charge without a breakdown, or a retainer settlement (the
  organisation is the payer);
- an organisation's payment-method check (no earning at all);
- ended or pending affiliations, unverified, non-provider or deleted organisations, terms without a share (or 0%).

A group's counsellors are each split by their own terms (one may share with a clinic, another not, a third with a
different clinic).

### On screen (the counsellor only)

- **Earnings and payouts** (`/counsellor/{counsellorId}/earnings`): an earning with a share shows **Organisation share**
  and **Shared with** (the organisation's name) between "Fee waived" and "Net". Earnings without a share don't show
  these two fields. The same in a payout's "Show its earnings" list.
- **CSV** (Download CSV on that page): two new columns, `Organisation share` and `Shared with`, empty when there is no
  share -- the page and the file still have exactly the same fields.
- **Settings > Payouts** pending list: "gross GHS 150.00 − fee GHS 15.00 − Revenue Share Split Demo Clinic share
  GHS 27.00 = GHS 108.00".
- The client's payments page and PDF receipt are unchanged: the client paid the gross and never sees the split.
- Another counsellor, or the organisation's own admins, can't open a counsellor's earnings (403, as before). The
  organisation's revenue page is P8-6.

## The feature flag

`config('payments.organization_revenue_share.enabled')`, from **`PAYMENTS_ORGANIZATION_REVENUE_SHARE_ENABLED`** (default
`false`). Off: no organisation earning is written and every earning is gross - fee = net, exactly as before. Turning
it on affects earnings generated from then on; turning it off again leaves shares already taken as they are.

## Not in this ticket

- **Refunds (P8-3):** done in SCRUM-543 -- a successful refund now reverses the organisation's PENDING share with the
  counsellor's earning, and flags one already paid out. See `documentation/features/refund-reverses-organization-earnings.md`.
- **Payouts to organisations (P8-4/P8-5):** nothing pays an organisation yet; `organization_earnings` has no payout
  column until the payouts table exists.
- **Admin platform stats** still report the platform fee only (organisation shares are not platform revenue, so the
  figures stay correct); a separate "organisation shares" figure is not added.

## How to try it

1. Seed (local only): `docker compose exec -u www-data php php artisan db:seed --class=OrganizationRevenueShareSplitDemoSeeder`
   (after `docker compose exec php php artisan migrate`). The seeded payments are split whatever the flag says.
2. Sign in as `revshare_split_demo_counsellor` / `password`.
3. Open **Settings > Payouts** (`/counsellor/{counsellorId}/settings#payouts`): two pending earnings, each with the
   clinic's share, and an Available Balance of **GHS 165.60**.
4. Click **See all earnings and payouts** (`/counsellor/{counsellorId}/earnings`): three earnings, each with
   "Organisation share" and "Shared with: Revenue Share Split Demo Clinic". Download the CSV and compare.
5. To see a live payment split: set `PAYMENTS_ORGANIZATION_REVENUE_SHARE_ENABLED=true` in `.env.docker`, recreate the php and
   queue containers (`docker compose up -d --force-recreate php queue`), and pay for a session of
   `revshare_split_demo_counsellor` (or `revshare_demo_agreed_counsellor`, 15%) with a client's own card in the Paystack
   test mode. The new earning shows the split. Then set it back to `false`.

### Expected numbers (default 10% platform fee)

| Payment | Gross | Fee | Clinic share (20%) | Counsellor net | Earning status | Clinic's earning |
|---|---|---|---|---|---|---|
| Therapy | 150.00 | 15.00 | 27.00 | 108.00 | Pending | Pending |
| Session | 80.00 | 8.00 | 14.40 | 57.60 | Pending | Pending |
| Therapy, refunded | 100.00 | 10.00 | 18.00 | 72.00 | Reversed | Reversed (SCRUM-543) |

## Test data

- `revshare_split_demo_counsellor` / `password` -- the counsellor whose clinic takes 20%, with the three earnings above.
- `revshare_split_demo_owner` / `password` -- owner of "Revenue Share Split Demo Clinic" (no revenue page yet: P8-6).
- `revshare_split_demo_client` / `password` -- the client who paid; their Payments page shows the gross only.
- `revshare_demo_agreed_counsellor` / `password` (SCRUM-541) -- 15% with "Revenue Share Demo Clinic", no payments yet:
  use them for a live payment with the flag on.

See `documentation/seeded-data.md` ("Revenue share split at earning time").

## Data model

- `counsellor_earnings.organization_share_amount` (unsigned, default 0) and `revenue_share_organization_id` (nullable,
  indexed, FK restrict -- added in place, no table copy).
- `organization_earnings`: `organization_id`, `counsellor_earning_id` (unique), `transaction_id`, `counsellor_id`,
  `organization_counsellor_compensation_id`, `base_amount`, `share_bps`, `amount`, `currency`, `status`
  (PENDING / PROCESSING / PAID_OUT / REVERSED), timestamps; index `(organization_id, status)`. Every foreign key is
  restrict: deleting an earning or a payment that has an organisation's share is refused.
- `organization_earning_status_histories`: `status`, `source` (GENERATION / PAYOUT / REFUND_RECONCILIATION / ADMIN),
  `message`, `actor_id`, timestamps.

Migrations `2026_12_29_000000` to `000002`, all reversible.

## Reconciliation (ops)

Both must return no rows:

```sql
SELECT id FROM counsellor_earnings WHERE gross_amount <> fee_amount + organization_share_amount + net_amount;

SELECT ce.id FROM counsellor_earnings ce
LEFT JOIN organization_earnings oe ON oe.counsellor_earning_id = ce.id
WHERE ce.organization_share_amount > 0
  AND (oe.id IS NULL OR oe.amount <> ce.organization_share_amount OR oe.organization_id <> ce.revenue_share_organization_id);
```

A failed share computation is logged at `ERROR` ("Cannot take an organisation revenue share ... Needs manual
reconciliation"): the organisation is owed that share.

## Tests

- `tests/Feature/OrganizationRevenueShareSplitTest.php` -- the flag, therapy/session/group splits, waivers, rounding and
  clamping, idempotency and the unique key, every no-share case, effective dating, the gross = fee + share + net
  invariant across every earning-producing path, the never-more-than-agreed-now cap (re-affiliation), a group's
  session, the flag-off path never reading terms, deletes refused by the foreign keys, the earnings page/JSON/CSV and
  Payouts section, access, the client's payment row and PDF receipt, and the demo seeder.
- `tests/Feature/CounsellorEarningHistoryTest.php` -- the CSV header gained the two columns.
- `tests/js/counsellorEarnings.test.mjs` -- the two optional fields.
