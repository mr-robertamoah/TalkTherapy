# Payment receipts: a PDF for each payment you made (SCRUM-531, epic SCRUM-509, P3)

A client can download a PDF receipt for every successful payment they made themselves. The link is on each eligible
card of "Your payments" (`/payments`, SCRUM-530). It builds on the shared payment-history read layer
(`documentation/features/payment-history-backend.md`) and the pages (`documentation/features/payment-history-pages.md`).

## What was built

| Piece | Where | What it does |
| --- | --- | --- |
| Route | `routes/web.php` | `payments.receipt`, `GET /payments/{transaction}/receipt`. Needs sign-in, answers GET only, the id must be digits (up to 18), throttled at **10 a minute** per person. Misses count too, so probing ids is slowed as much as downloading. |
| `PaymentReceiptController` | `app/Http/Controllers/` | Logs `Payment receipt downloaded` (user and transaction ids only), renders the PDF in memory with dompdf and sends it as `talktherapy-receipt-{reference}.pdf`, `Cache-Control: no-store, private`. Never stored or emailed. Same locked-down dompdf as the journal export (`config/dompdf.php`: no network, no scripts, no PHP, chrooted to `resources/views/pdf`). |
| `GetPaymentReceiptAction` | `app/Actions/PaymentHistory/` | Looks the payment up **scoped to the signed-in person's own `user_id`**, checks it has a receipt (`Transaction::hasClientReceipt()`), loads its subject with `LoadTransactionSubjectsAction` and returns the receipt's values, or null. Null becomes a 404. |
| `Transaction::hasClientReceipt()` | `app/Models/Transaction.php` | The one rule: status `SUCCESS`, `organization_id` null (paid by the person themselves), and for a Therapy, Session or GroupTherapy. |
| `PaymentSubjectLabel::forReceipt()` | `app/Support/` | The receipt's label. A therapy or session payment reads just "Therapy", anonymous or not: a receipt never names the counsellor (the user's decision, 2026-12-14). A group keeps the shared "Group therapy (started {date})". Never a therapy's or session's own `name`. The on-screen list keeps "Therapy with {counsellor}". |
| `receiptAvailable` | `PaymentHistoryRowResource::ownPayments()` | On "Your payments" only, each payment row says whether it has a receipt. The guardian's ward view and the organisation ledger don't carry the key. |
| Template | `resources/views/pdf/receipt.blade.php` | Title "Payment receipt", the not-a-tax-invoice notice, issued to (the holder), reference, date paid, paid for (the safe label), amount, currency, status and any refunds. The footer has the issue date. Every value is escaped. |
| Link | `PaymentHistoryList.vue`, `Support/paymentHistory.js` | A "Download receipt" link on the card, only in the `own` mode (never on the guardian's view of a ward) and only when `receiptAvailable`. |
| Strings | `lang/en/payments.php`, `receipt.*` | The link and every line of the PDF. |

### What the receipt shows

- The account holder's name (or username if they have no name). They are the only person it names.
- The Paystack reference, the date paid and the date the receipt was made.
- What it was for: "Therapy" for a therapy or session payment, or "Group therapy (started {date})" for a group. It
  never names the counsellor, because people send receipts to employers and insurers.
- The amount and currency, and the status "Paid".
- Each refund with its status ("Refunded", "Refund in progress", ...), amount and date: when it completed if it
  went through, otherwise when it was approved. Where a refund has gone through,
  also "Total refunded" and "Amount paid after refunds" (only refunds that went through count; never below zero).
- "This is a receipt confirming a payment made on TalkTherapy. It is not a tax invoice." at the top, and "Not a tax
  invoice." in the footer.

### What it never shows

- A therapy's, session's or group's own name, or the therapy's story.
- A refund's reason.
- The counsellor's name, for any therapy, anonymous or not.

### Who gets a 404

Everything other than the payer downloading their own eligible payment gets the same 404:

- another client, the counsellor, an administrator;
- a guardian, even for a minor ward's payment (they can see it on the ward page, but not download it);
- a failed, pending or abandoned payment;
- a payment an organisation made for the person;
- an organisation charge (a retainer or payment-method check);
- an id that doesn't exist, or isn't a number.

A guest is sent to sign in.

## How to try it

1. Sign in as `payment_history_demo_client` (password in `documentation/seeded-data.md`) and open **Your Payments**
   from the account menu (`/payments`).
2. Expected: the paid cards have a **Download receipt** button. The pending card at the top, the failed and
   not-completed ones and the "Paid by your organisation" card don't.
3. Click **Download receipt** on the card from about 9 months ago ("Refunded: GHS 150.00"). A file
   `talktherapy-receipt-payment_history_demo_....pdf` downloads. Open it. Expected:
   - "Payment receipt" and the not-a-tax-invoice notice;
   - Issued to: PaymentHistory Client;
   - Paid for: Therapy (no counsellor name; the card on the page still says "Therapy with Dr. PaymentHistory
     Counsellor"); Amount paid: GHS 150.00;
   - Refunds: "Refunded GHS 150.00", Total refunded GHS 150.00, Amount paid after refunds GHS 0.00;
   - "Payment History Demo -- private ..." appears nowhere.
4. Download the card from about 7 months ago (GHS 120.00, the anonymous therapy). Expected: "Paid for: Therapy", and
   neither "Dr. PaymentHistory Counsellor" nor any other name but the holder's. The group card (about 5 months ago)
   reads "Group therapy (started ...)".
5. Download the card from about 3 months ago. Expected: "Refund in progress GHS 60.00", and no "Total refunded" line.
6. Copy a receipt URL (`/payments/{id}/receipt`). Change the id to the pending card's id: 404. Sign in as
   `payment_history_demo_guardian` and open the copied URL, or a URL for one of `payment_history_demo_ward`'s payments:
   404. On the guardian's ward page (`/guardian/wards/{id}/payments`) there is no download button.
7. Download eleven times within a minute: the eleventh is refused with "Too Many Requests".

## Test data

Existing seeded accounts from `PaymentHistoryDemoSeeder` (no new seed data; see `documentation/seeded-data.md`):

- `payment_history_demo_client`: seven payments with a receipt (paid, refunded, refund in progress, anonymous therapy,
  three sessions, a group) and five without (two failed, abandoned, pending, organisation-paid).
- `payment_history_demo_guardian`, guardian of `payment_history_demo_ward` (15): can see the ward's payments but can't
  download their receipts.
- `payment_history_demo_counsellor`: the counsellor, who gets a 404 for any of these receipts.

## Tests

`tests/Feature/PaymentReceiptTest.php` covers: a guest sent to sign in; the payer's download (PDF, file name, no-store);
the receipt's contents (reference, date, amount, currency, the "Therapy" label with no counsellor name, holder, the
not-a-tax-invoice wording, no therapy name); session and group receipts carrying no session, therapy or group name and
no counsellor; an anonymous therapy's receipt (therapy
and session payments) naming no one but the holder; a refunded receipt with totals and no refund reason; a refund in
progress listed but not counted; refund arithmetic (paid 50, refunded 20, failed 10, in progress 5 gives total 20,
kept 30) and the zero clamp; refund dates; `receiptAvailable` absent on the guardian's view and the org ledger; failed, pending and abandoned payments, organisation-paid payments and organisation
charges all 404; another client, a guardian, the counsellor and a super admin all 404, as does a missing or non-numeric
id; the rate limit; `receiptAvailable` on "Your payments"; and the template escaping its values. The PDF's text is checked
on the HTML dompdf is given, captured from the real request (dompdf compresses its streams).

`tests/js/paymentHistory.test.mjs` covers when the link shows.
