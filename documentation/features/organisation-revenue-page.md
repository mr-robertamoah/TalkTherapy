# Organisation revenue page (SCRUM-546, P8-6)

A provider organisation takes an agreed share of its counsellors' personal-payment earnings (SCRUM-541/542) and
withdraws it to its approved payout account (SCRUM-544/545). This page lets the organisation's **owners and admins** see
all of it in one place: what the share has earned, where that money is now, and every payout. It never shows who paid.

## What was built

- **Page**: `GET /organizations/{id}/revenue` (`organizations.revenue`), an Inertia page (`Organization/Revenue.vue`).
  It is linked from the dashboard's Payouts section ("See all revenue and payouts"). It is read-only: owners still
  withdraw on the dashboard.
- **Who**: any OWNER or ADMIN of the organisation. Members, affiliated counsellors, admins of other organisations and
  strangers are sent home with "You are not authorized to manage this organization." A missing organisation gets the
  same response. Every action checks this itself (`EnsureUserIsOrganizationAdminAction`), not only the controller.
- **Behind the flag**: with `PAYMENTS_ORGANIZATION_REVENUE_SHARE_ENABLED` off, the route is a 404 and the dashboard
  link isn't shown (the Payouts section isn't shown either).
- **Where the money is** (all time, per currency, never added across currencies):
  - Available to withdraw ("Available once payouts resume" while payouts are on hold; "Pending (not payable to this
    account)" for a currency the payout account can't receive)
  - Waiting (not payable yet: a refund is in progress)
  - In a payout being sent
  - Paid out
  - Reversed (payment refunded)

  It also shows the hold sentence when payouts are on hold (for example "billing is suspended"), and marks a currency
  the payout account can't receive.
- **Earnings tab**: one row per **calendar month (UTC), counsellor, currency, status and share %**. Each row shows the
  number of payments, the share %, the counsellor earnings it applies to, and the organisation's share. There is never
  a row per payment, and nothing about the client, therapy, session, payment reference or refund. Anonymous therapies
  look exactly like any other, because nothing about the therapy is read.
- **Payouts tab**: one row per payout, showing its amount, status, requested and last-update dates, and its own
  reference (`org_payout_...`). A failed payout says why in plain words, for example "Not sent: the organisation's
  billing was suspended" or "The bank or mobile money transfer did not go through", and that its shares went back to
  the balance, except any whose payment was refunded. Paystack's own text is never shown.
- **Filters** (the shared payment-history filters):
  - dates: on **earnings, whole months** (`?from=2026-11&to=2026-12`, month pickers), so a narrow range can never
    single out one payment (a day sent for earnings is snapped to its month); on **payouts, inclusive days** in UTC.
    Switching tabs converts the dates;
  - status, from that list's own statuses;
  - counsellor (earnings only).

  There are 20 rows a page, with numbered pages in the URL (`?page=2`) that keep the filters. A page past the end says
  "No more rows on this page" with a link back to page 1. A bad filter returns to the page with the error shown.
- **Platform stats** (Admin -> Overview, money table): two new rows, **Organisation revenue shares (not reversed)** and
  **Organisation payouts paid**. They are counted apart from platform fees and counsellor payouts, and the existing row
  is now labelled "Counsellor payouts paid".
- **Admin -> Payouts** already lists organisation payouts and payout accounts waiting for review (SCRUM-545/554/553),
  in the "Organisations" and "Payout accounts" tabs.

## Test data

Seeded by `OrganizationRevenuePageDemoSeeder` (local and testing only; `DatabaseSeeder` calls it). Password for every
account: `password`. Set `PAYMENTS_ORGANIZATION_REVENUE_SHARE_ENABLED=true` in `.env.docker` and recreate the php
container first. To add it to an existing local database:
`docker compose exec -u www-data php php artisan db:seed --class=OrganizationRevenuePageDemoSeeder`.

| Username | Use it to |
|---|---|
| `orgrevenue_demo_owner` | See the page as an owner. |
| `orgrevenue_demo_admin` | See the page as an ADMIN (not an owner): same page. |
| `orgrevenue_demo_counsellor` | Be refused: an affiliated counsellor, not an admin. |
| `orgpayouts_demo_owner` | Be refused: owner of a different organisation (SCRUM-545 seed). |

Organisation: **"Organisation Revenue Demo Organisation"**. See `documentation/seeded-data.md` for what it holds.

## How to try it

1. Log in as `orgrevenue_demo_owner`, open **My organisations**, then the organisation's dashboard. In the Payouts
   section, choose **See all revenue and payouts** (`/organizations/{id}/revenue`).
2. **Where the money is** (GHS):
   - available to withdraw: GHS 207.00 (last month's and this month's shares);
   - paid out: GHS 999.00;
   - reversed: GHS 40.50;
   - no hold message.
3. **Earnings**: 20 rows on page 1, 3 on page 2.
   - "Dr. OrgRevenue Ama" has one row a month, at 20%.
   - "Dr. OrgRevenue Kofi" has one row a month for the last 8 months, at 15%. These are the anonymous therapy's
     payments, and they look like any other row.
   - This month Kofi also has a **Reversed** row.
   - Filter **Counsellor = Dr. OrgRevenue Kofi, Status = Not paid out yet**: two rows. Page 2's link keeps the filter.
   - The From/To pickers choose months. Try `?from=<this month>-05&to=<this month>-05` in the URL: the page snaps it
     to the whole month and shows the month in the pickers.
4. **Payouts**: 14 rows, newest first.
   - The newest is **Failed**: "The bank or mobile money transfer did not go through...". The seeded Paystack text is
     not shown.
   - One is **Failed** because "the organisation's billing was suspended".
   - The other 12 are **Sent**.
   - Filter Status = Failed: two rows.
5. Log in as `orgrevenue_demo_counsellor` (or `orgpayouts_demo_owner`) and open the same URL. You are sent home with
   the "not authorized" alert.
6. As a platform administrator, open **Admin -> Overview**, choose **All time**, and see "Organisation revenue shares"
   and "Organisation payouts paid" in their own rows.
7. Try it at 390px wide: the balances and rows stack as cards.

## Tests

- `tests/Feature/OrganizationRevenuePageTest.php`: access (owner, admin, member, affiliated counsellor, other
  organisation, stranger, missing organisation, guest, flag off), the actions' own checks, exact row keys, nothing
  identifying for an anonymous therapy's or a refunded share, grouping, month-granular earnings filters (a day snaps to
  its month), paging, payout failure codes, the summary, platform stats, a removed admin refused, and the demo seed. The
  grouping and filter/paging tests are also in the `mysql-revenue` group, which CI runs on MySQL 8.
- `tests/js/organizationRevenue.test.mjs`: query building, date conversion between tabs, statuses matching the PHP
  enums, and every failure code worded.
