<?php

namespace App\Actions\Payout;

use App\Actions\Action;
use App\DTOs\TriggerPayoutDTO;
use App\Enums\CounsellorEarningStatusEnum;
use App\Enums\CounsellorPayoutStatusEnum;
use App\Enums\CounsellorPayoutStatusSourceEnum;
use App\Exceptions\PayoutException;
use App\Jobs\ProcessCounsellorPayoutJob;
use App\Models\CounsellorEarning;
use App\Models\CounsellorPayout;
use App\Models\CounsellorPayoutAccount;
use App\Support\SimulatedPayments;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

// TT-7.6c/SCRUM-227: the highest-risk action in this ticket -- real money leaves the platform as
// a direct consequence of this succeeding. Idempotency mirrors RespondToRequestAction's existing
// lock-then-mutate idiom (architect recommendation): lock the rows about to be mutated, check
// their state under that lock, then mutate -- all inside one DB::transaction() -- so a concurrent
// second trigger (admin racing the counsellor, or a double-click) finds no `pending` earnings
// left to claim rather than claiming the same money twice.
class TriggerCounsellorPayoutAction extends Action
{
    public const ON_HOLD = 'Payouts are on hold while this counsellor is suspended. Nothing earned is lost; it can be withdrawn once the suspension ends.';

    public const REFERENCE_PREFIX = 'payout_';

    public const REAL_DESTINATION_WHILE_SIMULATED = 'Payments are simulated on this server, so nothing can be paid to a real payout destination. Set up your payout destination again to try a simulated payout.';

    public const SIMULATED_DESTINATION = 'This payout destination was set up while payments were simulated, so no real money can be paid to it. Set it up again with your real details.';

    // SCRUM-565: why a payout with this flag can't go to $account, or nothing. Also the job's check before sending
    // (ProcessCounsellorPayoutJob), since the destination can be replaced while a payout waits.
    public static function ensureDestinationMatches(CounsellorPayoutAccount $account, bool $simulated): void
    {
        if ((bool) $account->is_simulated === $simulated) {
            return;
        }

        throw new PayoutException($simulated ? self::REAL_DESTINATION_WHILE_SIMULATED : self::SIMULATED_DESTINATION, 422);
    }

    public function execute(TriggerPayoutDTO $dto): CounsellorPayout
    {
        $counsellor = GetPayoutTargetCounsellorAction::new()->execute($dto);

        // SCRUM-363: held, not forfeited -- the earnings stay pending and can be withdrawn once the
        // suspension ends. Whoever asks (the counsellor, or an admin on their behalf).
        if ($counsellor->isSuspended()) {
            throw new PayoutException(self::ON_HOLD, 403);
        }

        EnsureCounsellorHasPayoutDestinationAction::new()->execute($counsellor);

        $payoutAccount = $counsellor->payoutAccount;

        // SCRUM-565 (SCRUM-561 M3): one payout per trigger, real or simulated by the switch, and never mixed -- it claims
        // only earnings with its own flag, and its destination must have that flag too (a real payout never goes to a
        // simulated recipient, nor a simulated one to a real account).
        $simulated = SimulatedPayments::isOn();
        self::ensureDestinationMatches($payoutAccount, $simulated);

        $payout = DB::transaction(function () use ($dto, $counsellor, $payoutAccount, $simulated) {
            // Earnings are only claimable in the SAME currency as the counsellor's payout
            // destination -- this codebase has no cross-currency conversion (that's TT-7.9
            // territory), so an earning in a currency the destination can't receive simply stays
            // `pending` until either the destination's currency changes or multi-currency payout
            // support exists.
            $earnings = CounsellorEarning::query()
                ->where('counsellor_id', $counsellor->id)
                ->where('currency', $payoutAccount->currency)
                ->where('status', CounsellorEarningStatusEnum::pending->value)
                ->whereNotBeingRefunded()
                // SCRUM-561: a real payout never claims a simulated earning -- that would pay out money nobody paid --
                // and a simulated one never claims a real earning (SCRUM-565).
                ->whereSimulation($simulated)
                ->lockForUpdate()
                ->get();

            $availableAmount = (int) $earnings->sum('net_amount');

            EnsurePayoutMeetsMinimumThresholdAction::new()->execute($availableAmount, $payoutAccount->currency);

            $payout = CounsellorPayout::query()->create([
                'counsellor_id' => $counsellor->id,
                'initiated_by_id' => $dto->user->id,
                // A simulated reference carries the marker after the prefix (SimulatedPayments::identifier()).
                'reference' => $simulated ? SimulatedPayments::identifier(self::REFERENCE_PREFIX) : self::REFERENCE_PREFIX.Str::uuid(),
                'amount' => $availableAmount,
                'currency' => $payoutAccount->currency,
                'status' => CounsellorPayoutStatusEnum::pending->value,
                'is_simulated' => $simulated,
            ]);

            $payout->statusHistories()->create([
                'status' => CounsellorPayoutStatusEnum::pending->value,
                'source' => CounsellorPayoutStatusSourceEnum::initiate->value,
            ]);

            // Claim by flipping status AND recording which payout claimed it, inside the same
            // locked transaction that created $payout above -- a concurrent second trigger's own
            // `where('status', 'pending')` (evaluated after this transaction commits and its
            // locks release) then finds zero rows left to claim.
            CounsellorEarning::query()
                ->whereIn('id', $earnings->pluck('id'))
                ->update([
                    'status' => CounsellorEarningStatusEnum::processing->value,
                    'counsellor_payout_id' => $payout->id,
                ]);

            return $payout;
        });

        // Dispatched AFTER the transaction commits, not from inside it -- this queue connection's
        // `after_commit` config is false (checked, not assumed), so a job dispatched inside the
        // transaction could be picked up by a worker before the row/claimed-earnings are actually
        // committed, reading a payout that doesn't exist yet from the worker's own connection.
        ProcessCounsellorPayoutJob::dispatch($payout->id);

        return $payout;
    }
}
