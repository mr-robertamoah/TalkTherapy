# Payment history: shared backend (SCRUM-529, epic SCRUM-509)

The read layer every payment-history screen builds on. It was backend only; the pages came with SCRUM-530/534 (`documentation/features/payment-history-pages.md`). Later tickets add the
screens on top of it: P2 client page, P4 counsellor, P5 organisation, P6 guardian.

## What was built

| Piece | Where | What it does |
| --- | --- | --- |
| `GetUserTransactionHistoryAction` | `app/Actions/PaymentHistory/` | A client's own payments (`transactions` for a Therapy, Session or GroupTherapy), each with its refunds. Since SCRUM-530 this includes payments an organisation made for them, shown as `paidByOrganization: true` with no amount (see below). The viewer must be the subject, or an **active** guardian of theirs (`User::isActiveGuardianOf`) while the subject is a minor. P6 uses this; a guardian of an adult ward is refused. |
| `GetCounsellorEarningHistoryAction` | `app/Actions/PaymentHistory/` | A counsellor's own `earnings` (default) or `payouts` (`kind`). Earnings come with the refunds of the payment they came from, and their reversal if they were reversed. Only the counsellor themselves. Verification doesn't matter, so a lapsed counsellor can still see what they were paid. |
| `GetOrganizationFinancedTransactionsAction` (extended) | `app/Actions/Organization/` | The org ledger. It now takes the same filters (an optional second `PaymentHistoryDTO`), attaches refunds, and checks inside the action that the viewer is this organisation's admin. That is the only place the check happens. |
| `ApplyPaymentHistoryFiltersAction` | `app/Actions/PaymentHistory/` | The filters and paging all three share: `from`/`to` (inclusive days on `created_at`, strictly `Y-m-d` between 2000 and 2100), `status` (must be a status that list can have), `currency` (3 letters, case-insensitive), `perPage` (default 10, max 50), `page`. Newest first, then by id. A filter that can't match anything real is refused with a 422 `PaymentHistoryException`, not ignored. |
| `LoadTransactionSubjectsAction` | `app/Actions/Transaction/` | Eager-loads a page's subjects (Session -> Therapy/GroupTherapy -> counsellor) in a fixed number of queries. Subjects load `withTrashed`, so a payment for something deleted since keeps its label. |
| `PaymentHistoryRowResource` | `app/Http/Resources/` | The one row shape: `id`, `kind` (`payment`/`earning`/`payout`), `reference`, `amount` (minor units), `currency`, `status`, `subjectType`, `subjectLabel`, `refunds[]`, `reversal`, `createdAt`. Earnings also carry `grossAmount`, `feeAmount`, `commissionFree`. Payments also carry `receiptAvailable` (SCRUM-531, `documentation/features/payment-receipts.md`). `OrganizationFinancedTransactionResource` now extends it and adds the org-only columns. |
| `PaymentSubjectLabel` | `app/Support/` | The `subjectLabel` rules lifted out of the org resources: "Therapy with {counsellor}", "Group therapy (started {date})", "Session on {date}". Never a therapy's or session's `name`, and never the client. |
| `PaymentHistoryDTO`, `PaymentHistoryException` | `app/DTOs/`, `app/Exceptions/` | Input and refusals (401 not signed in, 403 not yours, 422 bad filter). |

### What a row never carries

- A therapy's, session's or group's `name`. Those are client free text.
- The client's name or username. Anonymous clients stay anonymous to the counsellor and the organisation.
- A refund's `reason`, which is also the client's free text.
- An organisation charge's `breakdown`.

On an **earning** row, refunds are listed without their amount: the payment may have paid other counsellors too. The
row's `reversal` says what this counsellor lost.

### Payments an organisation made for the client (SCRUM-530)

They are listed, with `paidByOrganization: true` and `amount`/`currency` null, and their refunds without amounts. This
is the data export's rule (`ExportYourDataAction`): the amount reflects the organisation's terms. Only the
organisation's own ledger (`OrganizationFinancedTransactionResource::showsOrganizationAmounts()`) shows it.

### Deliberately not in the client's history

- An org admin's retainer settlements and payment-method checks (`for` an OrganizationInvoice/Organization). Those are
  the organisation's money, not the admin's personal spending.

## How to try it

