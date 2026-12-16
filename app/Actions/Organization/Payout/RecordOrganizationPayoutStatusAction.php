<?php

namespace App\Actions\Organization\Payout;

use App\Actions\Action;
use App\Enums\CounsellorPayoutStatusEnum;
use App\Enums\OrganizationEarningStatusEnum;
use App\Enums\OrganizationEarningStatusSourceEnum;
use App\Enums\RefundStatusEnum;
use App\Models\OrganizationEarning;
use App\Models\OrganizationEarningStatusHistory;
use App\Models\OrganizationPayout;
use App\Models\Refund;
use App\Notifications\OrganizationPayoutStatusNotification;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;

// SCRUM-545 (P8-5): the one place an organisation payout's status is recorded -- from ProcessOrganizationPayoutJob
// (Paystack's own answer, or a payout not sent because of a hold or a refund) and from the transfer.* webhook
// (ProcessPaystackWebhookJob, by the `org_payout_` reference prefix). RecordCounsellorPayoutStatusAction's rules:
// re-read under a lock, a repeat changes nothing, and SUCCEEDED/FAILED are final (a later, different event is logged and
// ignored -- a reversal after a success is a manual matter).
//
// Settling moves ONLY the shares this payout still holds (PROCESSING, organization_payout_id = this payout) -- never a
// blanket update over every row pointing at it:
// - succeeded: PROCESSING -> PAID_OUT.
// - failed: PROCESSING -> PENDING (back in the balance for a new payout), except a share whose payment was refunded
//   (refund SUCCESS) while the payout held it -- the refund could only flag it then, so it is REVERSED now, the way the
//   refund would have reversed it. One whose refund is still in progress goes back to PENDING, where no payout claims it
//   until that refund fails, and the refund reverses it if it succeeds.
// Lock order: payout -> refunds (shared) -> organization_earnings (by id), the refund reconciliation's order.
//
// The organisation's owners and admins are told when THIS call recorded a success or a failure (after commit).
class RecordOrganizationPayoutStatusAction extends Action
{
    private const TERMINAL_STATUSES = [
        CounsellorPayoutStatusEnum::succeeded->value,
        CounsellorPayoutStatusEnum::failed->value,
    ];

    public function execute(OrganizationPayout $payout, string $status, string $source, ?string $message = null): OrganizationPayout
    {
        $recorded = false;

        $payout = DB::transaction(function () use ($payout, $status, $source, $message, &$recorded) {
            $payout = OrganizationPayout::query()->lockForUpdate()->findOrFail($payout->id);

            if ($payout->status === $status) {
                return $payout;
            }

            if (in_array($payout->status, self::TERMINAL_STATUSES, true)) {
                Log::warning('Ignored an organisation payout status update that would have moved it away from a terminal state.', [
                    'organization_payout_id' => $payout->id,
                    'current_status' => $payout->status,
                    'attempted_status' => $status,
                    'source' => $source,
                ]);

                return $payout;
            }

            $payout->update([
                'status' => $status,
                'failure_reason' => $status === CounsellorPayoutStatusEnum::failed->value ? $message : $payout->failure_reason,
            ]);

            $payout->statusHistories()->create([
                'status' => $status,
                'source' => $source,
                'message' => $message,
            ]);

            $recorded = true;

            if ($status === CounsellorPayoutStatusEnum::succeeded->value) {
                $this->markPaidOut($payout);
            }

            if ($status === CounsellorPayoutStatusEnum::failed->value) {
                $this->releaseClaimedEarnings($payout);
            }

            return $payout->refresh();
        });

        if ($recorded && in_array($status, self::TERMINAL_STATUSES, true)) {
            $this->notifyOrganization($payout);
        }

        return $payout;
    }

    private function markPaidOut(OrganizationPayout $payout): void
    {
        $earnings = $this->claimed($payout)->orderBy('id')->lockForUpdate()->get(['id']);

        OrganizationEarning::query()->whereIn('id', $earnings->modelKeys())
            ->update(['status' => OrganizationEarningStatusEnum::paidOut->value]);

        OrganizationEarningStatusHistory::recordMany($earnings->modelKeys(), OrganizationEarningStatusEnum::paidOut->value, OrganizationEarningStatusSourceEnum::payout->value, 'Paid out.');
    }

    private function releaseClaimedEarnings(OrganizationPayout $payout): void
    {
        // Each share's payment never changes, so a plain read finds which ones.
        $transactionIds = $this->claimed($payout)->pluck('transaction_id')->unique()->values();

        // Every refund of those payments, with a shared locking read (it waits for a refund being recorded right now and
        // sees its committed status), before the shares -- the refund reconciliation's order.
        $refunded = Refund::query()
            ->whereIn('transaction_id', $transactionIds)
            ->orderBy('id')
            ->sharedLock()
            ->get(['id', 'transaction_id', 'status'])
            ->where('status', RefundStatusEnum::success->value)
            ->map(fn (Refund $refund) => (int) $refund->transaction_id)
            ->all();

        [$reversed, $released] = $this->claimed($payout)->orderBy('id')->lockForUpdate()->get(['id', 'transaction_id'])
            ->partition(fn (OrganizationEarning $earning) => in_array((int) $earning->transaction_id, $refunded, true));

        OrganizationEarning::query()->whereIn('id', $reversed->modelKeys())
            ->update(['status' => OrganizationEarningStatusEnum::reversed->value]);
        OrganizationEarningStatusHistory::recordMany($reversed->modelKeys(), OrganizationEarningStatusEnum::reversed->value, OrganizationEarningStatusSourceEnum::refundReconciliation->value, 'Reversed -- the payout failed and the payment had been refunded.');

        // organization_payout_id stays pointing at this failed payout until a later payout claims the share.
        OrganizationEarning::query()->whereIn('id', $released->modelKeys())
            ->update(['status' => OrganizationEarningStatusEnum::pending->value]);
        OrganizationEarningStatusHistory::recordMany($released->modelKeys(), OrganizationEarningStatusEnum::pending->value, OrganizationEarningStatusSourceEnum::payout->value, 'Returned to the balance -- the payout failed.');

        if ($reversed->isNotEmpty()) {
            Log::info('A failed organisation payout reversed shares whose payments had been refunded, instead of returning them to the balance.', [
                'organization_payout_id' => $payout->id,
                'organization_earning_ids' => $reversed->modelKeys(),
            ]);
        }
    }

    // The shares this payout still holds.
    private function claimed(OrganizationPayout $payout)
    {
        return OrganizationEarning::query()
            ->where('organization_payout_id', $payout->id)
            ->where('status', OrganizationEarningStatusEnum::processing->value);
    }

    // Every owner and admin (`admins` holds both roles). A soft-deleted organisation's too: it is its money.
    private function notifyOrganization(OrganizationPayout $payout): void
    {
        $recipients = $payout->organization?->admins()->get() ?? collect();

        if ($recipients->isEmpty()) {
            Log::warning('An organisation payout settled, but the organisation has no owners or admins to tell.', ['organization_payout_id' => $payout->id]);

            return;
        }

        Notification::send($recipients, new OrganizationPayoutStatusNotification($payout));
    }
}
