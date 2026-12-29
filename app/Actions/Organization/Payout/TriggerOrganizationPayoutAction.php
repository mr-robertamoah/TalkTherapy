<?php

namespace App\Actions\Organization\Payout;

use App\Actions\Action;
use App\Actions\Payout\EnsurePayoutMeetsMinimumThresholdAction;
use App\DTOs\OrganizationDTO;
use App\Enums\CounsellorEarningStatusEnum;
use App\Enums\CounsellorPayoutStatusEnum;
use App\Enums\CounsellorPayoutStatusSourceEnum;
use App\Enums\OrganizationEarningStatusEnum;
use App\Enums\OrganizationEarningStatusSourceEnum;
use App\Enums\RefundStatusEnum;
use App\Exceptions\PayoutException;
use App\Jobs\ProcessOrganizationPayoutJob;
use App\Models\CounsellorEarning;
use App\Models\Organization;
use App\Models\OrganizationEarning;
use App\Models\OrganizationEarningStatusHistory;
use App\Models\OrganizationPayout;
use App\Models\OrganizationPayoutAccount;
use App\Models\Refund;
use App\Support\SimulatedPayments;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

// SCRUM-545 (P8-5): an owner, or a platform administrator on the organisation's behalf, starts a payout of the
// organisation's PENDING revenue shares in its payout account's currency. The minimum payout applies to both, with no
// administrator bypass (EnsurePayoutMeetsMinimumThresholdAction, the counsellor rule). Holds:
// GetOrganizationPayoutHoldAction. The transfer is sent by ProcessOrganizationPayoutJob, dispatched after commit.
//
// Claiming, in ONE transaction, with locks in this order (the same order as a refund's reconciliation --
// ReconcileRefundedTransactionEarningsAction: refund -> counsellor_earnings -> organization_earnings -- so the two can't
// deadlock each other):
//   1. the organisation row (FOR UPDATE) as the transaction's FIRST statement. Every payout of this organisation queues
//      here, and under MySQL REPEATABLE READ the plain reads after it see what the previous payout committed (the
//      lock-first rule, EnsureCounsellorOfferCapAction). Payout account changes and reviews take the same lock first.
//   2. the candidate shares' refunds (a shared locking read, every status), so a refund recorded right now is waited
//      for and seen -- the whereNotBeingRefunded() subquery alone is a plain read and could miss it.
//   3. their counsellor earnings (a shared locking read, by id): a REVERSED one means the payment was refunded.
//   4. the shares themselves (FOR UPDATE, by id), re-checked: still PENDING, in the currency, not being refunded, and
//      their counsellor earning not REVERSED.
// The shares move to PROCESSING with this payout's id, so a second claim (another owner, an administrator, a
// double-click) waiting at step 1 finds nothing left to claim.
class TriggerOrganizationPayoutAction extends Action
{
    public const NOTHING_TO_PAY = 'There is nothing to pay out yet.';

    public const REAL_ACCOUNT_WHILE_SIMULATED = 'Payments are simulated on this server, so nothing can be paid to a real payout account. Add the payout account again to try a simulated payout.';

    public const SIMULATED_ACCOUNT = 'This payout account was added while payments were simulated, so no real money can be paid to it. Add the payout account again with the organisation\'s real details.';

