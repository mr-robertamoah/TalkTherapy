# Payment history pages: "Your payments" and a guardian's view (SCRUM-530 / SCRUM-534, epic SCRUM-509)

Two pages on the shared read layer (`documentation/features/payment-history-backend.md`, SCRUM-529):

- **`/payments`, "Your payments" (P2).** The signed-in person's own payments, newest first, 10 a page.
- **`/guardian/wards/{ward}/payments` (P6).** A guardian's read-only view of a minor ward's payments.

Both render the same list component.

## What was built

| Piece | Where | What it does |
| --- | --- | --- |
| Routes | `routes/web.php` | `payments` (`GET /payments`) and `guardian.wards.payments` (`GET /guardian/wards/{ward}/payments`). Both need sign-in, are throttled at 60 a minute, and answer GET only. |
| `PaymentHistoryController` | `app/Http/Controllers/` | `index` for your own payments, `ward` for a ward's. Both call `GetUserTransactionHistoryAction`, which decides access. For a ward, every refusal is a **404**: not your ward, an adult now, guardianship ended or not counting, a deleted account, an id that doesn't exist. The page never says which. |
| `ShowPaymentHistoryRequest` | `app/Http/Requests/` | Validates the filters: `from`/`to` (strict `Y-m-d`, 2000-2100, `to` on or after `from`), `status` (a payment status), `page`. A bad filter redirects to the page without filters and shows the error under the field. |
| Organisation-paid rows | `GetUserTransactionHistoryAction`, `PaymentHistoryRowResource` | A payment an organisation made for the person is now listed. It shows as "Paid by your organisation" (or "their" on the guardian page), with `amount`/`currency` null and its refunds without amounts. This is the data export's rule. Only the organisation's ledger resource shows the amount. |
| `PaymentHistoryList.vue` | `resources/js/Components/` | The shared list. It has the filter form (From, To, Status, Apply, Clear), one card per payment, an empty state and paging. It is read-only: no pay or refund buttons. |
| `Support/paymentHistory.js` | `resources/js/Support/` | Pure row logic: status codes, colours, the organisation wording, and filter query cleaning. Tests are in `tests/js/paymentHistory.test.mjs`. |
| Pages | `resources/js/Pages/Payments/Index.vue`, `Ward.vue` | The two pages. The guardian page names the ward, says it is read-only, and links back to the profile. |
| Links | `AuthenticatedLayout.vue` | "Your Payments" in the account menu. It is added to both the desktop dropdown and the phone menu. |
| | `TherapyPaymentDetails.vue` | "See all your payments", shown to the therapy's client and group members, not the counsellor. |
| | `GuardianshipSection.vue` | A "Payments" button on each minor ward's row in Profile, Guardianship. `GuardianshipResource` now sends `paymentsVisible`, true for a ward under 18. |
| Strings | `lang/en/payments.php`, `lang/en/layout.php` (`nav.payments`) | |
| Seeder | `database/seeders/PaymentHistoryDemoSeeder.php` | Called from `DatabaseSeeder`. See Test data below. |

### What each row shows

- The date.
- What the payment was for: "Therapy with {counsellor}" or "Group therapy (started {date})". A session payment is labelled
  by its therapy. This label comes from `PaymentSubjectLabel` and is never the therapy's or session's own name.
