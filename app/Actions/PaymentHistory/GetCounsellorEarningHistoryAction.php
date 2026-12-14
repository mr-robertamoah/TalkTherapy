<?php

namespace App\Actions\PaymentHistory;

use App\Actions\Action;
use App\Actions\Transaction\LoadTransactionSubjectsAction;
use App\DTOs\PaymentHistoryDTO;
use App\Enums\CounsellorEarningStatusEnum;
use App\Enums\CounsellorPayoutStatusEnum;
use App\Exceptions\PaymentHistoryException;
use App\Models\CounsellorEarning;
use App\Models\CounsellorPayout;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Pagination\LengthAwarePaginator;

// SCRUM-529: a counsellor's own money -- `earnings` (what each payment or retainer line earned them, with the refund
// of the payment it came from and its reversal, if any) or `payouts` (what was sent to them). Rows for
// PaymentHistoryRowResource. Only the counsellor themselves: verification doesn't matter here -- a lapsed or
// suspended counsellor still needs to see what they were paid.
class GetCounsellorEarningHistoryAction extends Action
{
    public const KIND_EARNINGS = 'earnings';

    public const KIND_PAYOUTS = 'payouts';

    public function execute(PaymentHistoryDTO $dto): LengthAwarePaginator
    {
        if (is_null($dto->user)) {
            throw new PaymentHistoryException('You must be signed in to see payment history.', 401);
        }

        $counsellor = $dto->counsellor ?? $dto->user->counsellor;

        if (is_null($counsellor) || (int) $counsellor->user_id !== (int) $dto->user->id) {
            throw new PaymentHistoryException('You are not allowed to see these earnings.', 403);
        }

        return match ($dto->kind ?? self::KIND_EARNINGS) {
            self::KIND_EARNINGS => $this->earnings($counsellor->id, $dto),
            // SCRUM-532: with how many earnings each claims, for the payout's "show its earnings".
            self::KIND_PAYOUTS => ApplyPaymentHistoryFiltersAction::new()->execute(
                CounsellorPayout::query()->where('counsellor_id', $counsellor->id)->withCount('earnings'),
                $dto,
                CounsellorPayoutStatusEnum::values(),
            ),
            default => throw new PaymentHistoryException('Choose earnings or payouts.', 422),
        };
    }

    private function earnings(int $counsellorId, PaymentHistoryDTO $dto): LengthAwarePaginator
    {
        $query = CounsellorEarning::query()
            ->where('counsellor_id', $counsellorId)
            // SCRUM-532: a payout's own earnings -- still only this counsellor's (the where above stays).
            ->when($dto->payoutId, fn ($query) => $query->where('counsellor_payout_id', $dto->payoutId))
            ->with([
                'transaction.refunds' => fn ($query) => $query->latest('id'),
                // A retainer earning's subject is its invoice line's session (PaymentSubjectLabel::forSession) --
                // withTrashed so a session deleted after settlement still shows its date.
                'organizationInvoiceLine.session' => fn ($query) => $query->withTrashed(),
                // When it was reversed (ReconcileOrgFinancedRefundAction records it).
                'statusHistories' => fn ($query) => $query
                    ->where('status', CounsellorEarningStatusEnum::reversed->value)
                    ->latest('id'),
            ]);

        $paginator = ApplyPaymentHistoryFiltersAction::new()->execute($query, $dto, CounsellorEarningStatusEnum::values());

        // Earnings from a payment are labelled by what the payment was for; retainer ones by their line's session.
        $transactions = new Collection($paginator->getCollection()
            ->filter(fn (CounsellorEarning $earning) => is_null($earning->organization_invoice_line_id))
            ->pluck('transaction')
            ->filter()
            ->all());

        LoadTransactionSubjectsAction::new()->execute($transactions);

        return $paginator;
    }
}