There are no routes yet, so use tinker (`docker compose exec -u www-data -e HOME=/tmp php php artisan tinker`):

```php
use App\Actions\PaymentHistory\{GetUserTransactionHistoryAction, GetCounsellorEarningHistoryAction};
use App\Actions\Organization\GetOrganizationFinancedTransactionsAction;
use App\DTOs\{PaymentHistoryDTO, OrganizationDTO};
use App\Http\Resources\{PaymentHistoryRowResource, OrganizationFinancedTransactionResource};
use App\Models\{User, Organization};

// Client: refunded and paid therapies
$client = User::where('username', 'refund_demo_client')->first();
PaymentHistoryRowResource::collection(GetUserTransactionHistoryAction::new()->execute(
    PaymentHistoryDTO::new()->fromArray(['user' => $client])
))->response()->getData(true)['data'];

// Counsellor: earnings, then payouts
$counsellor = User::where('username', 'payout_demo_counsellor')->first();
PaymentHistoryRowResource::collection(GetCounsellorEarningHistoryAction::new()->execute(
    PaymentHistoryDTO::new()->fromArray(['user' => $counsellor, 'currency' => 'GHS'])
))->response()->getData(true)['data'];

// Organisation ledger with a date filter
$admin = User::where('username', 'org_demo_admin')->first();
OrganizationFinancedTransactionResource::collection(GetOrganizationFinancedTransactionsAction::new()->execute(
    OrganizationDTO::new()->fromArray(['user' => $admin, 'organization' => Organization::where('name', 'Org Demo Wellness Collective')->first()]),
    PaymentHistoryDTO::new()->fromArray(['from' => now()->subYear()->toDateString()])
))->response()->getData(true)['data'];

// Refused: someone else's rows
GetUserTransactionHistoryAction::new()->execute(PaymentHistoryDTO::new()->fromArray(['user' => $counsellor, 'subject' => $client]));
// => PaymentHistoryException "You are not allowed to see these payments." (403)
```

What success looks like:

- `refund_demo_client` gets one row per seeded paid therapy, labelled "Therapy with ...".
- The "Refunded" therapy's row has a `SUCCESS` refund in `refunds`.
- No row contains "Refund Demo Therapy". That is the therapy's own name, so it never shows.

The existing org reconciliation page (`/organizations/1/reconciliation` as `org_demo_admin`) still works unchanged. Its
JSON rows now also carry `kind`, `refunds` and `reversal`.

## Test data

These are existing seeded accounts. See `documentation/seeded-data.md`; all passwords are `password`.

- **Client:** `refund_demo_client`, whose paid therapies include one already refunded.
- **Counsellor:** `payout_demo_counsellor`, with two pending GHS earnings.
- **Organisation:** `org_demo_admin`, admin of "Org Demo Wellness Collective" (id 1 in a fresh seed), with financed rows from `org_demo_payperuse_member`.
- **Guardian:** `payment_history_demo_guardian`, guardian of `payment_history_demo_ward` (15). See
  `documentation/features/payment-history-pages.md` (SCRUM-530/534), which also adds the pages.

## Tests

`tests/Feature/PaymentHistoryTest.php` covers:

- Each role's rows, with amounts in minor units plus currency.
- Labels never carrying a client-typed name, and refunds attached to their row without the reason.
- Every filter, paging and the 50-row cap, plus refusal of bad filters.
- Leak tests, all of which must be refused:
  - a client reading another client's rows;
  - a guardian reading another ward's rows;
  - a guardian who isn't an adult, whose account is suspended or deleted, whose guardianship was removed, or whose
    ward is now an adult;
  - a ward reading their guardian's rows;
  - a counsellor reading another counsellor's earnings or payouts;
  - a non-counsellor reading earnings;
  - an admin of another organisation reading this one's ledger;
  - a member reading the ledger.
- Leak tests assert the 403 code itself. A missing viewer gets 401, and an unknown `kind` gets 422.
- On a charge shared by two counsellors, counsellor A's row contains neither B's amounts nor the full charge.
- The org ledger row has no `breakdown` key.
- Query-count tests for client, counsellor and organisation, with lazy loading prevented while they count. A page of 50 rows takes exactly as many queries as a page
  of 5, and at most 10, 14 and 12 respectively.