- The amount, or "Paid by your organisation".
- The status pill: Paid, Pending, Failed or Not completed.
- Any refund, with its status and amount (or status only for an organisation's payment) and its date.
- The Paystack reference.

### What the guardian page never shows

- Messages, the therapy's story or notes.
- Therapy, session or group names.
- A refund's reason.

It has no pay or refund controls. Access ends when the ward turns 18, or when the guardianship ends or stops counting
(`Guardianship::scopeActive()`).

## How to try it

### Your payments (390px and 1280px)

1. Sign in as `payment_history_demo_client` / `password`.
2. Open the account menu (your name at the top right; on a phone, the menu button) and choose **Your Payments**. That
   goes to `/payments`.
3. Expected: 10 cards, newest first (a pending one from 2 days ago at the top), and a second page.
   - Each card shows a "Therapy with Dr. PaymentHistory Counsellor" or "Group therapy (started ...)" label, the date,
     the status pill, the amount in GHS and a reference starting `payment_history_demo_`.
   - The card from about 4 months ago says **Paid by your organisation** and has no amount.
   - The card from about 3 months ago shows "Refund in progress: GHS 60.00".
   - The last card on page 1, from about 9 months ago, shows "Refunded: GHS 150.00". Page 2 has the two oldest.
   - "Payment History Demo -- private ..." text appears nowhere.
   - At 390px nothing scrolls sideways.
4. Filters:
   - Choose Status **Failed**, then **Apply filters**. You should see two cards, and the URL has `?status=FAILED`.
     **Clear filters** brings the full list back.
   - Set From to a date after To and apply. You should see an error under To, and the page reloads without filters.
   - A From date in the future shows the empty state, "No payments match these filters."
5. Sign in as an account with no payments (for example `payment_history_demo_counsellor`) and open `/payments`. Expected: "You haven't
   made any payments yet. ...".
6. As `refund_demo_client`, open a paid therapy. Under **Payment**, the **See all your payments** link goes to
   `/payments`. As its counsellor, `refund_demo_counsellor`, the link isn't there.

### Guardian view (390px and 1280px)

1. Sign in as `payment_history_demo_guardian` / `password`, open the profile (`/profile`), and scroll to Guardianship.
2. Expected: `payment_history_demo_ward` has a **Payments** button. `payment_history_demo_adult_ward` (19) has none.
3. Click **Payments**. Expected:
   - "PaymentHistory Ward's payments" with the read-only note.
   - Three cards: a refunded one ("Refunded: GHS 80.00"), a failed one and a paid one, each labelled "Therapy with
     Dr. PaymentHistory Counsellor".
   - No therapy name and no pay or refund buttons.
   - The filters work as above.
4. Change the URL's id to `payment_history_demo_adult_ward`'s id, to the guardian's own id, or to `999999`. Each gives
   the same 404 page.
5. Sign in as `payment_history_demo_ward` and open `/guardian/wards/{guardian's id}/payments`. Expected: 404. Their own
   `/payments` shows their three payments.

## Test data

All accounts are seeded by `PaymentHistoryDemoSeeder` (see `documentation/seeded-data.md`). The password is `password`.

- `payment_history_demo_client` has 12 payments in every state, including one organisation-paid.
- `payment_history_demo_guardian` is guardian of:
  - `payment_history_demo_ward` (15), with three payments;
  - `payment_history_demo_adult_ward` (19), who must be refused.
- `refund_demo_client` / `refund_demo_counsellor` (from `DatabaseSeeder`) are for the therapy page's link.

## Tests

`tests/Feature/PaymentHistoryPagesTest.php` covers:

- A guest is redirected to sign in.
- Only your own rows show, newest first, and no therapy name or story is sent.
- An organisation-paid row has no amount anywhere in the props.
- The empty state.
- Paging keeps the filters.
- Status and date filters.
- Six kinds of bad filter, each redirecting with a field error.
- Ids put in the query are ignored.
- The guardian sees the ward's rows, without therapy content or the refund reason.
- Only GET answers.
- Seven guardian refusal cases, each a 404: the ward turned 18, the guardianship ended, another guardian's ward, nobody's
  ward, your own id, a missing id, a deleted ward. A real-but-not-yours ward's 404 is identical to a missing id's.
- A ward can't read their guardian's payments.
- The guardian page's filters.
- `paymentsVisible` in the guardianship API.
- An org admin's settlements don't count as their own spending.
- The seeder.

`tests/Feature/PaymentHistoryTest.php` (SCRUM-529) now expects organisation-paid rows to be listed and masked.
`tests/js/paymentHistory.test.mjs` covers the row logic.
