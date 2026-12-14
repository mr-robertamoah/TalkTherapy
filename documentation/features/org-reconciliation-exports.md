# Organisation reconciliation: filters, refunds, totals, CSV and invoice PDF (SCRUM-533, P5 of epic SCRUM-509)

The sponsoring organisation's billing reconciliation page (`/organizations/{id}/reconciliation`) used to list pay-per-use
charges and retainer invoices with no way to narrow, add up or take them away. It now has:

- **Filters**: From / To dates, a status, and a counsellor. They apply to both lists, their paging, the totals and the
  CSV downloads.
- **A "Refunds and reversals" column** on both lists. It shows each refund (status, amount, date) and what
  `ReconcileOrgFinancedRefundAction` did once a refund went through: "Counsellor share reversed: GHS 108.00", or "Needs
  A counsellor's share could not be reversed automatically".
- **Totals for the filters, per currency**: pay-per-use charges, retainer invoices, refunded, net.
- **A CSV per list**, for the organisation's owners and admins only. It is rate-limited and has exactly the page's
  columns.
- **A PDF statement for each settled retainer invoice.** It is marked "not a tax invoice".
- **A Member / Members column.** Members are never counted: an invoice shows "Members". A charge or session line shows
  "Member" -- or, since SCRUM-535, the member's name if they consented and it wasn't anonymous
  (`documentation/features/member-naming-consent.md`).
- **The 390px reflow** (UI-11): below 768px every row is a stacked, labelled card and nothing scrolls sideways.

It builds on the shared payment-history layer (`documentation/features/payment-history-backend.md`, SCRUM-529).

## What was built

