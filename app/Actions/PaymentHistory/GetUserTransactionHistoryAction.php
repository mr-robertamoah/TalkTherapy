<?php

namespace App\Actions\PaymentHistory;

use App\Actions\Action;
use App\Actions\Transaction\LoadTransactionSubjectsAction;
use App\DTOs\PaymentHistoryDTO;
use App\Enums\TransactionStatusEnum;
use App\Exceptions\PaymentHistoryException;
use App\Models\GroupTherapy;
use App\Models\Session;
use App\Models\Therapy;
use App\Models\Transaction;
use App\Models\User;
use Illuminate\Pagination\LengthAwarePaginator;

// SCRUM-529: a client's own payments -- what they paid for a therapy, session or group place, each with any refund of
// it. Rows for PaymentHistoryRowResource.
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
    public const SUBJECT_TYPES = [Therapy::class, Session::class, GroupTherapy::class];

    public function execute(PaymentHistoryDTO $dto): LengthAwarePaginator
    {
        $subject = $dto->subject ?? $dto->user;

        if (is_null($dto->user)) {
            throw new PaymentHistoryException('You must be signed in to see payment history.', 401);
        }

        if (! self::mayView($dto->user, $subject)) {
            throw new PaymentHistoryException('You are not allowed to see these payments.', 403);
        }

        $query = Transaction::query()
            ->where('user_id', $subject->id)
            ->whereIn('for_type', self::SUBJECT_TYPES)
            ->with(['refunds' => fn ($query) => $query->latest('id')]);

        $paginator = ApplyPaymentHistoryFiltersAction::new()->execute($query, $dto, TransactionStatusEnum::values());

        LoadTransactionSubjectsAction::new()->execute($paginator->getCollection());

        return $paginator;
    }

    // The person themselves, or an active guardian while the subject is a minor: a guardianship can outlive the
    // minority, and an adult's spending is their own (SCRUM-534, the user's decision: access ends at 18 or when the
    // guardianship ends). ShowPaymentHistoryRequest asks this too, before it validates the filters.
    public static function mayView(User $viewer, User $subject): bool
    {
        return $viewer->is($subject) || (! $subject->isAdult() && $viewer->isActiveGuardianOf($subject));
    }
}
