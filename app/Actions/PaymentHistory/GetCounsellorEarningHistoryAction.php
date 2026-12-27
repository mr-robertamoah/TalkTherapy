<?php

namespace App\Actions\PaymentHistory;

use App\Actions\Action;
use App\Actions\Transaction\LoadTransactionSubjectsAction;
use App\DTOs\PaymentHistoryDTO;
use App\Enums\CounsellorEarningStatusEnum;
use App\Enums\CounsellorPayoutStatusEnum;
use App\Exceptions\PaymentHistoryException;
use App\Models\Counsellor;
use App\Models\CounsellorEarning;
use App\Models\CounsellorPayout;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Pagination\LengthAwarePaginator;

// SCRUM-529: a counsellor's own money -- `earnings` (what each payment or retainer line earned them, with the refund
// of the payment it came from and its reversal, if any) or `payouts` (what was sent to them). Rows for
// PaymentHistoryRowResource. Only the counsellor themselves: verification doesn't matter here -- a lapsed counsellor,
// or one whose counsellor role is suspended (SCRUM-363, payouts on hold), still needs to see what they were paid.
// SCRUM-532: a suspension of the whole ACCOUNT is different -- EnsureAccountIsNotSuspended keeps the person on the
// suspended page for everything but withdrawals and crisis help (their own data export included), so this is out of
// reach until it ends, like every other page of theirs.
class GetCounsellorEarningHistoryAction extends Action
{
    public const KIND_EARNINGS = 'earnings';

    public const KIND_PAYOUTS = 'payouts';

    public function execute(PaymentHistoryDTO $dto): LengthAwarePaginator
    {
        $counsellor = $this->counsellor($dto);
        $kind = $this->kind($dto);
        $paginator = ApplyPaymentHistoryFiltersAction::new()->execute($this->baseQuery($counsellor, $dto, $kind), $dto, $this->statuses($kind));

        if ($kind === self::KIND_EARNINGS) {
            self::loadSubjects($paginator->getCollection());
        }

        return $paginator;
    }

    // SCRUM-532: the same rows, filtered and ordered (newest first, id as the tie-break) but not paged -- the CSV export
    // walks it by keyset. Access is checked here too. Earnings read from it need loadSubjects() before their labels.
    // SCRUM-565: $simulated narrows it to the real rows (false) or the simulated ones (true) -- the CSV's two sections.
    public function query(PaymentHistoryDTO $dto, ?bool $simulated = null): Builder
    {
        $counsellor = $this->counsellor($dto);
        $kind = $this->kind($dto);

        $filters = ApplyPaymentHistoryFiltersAction::new();

        return $filters->order($filters->filter($this->baseQuery($counsellor, $dto, $kind), $dto, $this->statuses($kind)))
            ->when(! is_null($simulated), fn (Builder $query) => $query->whereSimulation($simulated));
    }

    // Earnings from a payment are labelled by what the payment was for; retainer ones by their line's session (loaded
    // with the query).
    public static function loadSubjects(Collection $earnings): void
    {
        $transactions = new Collection($earnings
            ->filter(fn (CounsellorEarning $earning) => is_null($earning->organization_invoice_line_id))
            ->pluck('transaction')
            ->filter()
            ->all());

        LoadTransactionSubjectsAction::new()->execute($transactions);
    }

    private function kind(PaymentHistoryDTO $dto): string
    {
        $kind = $dto->kind ?? self::KIND_EARNINGS;

        if (! in_array($kind, [self::KIND_EARNINGS, self::KIND_PAYOUTS], true)) {
            throw new PaymentHistoryException('Choose earnings or payouts.', 422);
        }

        return $kind;
    }

    private function statuses(string $kind): array
    {
        return $kind === self::KIND_PAYOUTS ? CounsellorPayoutStatusEnum::values() : CounsellorEarningStatusEnum::values();
    }

    // Only the counsellor themselves.
    private function counsellor(PaymentHistoryDTO $dto): Counsellor
    {
        if (is_null($dto->user)) {
            throw new PaymentHistoryException('You must be signed in to see payment history.', 401);
        }

        $counsellor = $dto->counsellor ?? $dto->user->counsellor;

        if (is_null($counsellor) || (int) $counsellor->user_id !== (int) $dto->user->id) {
            throw new PaymentHistoryException('You are not allowed to see these earnings.', 403);
        }

        return $counsellor;
    }

    private function baseQuery(Counsellor $counsellor, PaymentHistoryDTO $dto, string $kind): Builder
    {
        if ($kind === self::KIND_PAYOUTS) {
            // SCRUM-532: with how many earnings each claims, for the payout's "show its earnings".
            return CounsellorPayout::query()->where('counsellor_id', $counsellor->id)->withCount('earnings');
        }

        return CounsellorEarning::query()
            ->where('counsellor_id', $counsellor->id)
            // SCRUM-532: a payout's own earnings -- still only this counsellor's (the where above stays).
            ->when($dto->payoutId, fn ($query) => $query->where('counsellor_payout_id', $dto->payoutId))
            ->with([
                'transaction.refunds' => fn ($query) => $query->latest('id'),
                // A retainer earning's subject is its invoice line's session (PaymentSubjectLabel) -- withTrashed so a
                // session deleted after settlement still shows its date.
                'organizationInvoiceLine.session' => fn ($query) => $query->withTrashed(),
                // SCRUM-542: who took a revenue share of it (deleted since or not -- the relation is withTrashed).
                'revenueShareOrganization:id,name',
                // When it was reversed (ReconcileRefundedTransactionEarningsAction records it).
                'statusHistories' => fn ($query) => $query
                    ->where('status', CounsellorEarningStatusEnum::reversed->value)
                    ->latest('id'),
            ]);
    }
}