| Piece | Where | What it does |
| --- | --- | --- |
| Filters | `OrganizationReconciliationRequest` | `from`/`to` (strict `Y-m-d`, 2000-2100, `to` on or after `from`), `status` (`paid`, `in_progress`, `failed`), `counsellor` (an id), `page`. Shared by the page, the two JSON lists and the CSV export. On the page, a bad filter reloads it without filters and shows the error under the field. The JSON lists answer 422. |
| Status codes | `OrganizationReconciliationStatusEnum` | Each code covers some of each list's own statuses. **paid**: a SUCCESS charge or a SETTLED invoice. **in_progress**: a PENDING charge, or an OPEN or PENDING invoice. **failed**: a FAILED or ABANDONED charge, or a FAILED invoice. |
| Lists | `GetOrganizationFinancedTransactionsAction`, `GetOrganizationRetainerInvoicesAction` | Both check the viewer is this organisation's admin. `query()` gives the filtered rows alone, which the totals and the CSV use. **Charges** use their date and the counsellor shown on the row. **Invoices** use the day their period ends, so consecutive ranges never count one twice. A counsellor filter keeps invoices with a line for that counsellor and lists only those lines. |
| Shared filters | `ApplyPaymentHistoryFiltersAction` | Split into `filter()`, `order()`, `paginate()` and `range()`. `PaymentHistoryDTO` gains `statuses` (several at once) and `counsellorId`. |
| Totals | `GetOrganizationReconciliationTotalsAction` | Aggregate queries over the lists' own filtered queries, across every page, one entry per currency. Only money that moved counts: paid charges, settled invoices, less refunds that succeeded on those same rows. A refund counts by its charge's (or invoice's) date, not its own. A charge or invoice that also covers other counsellors counts in full. |
| Counsellor options | `GetOrganizationReconciliationCounsellorsAction` | Every counsellor this organisation's ledger names, by id and name. |
| Refund outcome | `ReconcileOrgFinancedRefundAction::outcome()` | Read back from the earnings: `reversedAmount` (REVERSED shares) and `needsManualReview` (a refund succeeded but a share isn't reversed). |
| Member label | `App\Support\OrganizationReconciliationMemberLabel` (`one()`, `several()`) | **The one place that words a member**: "Member" for a charge or line, "Members" for an invoice (never a count). Every row builder calls it, and the CSV and PDF only copy those rows. Since P7 (SCRUM-535) it names a member who consented, on a non-anonymous row (`documentation/features/member-naming-consent.md`). |
| CSV | `OrganizationReconciliationCsv`, `OrganizationReconciliationExportController::csv` | `GET /organizations/{id}/reconciliation/export/{charges|invoices}` (`organizations.reconciliation.export`), throttled at 10 a minute. Built from the resources' JSON, the rows the page gets. It has the page's columns in its order, under the same lang lines, with amounts in major units plus a Currency column. **Invoices CSV**: each invoice, then a row per session line. Written by the shared `App\Support\Csv` (UTF-8 BOM, RFC 4180 quoting, every cell guarded against formula injection: a cell starting -- after any spaces or BOM -- with `= + - @` or their fullwidth forms, or with a tab, CR or LF, gets a leading apostrophe; plain numbers stay numbers). An open invoice's amount is what has accrued, marked "(so far)" as on the page. Dates are the UTC day. At most `limits.reconciliation_csv_max_rows` rows (5,000; an invoice and each listed line count), counted before anything is loaded; past that, a message asks for a shorter range. |
| Invoice PDF | `OrganizationReconciliationExportController::invoicePdf`, `resources/views/pdf/organization-invoice.blade.php` | `GET /organizations/{id}/reconciliation/invoices/{invoiceId}/pdf` (`organizations.reconciliation.invoice_pdf`), throttled at 10 a minute. **Only a SETTLED invoice of that organisation**; anything else is a 404. It uses the journal export's locked-down dompdf (no network, scripts or PHP, only `resources/views/pdf`), with every value escaped. It is capped by lines and `PdfTextWeight` characters (`config/limits.php`: `invoice_pdf_max_lines`, `invoice_pdf_max_characters`). |
| Page | `resources/js/Pages/Organization/Reconciliation.vue`, `Components/ReconciliationRefunds.vue` | Filter form, totals card, new columns, a "Download CSV" button per list, a "PDF" link on each settled invoice. Strings are in `lang/en/organizations.php` (`reconciliation.*`). |

### Who can do what

- **Organisation owners and admins** of that organisation can do everything above.
- **Another organisation's admin, a member or anyone else**:
  - the page redirects them home, as before;
  - the JSON lists, the CSV and the PDF answer 403;
  - a missing organisation looks the same (SCRUM-170).
- **A guest** is sent to sign in.

### What never appears (page, CSV or PDF)

- A member's username or email, and their name unless they consented (SCRUM-535) -- never for an anonymous therapy or group.
- A therapy's or session's name: rows show "Therapy with {counsellor}" and "Session on {date}".
- A refund's reason.
- An organisation charge's breakdown.
- Payment references. The page doesn't show them, so the exports don't either.

## How to try it

1. Sign in as `org_recon_demo_owner` / `password`.
2. Go to My Organizations, open "Reconciliation Demo Collective"'s dashboard and choose **billing reconciliation**.
3. **Without filters** you should see:
   - Totals in GHS and in USD.
   - Financed Sessions with 10 rows and a second page.
   - In the Refunds and reversals column:
     - "Refunded: GHS 120.00 ... Counsellor share reversed: GHS 108.00";
     - a row in red, "A counsellor's share could not be reversed automatically";
     - "Refund in progress: GHS 70.00".
   - Retainer Invoices: four periods, with **PDF** on the two paid ones. Last month's shows a refund and reversed shares.
   - The Member column says "Member", except "Recon Member2" (`org_recon_demo_member_two` consented, SCRUM-535) on
     their rows other than their anonymous therapy's; invoices say "Members".
4. **Filters:**
   - Choose Status **Failed or not completed** and apply. You get the failed and the abandoned charge, and the failed
     invoice. Totals say "Nothing was charged for these filters." The URL has `?status=failed`.
   - Choose Counsellor **Dr. Recon Kofi**. You get only Kofi's charges, and only his sessions under each invoice (the
     note says so).
   - Set From after To and apply. The page reloads without filters, with an error under To.
5. **CSV:**
   - With a filter on, click **Download CSV** on Financed Sessions. The file has the table's columns plus Waived and
     Currency, one row per charge matching the filter.
   - Open it in a spreadsheet. The only member name is "Recon Member2" (who consented); there is no "Reconciliation
     Demo -- private ..." text, and no references.
6. **PDF:** click **PDF** on a paid invoice. The statement shows:
   - "This is ... not a tax invoice";
   - the period, the amount and "Members";
   - each session by date, as "Member" ("Recon Member2" for `org_recon_demo_member_two`'s, who consented), with its
     counsellor, net amount and fee.
7. **Refusals:**
   - Sign in as `org_recon_demo_member` and open the same `/organizations/{id}/reconciliation`: you are sent home.
   - The CSV URL (`/organizations/{id}/reconciliation/export/charges`) gives a 403.
   - The same happens for `org_recon_demo_other_owner`.
8. **At 390px wide**, every row is a stacked card and nothing scrolls sideways: filters, totals, both lists and the
   expanded invoice sessions.

## Test data

Seeded by `OrganizationReconciliationDemoSeeder`, called from `DatabaseSeeder` (see `documentation/seeded-data.md`). The password is `password` for each.

- `org_recon_demo_owner`, `org_recon_demo_admin`: the organisation's owner and admin.
- `org_recon_demo_member`: a member, refused.
- `org_recon_demo_other_owner`: another organisation's owner, refused.
- Counsellors Dr. Recon Ama and Dr. Recon Kofi.

To add them to an existing local database, run
`docker compose exec -u www-data php php artisan db:seed --class=OrganizationReconciliationDemoSeeder`.

## Tests

`tests/Feature/OrganizationReconciliationExportsTest.php` covers:

- Filters:
  - each filter on both lists, including dates on the boundary and invoices dated by period end;
  - the counsellor filter through a therapy, a session and a group's earnings;
  - paging and the JSON lists keeping the filters;
  - bad filters.
- The refund outcomes: reversed, not reversible automatically (including a share put back to pending by a failed
  payout), in progress, none, and an invoice's settlement refund.
- Refunds counting by their charge's date; refunds of unpaid charges never counting.
- The JSON lists' `Cache-Control: no-store, private` (errors too) and 403s with filters.
- A counsellor filter for a counsellor the organisation has no rows with; every counsellor option finding a row.
- The CSV row cap (invoice lines counted) and the PDF caps (lines and characters), via config overrides.
- `tests/Unit/CsvTest.php`: the shared CSV writer and its guard (leading space, LF, BOM, fullwidth ＝, negative numbers).
- Per-currency totals across pages, counting only paid and settled rows less refunds that succeeded, and following the
  filters.
- The CSV:
  - its header and rows equal the page's columns and values;
  - it follows the filters and guards against formula injection;
  - owners and plain admins may export;
  - another organisation's admin, a member, an outsider and a guest are refused;
  - an unknown section is a 404;
  - the rate limit.
- The PDF:
  - only for a settled invoice of that organisation;
  - "not a tax invoice", the page's fields and no names;
  - refused to another organisation's admin and a member;
  - the rate limit.
- No member, therapy or session names in the page, the CSV or the PDF.
- The seeder.

`tests/js/organizationStatus.test.mjs` covers the filter query helper.