    public function execute(OrganizationDTO $dto): OrganizationPayout
    {
        EnsureCanStartOrganizationPayoutAction::new()->execute($dto->user, $dto->organization);

        $payout = DB::transaction(function () use ($dto) {
            // 1. The organisation, first.
            $organization = Organization::withTrashed()->whereKey($dto->organization->id)->lockForUpdate()->first();

            EnsureCanStartOrganizationPayoutAction::new()->execute($dto->user, $organization);

            // Read under the organisation's lock: SetOrganizationPayoutAccountAction and
            // ReviewOrganizationPayoutAccountAction change the account only while holding it.
            $account = $organization->payoutAccount()->first();

            if ($hold = GetOrganizationPayoutHoldAction::new()->execute($organization, $account)) {
                throw new PayoutException(GetOrganizationPayoutHoldAction::message($hold), 422);
            }

            // SCRUM-565 (SCRUM-561 M3): real or simulated by the switch, never mixed -- only shares with the payout's
            // flag, and only to an account with it (a real payout never goes to a simulated recipient).
            $simulated = SimulatedPayments::isOn();

            if (self::accountKindMismatch($account, $simulated)) {
                throw new PayoutException($simulated ? self::REAL_ACCOUNT_WHILE_SIMULATED : self::SIMULATED_ACCOUNT, 422);
            }

            $earnings = $this->claimable($organization, $account->currency, $simulated);
            $amount = (int) $earnings->sum('amount');

            EnsurePayoutMeetsMinimumThresholdAction::new()->execute($amount, $account->currency);

            if ($amount <= 0) {
                throw new PayoutException(self::NOTHING_TO_PAY, 422);
            }

            $payout = OrganizationPayout::query()->create([
                'organization_id' => $organization->id,
                'initiated_by_id' => $dto->user->id,
                'reference' => $simulated ? SimulatedPayments::identifier(OrganizationPayout::REFERENCE_PREFIX) : OrganizationPayout::REFERENCE_PREFIX.Str::uuid(),
                'amount' => $amount,
                'currency' => $account->currency,
                'status' => CounsellorPayoutStatusEnum::pending->value,
                'payout_account_revision' => $account->revision,
                'recipient_code' => $account->recipient_code,
                'is_simulated' => $simulated,
            ]);

            $payout->statusHistories()->create([
                'status' => CounsellorPayoutStatusEnum::pending->value,
                'source' => CounsellorPayoutStatusSourceEnum::initiate->value,
            ]);

            OrganizationEarning::query()->whereIn('id', $earnings->modelKeys())->update([
                'status' => OrganizationEarningStatusEnum::processing->value,
                'organization_payout_id' => $payout->id,
            ]);

            OrganizationEarningStatusHistory::recordMany(
                $earnings->modelKeys(),
                OrganizationEarningStatusEnum::processing->value,
                OrganizationEarningStatusSourceEnum::payout->value,
                'Claimed by a payout.',
                $dto->user->id,
            );

            return $payout;
        });

        // After the commit, never inside it (the queue's after_commit is false -- TriggerCounsellorPayoutAction).
        ProcessOrganizationPayoutJob::dispatch($payout->id);

        return $payout;
    }

    // SCRUM-567: whether $account is the other kind (real or simulated) from a payout made now -- such a payout is
    // refused. The one rule, also behind the dashboard's and the revenue page's explanation (OrganizationPayoutService,
    // GetOrganizationRevenueSummaryAction). No account is not a mismatch (that is a hold).
    public static function accountKindMismatch(?OrganizationPayoutAccount $account, bool $simulated): bool
    {
        return ! is_null($account) && (bool) $account->is_simulated !== $simulated;
    }

    // Steps 2-4 above: the shares this payout may claim, locked.
    private function claimable(Organization $organization, string $currency, bool $simulated): Collection
    {
        $candidates = OrganizationEarning::query()
            ->where('organization_id', $organization->id)
            ->where('currency', $currency)
            ->where('status', OrganizationEarningStatusEnum::pending->value)
            ->whereNotBeingRefunded()
            ->whereCounsellorEarningNotReversed()
            // SCRUM-561: a real payout never claims a simulated share, nor a simulated one a real share (SCRUM-565).
            ->whereSimulation($simulated)
            ->orderBy('id')
            ->get(['id', 'transaction_id', 'counsellor_earning_id']);

        if ($candidates->isEmpty()) {
            return new Collection;
        }

        // 2. Every refund of those payments, with a shared locking read (no status filter in SQL, as
        // RecordCounsellorPayoutStatusAction does), then filtered here.
        $refundedTransactionIds = Refund::query()
            ->whereIn('transaction_id', $candidates->pluck('transaction_id')->unique()->values())
            ->orderBy('id')
            ->sharedLock()
            ->get(['id', 'transaction_id', 'status'])
            ->filter(fn (Refund $refund) => in_array($refund->status, RefundStatusEnum::activeValues(), true))
            ->map(fn (Refund $refund) => (int) $refund->transaction_id)
            ->unique()
            ->all();

        // 3. Their counsellor earnings -- a shared lock (security review I1): only read here, never written; it still
        // waits for a refund reconciliation reversing one right now.
        $reversedEarningIds = CounsellorEarning::query()
            ->whereIn('id', $candidates->pluck('counsellor_earning_id')->unique()->values())
            ->orderBy('id')
            ->sharedLock()
            ->get(['id', 'status'])
            ->filter(fn (CounsellorEarning $earning) => $earning->status === CounsellorEarningStatusEnum::reversed->value)
            ->map(fn (CounsellorEarning $earning) => (int) $earning->id)
            ->all();

        // 4. The shares, re-checked as locked.
        return OrganizationEarning::query()
            ->whereIn('id', $candidates->modelKeys())
            ->orderBy('id')
            ->lockForUpdate()
            ->get()
            ->filter(fn (OrganizationEarning $earning) => $earning->status === OrganizationEarningStatusEnum::pending->value
                && $earning->is_simulated === $simulated
                && $earning->currency === $currency
                && (int) $earning->organization_id === (int) $organization->id
                && ! in_array((int) $earning->transaction_id, $refundedTransactionIds, true)
                && ! in_array((int) $earning->counsellor_earning_id, $reversedEarningIds, true))
            ->values();
    }
}
