# Counsellor earnings and payouts history (SCRUM-532, P4 of epic SCRUM-509)

A counsellor's full money history, on its own page, linked from the Payouts section of their settings page. It is
built on the shared payment-history read layer (`documentation/features/payment-history-backend.md`, SCRUM-529).

Before this, the Payouts section showed only unpaid earnings in the payout account's currency and the last 10 payouts.
It never said what an earning came from, and it never showed which earnings made up a payout.

## What was built

| Piece | Where | What it does |
| --- | --- | --- |
| Routes | `routes/web.php` | `counsellor.earnings` (`GET /counsellor/{id}/earnings`), the page, at 60 a minute. `counsellor.earnings.export` (`GET /counsellor/{id}/earnings/export`), the CSV, at **5 a minute**. `counsellor.payouts.earnings` (`GET /counsellor/{id}/payouts/{payoutId}/earnings`), the JSON for a payout's earnings, at 60 a minute, sent `Cache-Control: no-store, private`. All need sign-in and answer GET only. A counsellor whose counsellor role is suspended can still use them; a suspended **account** is kept on the suspended page, as for every other page. |
| `ShowCounsellorEarningHistoryRequest` | `app/Http/Requests/` | Who may look: the counsellor's own user only. It is refused the same way as the settings page (`GetOwnCounsellorForSettingsAction::ownCounsellorOrFail()`): 404 when there is no such counsellor, 403 when it isn't yours. This happens before the filters are validated. The filters are `from`/`to` (strict `Y-m-d`, 2000-2100, `to` on or after `from`), `kind` (`earnings` or `payouts`) and `page`. A bad filter redirects to the page without filters and shows the error. |
| `CounsellorEarningHistoryController` | `app/Http/Controllers/` | `index` (the page), `payoutEarnings` (a payout's earnings, 50 a page; another counsellor's payout is a 404) and `export` (the CSV). Each one calls `GetCounsellorEarningHistoryAction`, which checks ownership again. |
| `GetCounsellorEarningHistoryAction` (extended) | `app/Actions/PaymentHistory/` | Payouts now carry `withCount('earnings')`. Earnings take an optional `payoutId` from `PaymentHistoryDTO`, which is still limited to the counsellor's own earnings. |
| `PaymentHistoryRowResource` (extended) | `app/Http/Resources/` | Earning rows add `waivedFeeAmount` and `paidByOrganization`. That flag is true for a retainer invoice or a charge with `organization_id`. Payout rows add `earningsCount`. |
| `ExportCounsellorEarningHistoryAction` | `app/Actions/PaymentHistory/` | Owns the field lists: `EARNING_COLUMNS` (Date, For, Paid by, Currency, Gross, Platform fee, Fee waived, Net, Status) and `PAYOUT_COLUMNS` (Date, Reference, Currency, Amount, Status, Earnings). The page is sent the same list as `columns`, and each CSV row is built from the same row resource the page gets. Text cells that a spreadsheet would read as a formula get a leading `'`. That covers `=`, `+`, `-` and `@`, also when hidden behind spaces or a byte order mark, their full-width forms, and a leading tab, carriage return or line feed. Amounts, dates and counts stay plain numbers. The file starts with a UTF-8 byte order mark. Rows are read 50 at a time by keyset (newest first, then id), with no COUNT, so a row added while the file streams can't cause a duplicate or a gap. |
| `GetCounsellorPendingBalancesAction` | `app/Actions/Payout/` | The pending balance in every currency (one grouped query), each marked `withdrawable` if it matches the payout destination's currency. It is used on the page and in `GetCounsellorPayoutOverviewAction` (`pendingBalances`). |
| Page | `resources/js/Pages/Counsellor/Earnings.vue` | From top to bottom: an intro with a "Back to payouts" link, the pending balances, the date filter with **Download CSV**, the Earnings / Payouts switch, then one card per row and paging. On the Payouts list, **Show its earnings** loads the payout's earnings under it (**Try again** if that fails). While the form holds dates not yet applied, **Download CSV** is hidden behind "Apply the dates you entered to download them." Dates are shown in UTC, as the filter counts days and the CSV writes them. |
| Row logic | `resources/js/Support/counsellorEarnings.js` | Pure functions: what each field shows, status codes and colours, and the query. Tests are in `tests/js/counsellorEarnings.test.mjs`. That test also checks that the page knows every CSV column, reading them from the PHP source. |
| Settings link | `CounsellorPayoutsSection.vue` | **See all earnings and payouts** at the end of the Payouts section. When anything is pending in another currency, the section now lists every currency's pending balance. |
| Strings | `lang/en/earnings.php` | Used by the page and by the CSV headers and values. |
| Seeder | `database/seeders/CounsellorEarningHistoryDemoSeeder.php` | Called from `DatabaseSeeder`. See Test data. |

### What a row never shows

- The client: no name, username or anonymity hint. The label is system data only
  (`PaymentSubjectLabel::forCounsellorEarning`, `lang/en/earnings.php` `labels`):
  - a whole-therapy payment: "Therapy #{id}, started {date}";
  - a session payment or retainer line: "Session on {date}" or "Group session on {date}";
  - a group place: "Group therapy (started {date})", as in every other view.
- A therapy's, session's or group's own `name`.
- A refund's reason.

### Also fixed

