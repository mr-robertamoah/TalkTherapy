<?php

namespace App\Jobs;

use App\Actions\Organization\Payout\GetOrganizationPayoutHoldAction;
use App\Actions\Organization\Payout\RecordOrganizationPayoutStatusAction;
use App\Actions\Payout\SendPaystackTransferAction;
use App\Enums\CounsellorEarningStatusEnum;
use App\Enums\OrganizationEarningStatusEnum;
use App\Enums\RefundStatusEnum;
use App\Models\CounsellorEarning;
use App\Models\Organization;
use App\Models\OrganizationPayout;
use App\Models\OrganizationPayoutAccount;
use App\Models\Refund;
use App\Services\OrganizationPayoutAccountService;
use App\Support\PaystackTransferOutcome;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use RuntimeException;

// SCRUM-545 (P8-5): sends one organisation payout through Paystack (SendPaystackTransferAction, shared with counsellor
// payouts), dispatched by TriggerOrganizationPayoutAction after its claim commits. Proceeds only from PENDING (the only
// status in which Paystack was never called for it -- ProcessCounsellorPayoutJob's rule), one run at a time.
//
// Before sending, it checks again, because the payout may have waited in the queue:
// 0. organisation payouts are still switched on (PAYMENTS_ORGANIZATION_REVENUE_SHARE_ENABLED; the webhook is never gated);
// then, in one transaction under the organisation's lock and the payout account's (notSendableBecause()):
// 1. none of its shares' payments is being, or has been, refunded, and no counsellor earning behind them is REVERSED;
// 2. the organisation is still not held (GetOrganizationPayoutHoldAction), and the account is still usable AND still at
//    the revision and recipient the payout was created with -- a change, even one approved since, is never paid to.
// If either fails and Paystack was never called, the payout is recorded FAILED (its shares go back to PENDING, or
// REVERSED if refunded) and the owners and admins are told. If Paystack may already have been called (an earlier run's
// marker), nothing is sent again and nothing is guessed: Paystack is asked about the reference, and an inconclusive
// answer fails the job for manual follow-up.
// The lock isn't held over the Paystack call (no lock over the network); the transfer goes to the recipient code stored
// on the payout, which was just checked against the account.
class ProcessOrganizationPayoutJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public const NOT_SENT_REFUNDED = 'Not sent: it included shares of a payment that has been, or is being, refunded.';

    public const NOT_SENT_ACCOUNT_CHANGED = 'Not sent: the payout account changed after this payout was started.';

    // Security review (L1): a payout queued, or retried, after PAYMENTS_ORGANIZATION_REVENUE_SHARE_ENABLED was switched off.
    public const NOT_SENT_DISABLED = 'Not sent: organisation payouts are switched off.';

    public const TRANSFER_REASON = 'TalkTherapy organisation payout';

    // Devops review: a 5xx or an unreachable Paystack is retried on the SAME reference -- after 30 s, then 2 minutes
    // (the queue's default tries), rather than straight away. The counsellor job has no backoff yet (a follow-up).
    public array $backoff = [30, 120];

    public function __construct(private int $payoutId)
    {
        //
    }

    public function middleware(): array
    {
        return [(new WithoutOverlapping('organization-payout-'.$this->payoutId))->releaseAfter(5)->expireAfter(120)];
    }

    public function handle(): void
    {
        $payout = OrganizationPayout::find($this->payoutId);

        if (! $payout || ! $payout->isPending()) {
            return;
        }

        $notSentBecause = OrganizationPayoutAccountService::enabled() ? $this->notSendableBecause($payout) : self::NOT_SENT_DISABLED;

        if ($notSentBecause) {
            if (! SendPaystackTransferAction::mayHaveReachedPaystack($payout)) {
                Log::info('An organisation payout was not sent.', ['organization_payout_id' => $payout->id, 'reason' => $notSentBecause]);

                // SCRUM-553: a hold or refund refusal before sending isn't emailed to administrators; a changed account is.
                $this->record($payout, PaystackTransferOutcome::failed($notSentBecause), tellAdmins: $notSentBecause === self::NOT_SENT_ACCOUNT_CHANGED);

                return;
            }

            $this->record($payout, SendPaystackTransferAction::new()->lookUpFinalOutcome($payout, new RuntimeException(
                "Organisation payout {$payout->id} may already have reached Paystack but can't be sent now ({$notSentBecause}) -- left for manual follow-up."
            )));

            return;
        }

        $this->record($payout, SendPaystackTransferAction::new()->execute($payout, $payout->recipient_code, self::TRANSFER_REASON));
    }

    private function record(OrganizationPayout $payout, PaystackTransferOutcome $outcome, bool $tellAdmins = true): void
    {
        RecordOrganizationPayoutStatusAction::new()->execute($payout->fresh(), $outcome->status, $outcome->source, $outcome->message, $tellAdmins);
    }

    // Why the payout can't be sent now, or null -- all read in one transaction, with locks in this order: the
    // organisation, the payout account (their own writers' order), then (security review L2) the shares' refunds with a
    // shared locking read and their counsellor earnings likewise, each by id -- the claim's and the refund
    // reconciliation's order. A refund recorded after this commits, while Paystack is being called, can only flag the
    // share (P8-3); if the transfer then fails, RecordOrganizationPayoutStatusAction reverses it.
    private function notSendableBecause(OrganizationPayout $payout): ?string
    {
        return DB::transaction(function () use ($payout) {
            $organization = Organization::withTrashed()->whereKey($payout->organization_id)->lockForUpdate()->first();
            $account = OrganizationPayoutAccount::query()->where('organization_id', $payout->organization_id)->lockForUpdate()->first();

            if ($this->includesRefundedEarnings($payout)) {
                return self::NOT_SENT_REFUNDED;
            }

            if ($hold = GetOrganizationPayoutHoldAction::new()->execute($organization, $account)) {
                return GetOrganizationPayoutHoldAction::failureReason($hold);
            }

            // SCRUM-565: and still real or simulated, as the payout is (a change bumps the revision anyway; this says it
            // outright -- a real payout never goes to a simulated recipient).
            if ($account->revision !== $payout->payout_account_revision || $account->recipient_code !== $payout->recipient_code
                || (bool) $account->is_simulated !== (bool) $payout->is_simulated) {
                return self::NOT_SENT_ACCOUNT_CHANGED;
            }

            return null;
        });
    }

    // A share's payment never changes, so a plain read finds them; the refunds and counsellor earnings are read locked.
    private function includesRefundedEarnings(OrganizationPayout $payout): bool
    {
        $shares = $payout->earnings()
            ->where('status', OrganizationEarningStatusEnum::processing->value)
            ->get(['id', 'transaction_id', 'counsellor_earning_id']);

        if ($shares->isEmpty()) {
            return false;
        }

        $refunding = Refund::query()
            ->whereIn('transaction_id', $shares->pluck('transaction_id')->unique()->values())
            ->orderBy('id')
            ->sharedLock()
            ->get(['id', 'transaction_id', 'status'])
            ->contains(fn (Refund $refund) => in_array($refund->status, RefundStatusEnum::activeValues(), true));

        if ($refunding) {
            return true;
        }

        return CounsellorEarning::query()
            ->whereIn('id', $shares->pluck('counsellor_earning_id')->unique()->values())
            ->orderBy('id')
            ->sharedLock()
            ->get(['id', 'status'])
            ->contains(fn (CounsellorEarning $earning) => $earning->status === CounsellorEarningStatusEnum::reversed->value);
    }
}
