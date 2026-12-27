<?php

namespace App\Jobs;

use App\Actions\Payout\RecordCounsellorPayoutStatusAction;
use App\Actions\Payout\SendPaystackTransferAction;
use App\Enums\CounsellorEarningStatusEnum;
use App\Enums\CounsellorPayoutStatusEnum;
use App\Enums\CounsellorPayoutStatusSourceEnum;
use App\Enums\RefundStatusEnum;
use App\Models\CounsellorPayout;
use App\Support\PaystackTransferOutcome;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use RuntimeException;

// TT-7.6c/SCRUM-227: the real Paystack Transfer call, isolated here rather than inline in
// TriggerCounsellorPayoutAction -- dispatched only after that action's DB transaction commits
// (see its own comment on why), so this job never runs against a payout/claimed-earnings state
// that could still be rolled back.
class ProcessCounsellorPayoutJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public function __construct(private int $payoutId)
    {
        //
    }

    // SCRUM-255 (security-engineer finding, HIGH, second pass): checking "not yet terminal" here
    // is NOT the same as "Paystack hasn't been called yet" -- a payout sits in `processing`
    // (non-terminal) for as long as an async Paystack response is outstanding, and
    // WithoutOverlapping's lock below only blocks a TRULY concurrent redelivery; it releases the
    // instant this method returns, which happens the moment this job records `processing` and
    // exits normally. A redelivery arriving any time after that -- the common case for a
    // live-mode async Transfer, per this job's own comment further down -- would find the lock
    // free and, under the old "skip only succeeded/failed" guard, call Paystack a SECOND time.
    // `pending` is the ONLY status in which this job has never yet called Paystack for this
    // payout -- every other status (processing, succeeded, failed) means either an attempt
    // already happened, or the outcome is final. Proceeding only from `pending` closes this for
    // good, independent of whatever the WithoutOverlapping lock's state happens to be. Mirrors
    // ProcessRefundJob's identical fix.
    private const ELIGIBLE_STATUS = CounsellorPayoutStatusEnum::pending->value;

    public const NOT_SENT_REFUNDED = 'Not sent: it included earnings from a payment that has been, or is being, refunded.';

    // SCRUM-565: the destination was replaced, between real and simulated, while the payout waited.
    public const NOT_SENT_DESTINATION_CHANGED = 'Not sent: the payout destination was changed between real and simulated after this payout was requested.';

    // Serializes a genuinely CONCURRENT redelivery (a visibility-timeout mid-flight, before this
    // job has even returned) so two workers can never both pass the ELIGIBLE_STATUS check above
    // at the same instant and both call Paystack. Deliberately a belt-and-braces addition to (not
    // a replacement for) that check -- see its own comment for why the status check alone is what
    // actually closes the ticket's named gap. expireAfter comfortably covers a slow Paystack
    // response (PaystackClient sets a 5s connect / 15s total timeout since SCRUM-272, well inside this)
    // without leaving a crashed worker's lock stuck indefinitely.
    public function middleware(): array
    {
        return [(new WithoutOverlapping($this->payoutId))->releaseAfter(5)->expireAfter(120)];
    }

    public function handle(): void
    {
        $payout = CounsellorPayout::find($this->payoutId);

        if (! $payout || $payout->status !== self::ELIGIBLE_STATUS) {
            return;
        }

        $counsellor = $payout->counsellor;

        // SCRUM-363 (security review): a suspension that landed after the payout was requested
        // holds it -- still pending, not failed -- until ResumeHeldPayoutsAction sends it again.
        if ($counsellor->isSuspended()) {
            Log::info('Payout held while the counsellor is suspended.', ['payout' => $payout->id]);

            return;
        }

        // Bugfix (2026-12-14, security review): whether an earlier run already called Paystack for this
        // payout -- the durable send_attempted_at marker, never $this->attempts(), which a fresh
        // dispatch (ResumeHeldPayoutsAction) or an operator's queue:retry resets to 1. Once set, the
        // transfer may already exist at Paystack (a timeout after Paystack accepted it), so nothing
        // below may record a failure without Paystack saying so: that would release the earnings for
        // a new payout and pay them twice.
        $mayHaveReachedPaystack = SendPaystackTransferAction::mayHaveReachedPaystack($payout);

        // A payout's amount is fixed when it claims its earnings, so one queued -- or held through a
        // suspension -- while a payment behind it is refunded would send the refunded money too.
        // A refund still in progress counts as well (its earning isn't claimable either --
        // TriggerCounsellorPayoutAction).
        if ($this->includesRefundedEarnings($payout)) {
            if (! $mayHaveReachedPaystack) {
                // Never sent: not sent now either. Recorded failed, which reverses the refunded
                // earnings and returns the rest to the balance for a new payout. If this throws, the
                // marker was never written, so a retry runs this check again.
                RecordCounsellorPayoutStatusAction::new()->execute(
                    $payout,
                    CounsellorPayoutStatusEnum::failed->value,
                    CounsellorPayoutStatusSourceEnum::initiate->value,
                    self::NOT_SENT_REFUNDED
                );

                return;
            }

            // Maybe sent: neither failed on a guess nor sent again with the refunded money in it.
            // Paystack's own answer for the reference is recorded; anything inconclusive is left
            // pending for manual follow-up (the job fails, and the failed-job alert fires).
            $outcome = SendPaystackTransferAction::new()->lookUpFinalOutcome($payout, new RuntimeException(
                "Payout {$payout->id} includes refunded earnings and may already have reached Paystack -- left for manual follow-up."
            ));

            $this->record($payout, $outcome);

            return;
        }

        // SCRUM-565 (SCRUM-561 M3): a real payout is never sent to a simulated recipient, nor a simulated one "sent" to
        // a real account -- the destination may have been set up again while this waited. Never sent: failed, so its
        // earnings go back to the balance. Maybe sent (a real payout's earlier run): Paystack's own answer, as above.
        $account = $counsellor->payoutAccount;

        if ((bool) $account?->is_simulated !== (bool) $payout->is_simulated) {
            if (! $mayHaveReachedPaystack) {
                $this->record($payout, PaystackTransferOutcome::failed(self::NOT_SENT_DESTINATION_CHANGED));

                return;
            }

            $this->record($payout, SendPaystackTransferAction::new()->lookUpFinalOutcome($payout, new RuntimeException(
                "Payout {$payout->id} may already have reached Paystack, and its destination has since changed between real and simulated -- left for manual follow-up."
            )));

            return;
        }

        // SCRUM-545 (P8-5): the transfer itself -- the marker, the call, and what a 4xx/5xx means -- is
        // SendPaystackTransferAction now, shared with organisation payouts. Behaviour unchanged (TT-7.6c/SCRUM-227,
        // SCRUM-272, SCRUM-376 and the 2026-12-14 bugfix; their reasoning is on that action). Paystack's test-mode
        // transfers commonly answer synchronously ('success'), live ones asynchronously ('pending'/'otp', settled by
        // a transfer.* webhook): a final answer is recorded now, anything else leaves the payout processing.
        $outcome = SendPaystackTransferAction::new()->execute(
            $payout,
            $account->recipient_code,
            'TalkTherapy counsellor payout'
        );

        $this->record($payout, $outcome);
    }

    private function record(CounsellorPayout $payout, PaystackTransferOutcome $outcome): void
    {
        RecordCounsellorPayoutStatusAction::new()->execute(
            $payout->fresh(),
            $outcome->status,
            $outcome->source,
            $outcome->message
        );
    }

    private function includesRefundedEarnings(CounsellorPayout $payout): bool
    {
        return $payout->earnings()
            ->where('status', CounsellorEarningStatusEnum::processing->value)
            ->whereHas('transaction.refunds', fn ($query) => $query->whereIn('status', RefundStatusEnum::activeValues()))
            ->exists();
    }
}