With no payout destination, the Payouts section's "Available Balance" used to add up pending earnings in every
currency (GHS + USD). It now shows one currency only, the currency of the latest pending earning, and the list of
earnings under it is limited to that currency too. Every currency's own total is in the new pending balances list.
That list is only worked out for the settings page; the dashboard and the admin overview don't ask for it.

### Follow-up

- The date filter form (From, To, Apply, Clear) is now on two pages (`PaymentHistoryList.vue` and `Earnings.vue`).
  Extract it into one component; recorded as a follow-up, not done here.

## How to try it

1. Sign in as `earnings_history_demo_counsellor` (password `password`). Open your profile, then Counsellor settings,
   then **Payouts**. The URL is `/counsellor/{id}/settings#payouts`.
2. Expected in the Payouts section:
   - Available Balance is GHS 378.00.
   - A "Pending balance" list shows GHS 378.00 as Withdrawable and USD 72.00 as "Not in your payout currency".
   - At the bottom there is a **See all earnings and payouts** link. Click it.
3. On `/counsellor/{id}/earnings` (try it at 390px and at 1280px):
   - Pending balance: GHS 378.00 (3 earnings, Withdrawable) and USD 72.00 (2 earnings).
   - Earnings: 10 cards, newest first, then a second page with 4.
   - Each card shows:
     - a title like "Therapy #12, started 3 Jan 2026" or "Group therapy (started ...)";
     - a status pill: Pending, Being paid out, Paid out or Reversed;
     - Date, Paid by (Client or Organisation), Currency, Gross, Platform fee, Fee waived ("--" unless it was
       commission-free) and Net.
   - The earning from about 4 months ago is **Reversed** and paid by **Organisation**.
   - The one from about 6 months ago has Platform fee GHS 0.00 and Fee waived GHS 15.00.
   - "Earnings History Demo -- private ..." and the client usernames appear nowhere.
   - Nothing scrolls sideways at 390px.
4. Click **Payouts**. Expected: four cards.
   - A processing payout from 3 days ago (2 earnings).
   - A failed payout from 2 months ago (1 earning).
   - Two succeeded payouts (3 earnings each).
   - Click **Show its earnings** on a succeeded payout. Its three Paid out earnings appear under it.
   - On the failed payout, a note says its earnings went back to your pending balance. The one earning is shown as
     Pending.
5. Set From to a date about 3 months ago and click **Apply**.
   - The list narrows, and the URL has `?from=...`.
   - **Download CSV** downloads `talktherapy-earnings-YYYY-MM-DD.csv` (or `talktherapy-payouts-...` on the Payouts
     list). It holds the same rows and the same fields as the screen, and opens with accents intact in a spreadsheet. Amounts are plain numbers like `135.00`, with the
     currency in its own column.
   - Change a date without applying it: **Download CSV** is replaced by "Apply the dates you entered to download
     them." until you click **Apply**.
   - **Clear** removes the filter.
6. Set From after To and apply. You should see an error under To, and the page reloads without filters.
7. Click **Download CSV** six times within a minute. The sixth gets "Too Many Requests" (429).
8. Sign in as someone else, for example `earnings_history_demo_client`, and open the counsellor's
   `/counsellor/{id}/earnings` or `/counsellor/{id}/earnings/export`. Expected: 403. A counsellor id that doesn't exist
   gives 404.

## Test data

All accounts are seeded by `CounsellorEarningHistoryDemoSeeder` (see `documentation/seeded-data.md`). The password is
`password`.

- `earnings_history_demo_counsellor`: 14 earnings and four payouts, in every state above.
- `earnings_history_demo_client` and `earnings_history_demo_anon_client`: the clients, who must never be named.
- `payout_demo_counsellor` (from `DatabaseSeeder`) has two pending GHS earnings and no payouts. Use it to check a
  short history.

## Tests

`tests/Feature/CounsellorEarningHistoryTest.php` covers:

- A guest is sent to sign in.
- Another user, another counsellor or an administrator gets 403 on the page, the CSV and a payout's earnings. A missing
  counsellor gets 404, and a stranger's bad filter still gets 403.
- Every earning status is listed, reversed included, newest first.
- Paging keeps the dates.
- Each earning's fields: gross, fee, waived fee, net, who paid, and a retainer's label.
- Anonymity: no client name or username and no therapy or session name on the page, in a payout's earnings, or in the
  CSV.
- The full payout list, paged, with each payout's earnings count.
- A payout expands to exactly its own earnings. Another counsellor's payout is a 404.
- The pending balance for every currency, on the page and in the settings overview. With no destination, the
  available balance is one currency's.
- The inclusive date filter on both lists, and five kinds of bad filter.
- The CSV:
  - its header equals the page's `columns`, and each row equals the page's row (`cells()`);
  - the payouts CSV's fields;
  - only the counsellor's own rows, over more than one 50-row chunk;
  - formula injection;
  - the 5-a-minute rate limit.
- The seeder.
- Review fixes:
  - keyset export, with an earning added between chunks causing no duplicate or gap;
  - no COUNT query during the export;
  - the earning labels, for a therapy and for a session;
  - the byte order mark;
  - `no-store` on a payout's earnings;
  - the wider formula guard and numbers left numeric;
  - no `pendingBalances` on the dashboard's overview;
  - a counsellor-role suspension keeps access, an account suspension doesn't.

`tests/Feature/PaymentHistoryTest.php` (SCRUM-529) now expects the counsellor earning's new label.
