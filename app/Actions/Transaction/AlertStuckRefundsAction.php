<?php

namespace App\Actions\Transaction;

use App\Actions\Action;
use App\Actions\Admin\NotifyUninvolvedAdminsAction;
use App\Enums\RefundStatusEnum;
use App\Enums\RefundStatusSourceEnum;
use App\Models\Counsellor;
use App\Models\CounsellorEarning;
use App\Models\Organization;
use App\Models\Refund;
use App\Models\User;
use App\Notifications\RefundStuckAdminNotification;
use Illuminate\Support\Facades\Log;
use Throwable;

// SCRUM-549: a refund in progress keeps its payment's counsellor earnings out of payouts (bugfix 2026-12-14), and
// nothing else settles one that stays PENDING or PROCESSING -- ProcessRefundJob gives up after its retries when
// Paystack's answer stays unclear, and the refund.processed/refund.failed webhook may never come. Once a day this asks
// Paystack about every refund in progress for longer than payments.stuck_refund_alert_after_days and records a definite
// answer the usual way (LookUpRefundOutcomeAction, RecordRefundStatusAction -- which releases or reverses the
// earnings and tells the client). One still unsettled is alerted to the platform administrators, once per refund
// (refunds.stuck_alerted_at, claimed before sending). Refunds already alerted keep being looked up daily.
class AlertStuckRefundsAction extends Action
{
    private const IN_PROGRESS = [
        RefundStatusEnum::pending->value,
        RefundStatusEnum::processing->value,
    ];

    /**
     * @return array{resolved: int, alerted: int, stillStuck: int}
     */
    public function execute(): array
    {
        $counts = ['resolved' => 0, 'alerted' => 0, 'stillStuck' => 0];

        Refund::query()
            ->whereIn('status', self::IN_PROGRESS)
            // SCRUM-561: a simulated refund has nothing to ask Paystack about, and never alerts anyone.
            ->whereReal()
            ->where('created_at', '<=', now()->subDays((int) config('payments.stuck_refund_alert_after_days')))
            ->with('transaction')
            ->lazyById()
            ->each(function (Refund $refund) use (&$counts) {
                if ($this->settledWithPaystack($refund)) {
                    $counts['resolved']++;

                    return;
                }

                // Alerted once: one already alerted (or claimed by another run) is only counted.
                if ($refund->stuck_alerted_at) {
                    $counts['stillStuck']++;
                } elseif ($this->alert($refund)) {
                    $counts['alerted']++;
                } else {
                    $counts['stillStuck']++;
                }
            });

        if (array_sum($counts) > 0) {
            Log::info('Stuck refunds checked.', $counts);
        }

        return $counts;
    }

    // A definite answer from Paystack, recorded. An unclear one (no refund id to ask by, a status that isn't final,
    // Paystack unreachable, a record that doesn't match) leaves the refund as it is; one refund never stops the rest.
    private function settledWithPaystack(Refund $refund): bool
    {
        try {
            $response = LookUpRefundOutcomeAction::new()->execute($refund);

            if (! $response) {
                return false;
            }

            $recorded = RecordRefundStatusAction::new()->execute(
                $refund,
                LookUpRefundOutcomeAction::statusOf($response),
                RefundStatusSourceEnum::stuckLookup->value,
                $response['data']['status'],
            );

            return ! in_array($recorded->status, self::IN_PROGRESS, true);
        } catch (Throwable $exception) {
            Log::warning('Could not check a stuck refund with Paystack.', [
                'refund_id' => $refund->id,
                'error' => class_basename($exception),
            ]);

            return false;
        }
    }

    // Claimed first with a conditional update (still in progress, never alerted), so two runs at once -- or a re-run --
    // alert once. Given back when nobody could be told, so the next run tries again.
    private function alert(Refund $refund): bool
    {
        $claimed = Refund::query()
            ->whereKey($refund->id)
            ->whereIn('status', self::IN_PROGRESS)
            ->whereNull('stuck_alerted_at')
            ->toBase()
            ->update(['stuck_alerted_at' => now()]);

        if ($claimed !== 1) {
            return false;
        }

        $refund->refresh();
        $involved = $this->involvedUserIds($refund);

        $result = NotifyUninvolvedAdminsAction::new()->execute(
            fn (User $admin) => in_array($admin->id, $involved, true),
            new RefundStuckAdminNotification($refund),
            about: 'a stuck refund',
        );

        if (! $result->reachedSomeone()) {
            Refund::query()->whereKey($refund->id)->toBase()->update(['stuck_alerted_at' => null]);
            // NotifyUninvolvedAdminsAction logs (or reports) why, without saying which refund.
            Log::warning('A stuck refund alert reached nobody; it will be tried again on the next run.', ['refund_id' => $refund->id]);

            return false;
        }

        return true;
    }

    // Not the one to follow it up: an administrator who asked for the refund, paid, or whose place it paid for (SCRUM-620:
    // a guardian may have paid for, and asked about, a ward's place), a counsellor whose earning it holds, or -- for a
    // payment an organisation financed -- someone who helps run that organisation.
    /** @return array<int, int> */
    private function involvedUserIds(Refund $refund): array
    {
        $transaction = $refund->transaction;

        $counsellorUserIds = Counsellor::query()
            ->whereIn('id', CounsellorEarning::query()->where('transaction_id', $refund->transaction_id)->select('counsellor_id'))
            ->pluck('user_id')
            ->all();

        $organizationAdminIds = $transaction?->organization_id
            ? Organization::query()->find($transaction->organization_id)?->admins()->pluck('users.id')->all() ?? []
            : [];

        return array_values(array_unique(array_map('intval', array_filter([
            $refund->requested_by_id, $transaction?->user_id, $transaction?->payer_id, ...$counsellorUserIds, ...$organizationAdminIds,
        ]))));
    }
}
