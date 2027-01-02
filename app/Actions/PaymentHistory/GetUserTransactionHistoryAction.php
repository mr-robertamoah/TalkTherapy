<?php

namespace App\Actions\PaymentHistory;

use App\Actions\Action;
use App\Actions\Transaction\LoadTransactionSubjectsAction;
use App\DTOs\PaymentHistoryDTO;
use App\Enums\RequestStatusEnum;
use App\Enums\RequestTypeEnum;
use App\Enums\TransactionStatusEnum;
use App\Exceptions\PaymentHistoryException;
use App\Models\Guardianship;
use App\Models\Request as ModelsRequest;
use App\Models\Session;
use App\Models\Therapy;
use App\Models\Transaction;
use App\Models\User;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;

// SCRUM-529: a client's own payments -- what they paid for a therapy, session or group place, each with any refund of
// it. Rows for PaymentHistoryRowResource. SCRUM-620: also a payment a guardian made for their place, and (for a guardian)
// what they paid for a ward's place.
//
// Who may look: the person themselves, or an active guardian of theirs (Guardianship::scopeActive(), the same
// guardianships that count everywhere else) while they are a minor -- the guardian view (P6/SCRUM-534) passes the
// ward as `subject`.
//
// SCRUM-530 (the user's decision in SCRUM-529's log): a payment an organisation made for this person (organization_id
// set) is listed too, as "paid by your organisation" -- PaymentHistoryRowResource leaves its amount (and its refunds'
// amounts) out, the data export's rule (ExportYourDataAction): that is the organisation's and the counsellor's terms.
//
// Not here, deliberately: an organisation's retainer settlements and payment-method checks (for an
// OrganizationInvoice/Organization, made by an org admin as the organisation, never their own spending).
class GetUserTransactionHistoryAction extends Action
{
    public const SUBJECT_TYPES = Transaction::CLIENT_SUBJECT_TYPES;

    public function execute(PaymentHistoryDTO $dto): LengthAwarePaginator
    {
        $subject = $dto->subject ?? $dto->user;

        if (is_null($dto->user)) {
            throw new PaymentHistoryException('You must be signed in to see payment history.', 401);
        }

        if (! self::mayView($dto->user, $subject)) {
            throw new PaymentHistoryException('You are not allowed to see these payments.', 403);
        }

        // SCRUM-620 (SCRUM-593): the person's places (user_id), whoever paid -- a guardian may have -- and what they paid for
        // someone else's place (payer_id: a guardian's payments for a ward). Who paid and for whom is said by
        // PaymentHistoryRowResource from the payer and user loaded below; neither relation is ever sent as it is.
        $query = Transaction::query()
            ->where(fn ($query) => $query->where('user_id', $subject->id)->orWhere('payer_id', $subject->id))
            ->whereIn('for_type', self::SUBJECT_TYPES)
            ->with(['refunds' => fn ($query) => $query->latest('id')]);

        $paginator = ApplyPaymentHistoryFiltersAction::new()->execute($query, $dto, TransactionStatusEnum::values());

        LoadTransactionSubjectsAction::new()->execute($paginator->getCollection());
        self::loadPeopleOfGuardianPayments($paginator->getCollection());

        return $paginator;
    }

    // SCRUM-620: the payer and the ward of the rows a guardian paid, deleted accounts too (the row falls back to a nameless
    // label) -- only the columns the name and age need -- and whether each payer still guards that ward while a minor.
    // SCRUM-623: and the state of each one's latest refund request -- waiting, or declined (the payer's "Request a refund"
    // on their own page).
    // Three queries, and none on a page without such a row (the usual case: a page of one's own payments costs what it did).
    private static function loadPeopleOfGuardianPayments(Collection $transactions): void
    {
        $paidForSomeoneElse = $transactions->filter(fn (Transaction $transaction) => $transaction->paidForSomeoneElse());

        if ($paidForSomeoneElse->isEmpty()) {
            return;
        }

        $people = User::query()
            ->withTrashed()
            ->whereIn('id', $paidForSomeoneElse->flatMap(fn (Transaction $transaction) => [$transaction->payer_id, $transaction->user_id])->unique()->values())
            ->get(['id', 'firstName', 'lastName', 'otherNames', 'dob', 'anonymised_at', 'deleted_at'])
            ->keyBy('id');

        $guarding = Guardianship::query()
            ->active()
            ->whereIn('guardianship.guardian_id', $paidForSomeoneElse->pluck('payer_id')->unique()->values())
            ->whereIn('guardianship.ward_id', $paidForSomeoneElse->pluck('user_id')->unique()->values())
            ->get(['guardianship.guardian_id', 'guardianship.ward_id'])
            ->map(fn (Guardianship $guardianship) => $guardianship->guardian_id.':'.$guardianship->ward_id)
            ->flip();

        // The latest refund request for each (one query): waiting for an administrator, or the last one declined.
        $latestRefundRequests = ModelsRequest::query()
            ->where('for_type', Transaction::class)
            ->whereIn('for_id', $paidForSomeoneElse->modelKeys())
            ->whereType(RequestTypeEnum::refund->value)
            ->orderBy('id')
            ->get(['id', 'for_id', 'status'])
            ->keyBy(fn (ModelsRequest $request) => (int) $request->for_id);

        $paidForSomeoneElse->each(function (Transaction $transaction) use ($people, $guarding, $latestRefundRequests) {
            $latestStatus = $latestRefundRequests->get((int) $transaction->id)?->status;
            $transaction->refundRequestPending = $latestStatus === RequestStatusEnum::pending->value;
            $transaction->refundRequestRejected = $latestStatus === RequestStatusEnum::rejected->value;
            $ward = $people->get($transaction->user_id);

            $transaction->setRelation('payer', $people->get($transaction->payer_id))->setRelation('user', $ward);
            // User::isActiveGuardianOfMinor, for the page at once: a guardianship that counts, of a ward still a minor
            // (and whose account still exists).
            $transaction->payerStillGuardsBeneficiary = $ward !== null && ! $ward->trashed() && ! $ward->isAdult()
                && $guarding->has($transaction->payer_id.':'.$transaction->user_id);
        });
    }

    // The person themselves, or an active guardian while the subject is a minor: a guardianship can outlive the
    // minority, and an adult's spending is their own (SCRUM-534, the user's decision: access ends at 18 or when the
    // guardianship ends). ShowPaymentHistoryRequest asks this too, before it validates the filters.
    public static function mayView(User $viewer, User $subject): bool
    {
        return $viewer->is($subject) || (! $subject->isAdult() && $viewer->isActiveGuardianOf($subject));
    }
}
