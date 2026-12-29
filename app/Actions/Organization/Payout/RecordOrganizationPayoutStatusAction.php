<?php

namespace App\Actions\Organization\Payout;

use App\Actions\Action;
use App\Actions\Payout\GetPayoutFailureAdminsAction;
use App\Enums\CounsellorPayoutStatusEnum;
use App\Enums\OrganizationEarningStatusEnum;
use App\Enums\OrganizationEarningStatusSourceEnum;
use App\Enums\RefundStatusEnum;
use App\Models\OrganizationEarning;
use App\Models\OrganizationEarningStatusHistory;
use App\Models\OrganizationPayout;
use App\Models\Refund;
use App\Notifications\OrganizationPayoutFailedAdminNotification;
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
// SCRUM-553: a failure is also emailed to two platform administrators (RecordCounsellorPayoutStatusAction's convention),
// (never one who helps run the organisation), with what came back to the balance, what was reversed, and what they can
// do -- unless $tellAdmins is false: the job passes false for a payout it refused to send because of a hold or a refund
// (expected, and already explained to the organisation). A changed account is still emailed (security review L4).
class RecordOrganizationPayoutStatusAction extends Action
{
    private const TERMINAL_STATUSES = [
        CounsellorPayoutStatusEnum::succeeded->value,
        CounsellorPayoutStatusEnum::failed->value,
    ];

    public function execute(OrganizationPayout $payout, string $status, string $source, ?string $message = null, bool $tellAdmins = true): OrganizationPayout
    {
        $recorded = false;
        $amounts = ['returned' => 0, 'reversed' => 0];

        $payout = DB::transaction(function () use ($payout, $status, $source, $message, &$recorded, &$amounts) {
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
                $amounts = $this->releaseClaimedEarnings($payout);
            }

            return $payout->refresh();
        });

        if ($recorded && in_array($status, self::TERMINAL_STATUSES, true)) {
            $organizationTold = $this->notifyOrganization($payout);

            if ($status === CounsellorPayoutStatusEnum::failed->value) {
                $this->notifyAdminsOfFailure($payout, $amounts, $organizationTold, $tellAdmins);
            }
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

    /**
     * @return array{returned: int, reversed: int} the amounts (minor units) returned to the balance and reversed
     */
    private function releaseClaimedEarnings(OrganizationPayout $payout): array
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

        [$reversed, $released] = $this->claimed($payout)->orderBy('id')->lockForUpdate()->get(['id', 'transaction_id', 'amount'])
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

        return ['returned' => (int) $released->sum('amount'), 'reversed' => (int) $reversed->sum('amount')];
    }

    // The shares this payout still holds.
    private function claimed(OrganizationPayout $payout)
    {
        return OrganizationEarning::query()
            ->where('organization_payout_id', $payout->id)
            ->where('status', OrganizationEarningStatusEnum::processing->value);
    }

    // Every owner and admin (`admins` holds both roles). A soft-deleted organisation's too: it is its money.
    // Whether anyone was told.
    private function notifyOrganization(OrganizationPayout $payout): bool
    {
        $recipients = $payout->organization?->admins()->get() ?? collect();

        if ($recipients->isEmpty()) {
            Log::warning('An organisation payout settled, but the organisation has no owners or admins to tell.', ['organization_payout_id' => $payout->id]);

            return false;
        }

        Notification::send($recipients, new OrganizationPayoutStatusNotification($payout));

        return true;
    }

    // SCRUM-553: two platform administrators, as for a counsellor payout (RecordCounsellorPayoutStatusAction).
    private function notifyAdminsOfFailure(OrganizationPayout $payout, array $amounts, bool $organizationTold, bool $tellAdmins): void
    {
        if (! $tellAdmins) {
            Log::info('An organisation payout was not sent (a hold or a refund); administrators were not emailed.', ['organization_payout_id' => $payout->id]);

            return;
        }

        // SCRUM-567 (SCRUM-561 M5): a simulated payout moved no money -- nothing for an administrator to follow up (as
        // RecordCounsellorPayoutStatusAction). The organisation is still told, labelled (OrganizationPayoutStatusNotification).
        if ($payout->is_simulated) {
            Log::info('A simulated organisation payout failed; administrators were not emailed.', ['organization_payout_id' => $payout->id]);

            return;
        }

        $admins = GetPayoutFailureAdminsAction::new()->execute($payout->organization?->admins()->pluck('users.id')->all() ?? []);

        if ($admins->isEmpty()) {
            Log::critical('An organisation payout failed, but there is no administrator to tell.', ['organization_payout_id' => $payout->id]);

            return;
        }

        Notification::send($admins, new OrganizationPayoutFailedAdminNotification($payout, $amounts['returned'], $amounts['reversed'], $organizationTold));
    }
}
