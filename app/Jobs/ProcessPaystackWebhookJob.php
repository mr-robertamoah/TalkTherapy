<?php

namespace App\Jobs;

use App\Actions\Organization\Payout\RecordOrganizationPayoutStatusAction;
use App\Actions\Payout\RecordCounsellorPayoutStatusAction;
use App\Actions\Payout\SendPaystackTransferAction;
use App\Actions\Transaction\FindTransactionByReferenceAction;
use App\Actions\Transaction\RecordPaystackChargeOutcomeAction;
use App\Actions\Transaction\RecordRefundStatusAction;
use App\Enums\CounsellorPayoutStatusEnum;
use App\Enums\CounsellorPayoutStatusSourceEnum;
use App\Enums\RefundStatusEnum;
use App\Enums\RefundStatusSourceEnum;
use App\Enums\TransactionStatusEnum;
use App\Enums\TransactionStatusSourceEnum;
use App\Models\CounsellorPayout;
use App\Models\OrganizationPayout;
use App\Models\Refund;
use App\Models\Transaction;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use RuntimeException;

// Signature verification happens synchronously in the controller before this is ever dispatched
// -- this job only does the (potentially slower) status-recording work, so a sluggish handler
// can't make Paystack think the webhook delivery itself failed and retry unnecessarily. A
// failure here is caught and alerted on by AppService::alertAdminsOfFailedJob() (SCRUM-82), for
// free, since this is just another queued job.
class ProcessPaystackWebhookJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public function __construct(private array $payload)
    {
        //
    }

    public function handle(): void
    {
        $event = (string) ($this->payload['event'] ?? '');

        // TT-7.6c/SCRUM-227: extends this existing job with transfer events rather than a second
        // controller/route -- Paystack only supports one webhook URL per integration, so a
        // second route would buy no isolation and duplicate signature-verification code
        // (architect decision, SCRUM-224 review).
        if (str_starts_with($event, 'transfer.')) {
            $this->handleTransferEvent($event);

            return;
        }

        // TT-7.7d/SCRUM-252: extends this existing job with refund events, same reasoning as the
        // transfer branch above (one webhook URL, no isolation benefit from a second route).
        if (str_starts_with($event, 'refund.')) {
            $this->handleRefundEvent($event);

            return;
        }

        $this->handleChargeEvent($event);
    }

    private function handleChargeEvent(string $event): void
    {
        $reference = $this->payload['data']['reference'] ?? null;

        $status = match ($event) {
            'charge.success' => TransactionStatusEnum::success->value,
            'charge.failed' => TransactionStatusEnum::failed->value,
            default => null,
        };

        if (! $status) {
            return;
        }

        $transaction = $this->findRealTransaction($reference);

        if (! $transaction) {
            return;
        }

        // A mismatch here throws, which fails this job -- deliberately: AppService::
        // alertAdminsOfFailedJob() (SCRUM-82) already notifies admins on any queued-job failure,
        // so it doubles as the "flag for manual review" path this needs, without building a
        // second one (SCRUM-117). SCRUM-379: the amount check + record is the one shared with the
        // verify/charge callers; the status was already mapped above from the event name.
        RecordPaystackChargeOutcomeAction::new()->recordOutcome(
            $transaction,
            $status,
            $this->payload['data'] ?? [],
            TransactionStatusSourceEnum::webhook->value
        );
    }

    private function handleTransferEvent(string $event): void
    {
        $reference = $this->payload['data']['reference'] ?? null;

        $status = match ($event) {
            'transfer.success' => CounsellorPayoutStatusEnum::succeeded->value,
            // transfer.reversed is recorded identically to transfer.failed here -- see
            // RecordCounsellorPayoutStatusAction's own comment on why a reversal arriving after
            // an already-recorded success is deliberately NOT handled by this same branch.
            'transfer.failed', 'transfer.reversed' => CounsellorPayoutStatusEnum::failed->value,
            default => null,
        };

        if (! $status || ! is_string($reference) || $reference === '') {
            return;
        }

        $message = $this->payload['data']['reason'] ?? $this->payload['data']['failure_reason'] ?? null;

        // SCRUM-545 (P8-5): routed by the reference's prefix -- `org_payout_` is an organisation payout
        // (TriggerOrganizationPayoutAction), anything else the counsellor payouts as before. An unknown reference is
        // ignored either way.
        if (OrganizationPayout::isOrganizationReference($reference)) {
            $organizationPayout = OrganizationPayout::query()->whereReference($reference)->first();

            if ($organizationPayout && ! $this->ignoredAsSimulated($organizationPayout)) {
                $this->ensureTransferMatches($organizationPayout);

                RecordOrganizationPayoutStatusAction::new()->execute(
                    $organizationPayout,
                    $status,
                    CounsellorPayoutStatusSourceEnum::webhook->value,
                    $message
                );
            }

            return;
        }

        $payout = CounsellorPayout::query()->whereReference($reference)->first();

        if (! $payout || $this->ignoredAsSimulated($payout)) {
            return;
        }

        $this->ensureTransferMatches($payout);

        RecordCounsellorPayoutStatusAction::new()->execute(
            $payout,
            $status,
            CounsellorPayoutStatusSourceEnum::webhook->value,
            $message
        );
    }

    // SCRUM-545 security review (L3): a transfer event whose amount or currency isn't the payout's is never recorded --
    // logged and thrown (the failed-job alert), the payout left as it was. The same check as a lookup by reference.
    private function ensureTransferMatches(CounsellorPayout|OrganizationPayout $payout): void
    {
        SendPaystackTransferAction::ensureTransferMatchesPayout(
            $payout,
            $this->payload['data'] ?? [],
            new RuntimeException("A transfer webhook does not match payout {$payout->id} (amount or currency) -- not recorded, left for manual follow-up."),
            'A transfer webhook does not match the payout; not recorded, left for manual follow-up.'
        );
    }

    // TT-7.7d/SCRUM-252: unlike the transfer branch above, Paystack's refund endpoint takes no
    // caller-supplied idempotency reference (confirmed during this ticket's spike) -- a refund
    // event payload identifies the ORIGINAL transaction it's about (via a nested `transaction`
    // object, or a flat `transaction_reference` field, depending on payload version), not a
    // refund-specific reference of our own. Correlated back to the one active (non-terminal)
    // Refund row for that transaction -- EnsureTransactionIsRefundEligibleAction already
    // guarantees at most one exists at a time.
    private function handleRefundEvent(string $event): void
    {
        $status = match ($event) {
            'refund.processed' => RefundStatusEnum::success->value,
            'refund.failed' => RefundStatusEnum::failed->value,
            default => null,
        };

        if (! $status) {
            return;
        }

        $originalReference = $this->payload['data']['transaction']['reference']
            ?? $this->payload['data']['transaction_reference']
            ?? null;

        $transaction = $this->findRealTransaction($originalReference);

        if (! $transaction) {
            return;
        }

        $refund = $transaction->refunds()
            ->whereIn('status', [RefundStatusEnum::pending->value, RefundStatusEnum::processing->value])
            ->latest()
            ->first();

        if (! $refund || $this->ignoredAsSimulated($refund)) {
            return;
        }

        RecordRefundStatusAction::new()->execute(
            $refund,
            $status,
            RefundStatusSourceEnum::webhook->value,
            $this->payload['data']['status'] ?? null
        );
    }

    // SCRUM-564 (SCRUM-561): a Paystack event never changes a simulated transaction, or its refunds -- Paystack never
    // saw it, so an event naming it is forged or a mistake. Ignored like an unknown reference, and logged by id.
    // This covers every transaction the webhook can reach: a client's payment, an organisation's pay-per-use charge, a
    // retainer invoice's settlement and a card registration (all Transaction rows) -- and so the invoice, the card and
    // the earnings those would update.
    private function findRealTransaction(?string $reference): ?Transaction
    {
        $transaction = FindTransactionByReferenceAction::new()->execute($reference);

        return $transaction && ! $this->ignoredAsSimulated($transaction) ? $transaction : null;
    }

    // SCRUM-569 (SCRUM-561 M7): the same rule for every row type the webhook can change -- transactions (above),
    // counsellor and organisation payouts (transfer events) and refunds (refund events): a simulated row is never
    // changed by a Paystack event. Read from the row's own flag (never the switch), so it holds after the switch goes
    // off. Logged by id, never the payload.
    private function ignoredAsSimulated(Transaction|CounsellorPayout|OrganizationPayout|Refund $row): bool
    {
        if (! $row->is_simulated) {
            return false;
        }

        Log::warning('A Paystack webhook named a simulated '.Str::snake(class_basename($row), ' ').' -- ignored.', [
            'model' => class_basename($row),
            'id' => $row->id,
            'event' => (string) ($this->payload['event'] ?? ''),
        ]);

        return true;
    }
}
