<?php

namespace App\Actions\GroupTherapy;

use App\Actions\Action;
use App\Actions\Transaction\ChargeOrganizationForModelAction;
use App\Enums\CounsellorEarningStatusEnum;
use App\Enums\TransactionStatusEnum;
use App\Models\GroupTherapy;
use App\Models\Session;
use App\Models\Transaction;
use Illuminate\Support\Collection;

// SCRUM-594: a one-off, read-only report of what successful group payments collected but recorded as nobody's, before
// every group payment went wholly to its counsellors. Until then a member's payment made earnings only for
// "sharePercentage" of it (or 100% when shared equally), so the rest of it -- up to 60% -- has no earning; and a group
// payment made before SCRUM-420 with the organisation only as a label (the member's own card, organization_id set, no
// breakdown) made no earnings at all. Unallocated = the amount paid minus the gross of its earnings not reversed.
//
// Nothing is changed: no real money has moved on any server (the product owner, 2027-01-01), so what to do with a
// real amount found here is decided then. `php artisan group-payments:report-unallocated` prints it.
class FindUnallocatedGroupPaymentsAction extends Action
{
    /**
     * @return Collection<int, array{transaction: Transaction, group_id: ?int, allocated: int, unallocated: int, kind: string, refunded: bool}>
     */
    public function execute(): Collection
    {
        $rows = collect();

        Transaction::query()
            ->where('status', TransactionStatusEnum::success->value)
            ->where(fn ($query) => $query
                ->where('for_type', GroupTherapy::class)
                ->orWhere(fn ($query) => $query
                    ->where('for_type', Session::class)
                    ->whereIn('for_id', Session::withTrashed()->select('id')->where('for_type', GroupTherapy::class))))
            // Earnings still standing -- a reversed one (its payment refunded, say) allocates nothing (devops review).
            ->withSum(['earnings' => fn ($query) => $query->where('status', '!=', CounsellorEarningStatusEnum::reversed->value)], 'gross_amount')
            ->with(['successfulRefund', 'for' => fn ($query) => $query->withTrashed()])
            ->orderBy('id')
            ->chunk(500, function (Collection $transactions) use ($rows) {
                foreach ($transactions as $transaction) {
                    $allocated = (int) $transaction->earnings_sum_gross_amount;
                    $unallocated = (int) $transaction->amount - $allocated;

                    if ($unallocated === 0) {
                        continue;
                    }

                    $rows->push([
                        'transaction' => $transaction,
                        'group_id' => $transaction->for instanceof Session ? $transaction->for->for_id : $transaction->for_id,
                        'allocated' => $allocated,
                        'unallocated' => $unallocated,
                        'kind' => $this->kindOf($transaction),
                        'refunded' => $transaction->successfulRefund !== null,
                    ]);
                }
            });

        return $rows;
    }

    // Who paid: the member's own card, an organisation's card (SCRUM-420), or an old label-only "organisation pays".
    private function kindOf(Transaction $transaction): string
    {
        if ($transaction->organization_id === null) {
            return 'member';
        }

        return str_starts_with((string) $transaction->reference, ChargeOrganizationForModelAction::REFERENCE_PREFIX)
            ? 'organisation_card'
            : 'organisation_label_only';
    }
}
