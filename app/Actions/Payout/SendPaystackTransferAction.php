<?php

namespace App\Actions\Payout;

use App\Actions\Action;
use App\Enums\CounsellorPayoutStatusSourceEnum;
use App\Exceptions\PaymentsSimulatedException;
use App\Models\CounsellorPayout;
use App\Models\OrganizationPayout;
use App\Services\Paystack\PaystackClient;
use App\Support\PaystackTransferOutcome;
use App\Support\SimulatedPayments;
use Illuminate\Http\Client\HttpClientException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Log;
use Throwable;

// SCRUM-545 (P8-5): the Paystack Transfer call for one payout, pulled out of ProcessCounsellorPayoutJob (unchanged
// behaviour) so counsellor and organisation payouts (ProcessOrganizationPayoutJob) send money the same way. It never
// records a status: it returns what Paystack said (PaystackTransferOutcome), and the caller records it with its own
// Record*PayoutStatusAction, or it throws when the outcome is unknown (the job fails, its retry uses the SAME
// reference, and the failed-job alert fires).
//
// The rules, all from the counsellor job's history (see its comments and the 2026-12-14 decision log):
// - send_attempted_at is written and committed BEFORE Paystack is first called. Once set, the transfer may already exist
//   at Paystack (a timeout after Paystack accepted it), so nothing may record a failure Paystack didn't state.
// - A 5xx (or a connection failure) is unknown: rethrown, never a failure.
// - A 4xx on the first send is a definite rejection: failed.
// - A 4xx after an earlier send is asked about by reference (lookUpFinalOutcome()): only a final, matching answer counts.
class SendPaystackTransferAction extends Action
{
    public const NOT_INITIATED = 'Paystack could not initiate this transfer.';

    // Must be called with no transaction open (the marker has to be committed before the call).
    public function execute(CounsellorPayout|OrganizationPayout $payout, string $recipientCode, string $reason): PaystackTransferOutcome
    {
        // SCRUM-565 (SCRUM-561 M3): a simulated payout is never sent -- no Paystack call, no send marker (nothing can
        // have reached Paystack, so nothing is ever looked up). Counsellor and organisation payouts both.
        if ($payout->is_simulated) {
            return PaystackTransferOutcome::simulated();
        }

        // SCRUM-565 (security review L-2): a REAL payout while payments are simulated is held, plainly -- refused before
        // the send marker is written, so it never reads as "may have reached Paystack". The job fails (and alerts) with
        // the payout still PENDING and unmarked; once the switch is off it can be sent as normal (queue:retry). Only on
        // a first send: a marked payout already may have reached Paystack, and the client's own guard refuses its call.
        if (! self::mayHaveReachedPaystack($payout) && SimulatedPayments::isOn()) {
            throw PaymentsSimulatedException::switchedOn();
        }

        $mayHaveReachedPaystack = self::mayHaveReachedPaystack($payout);

        if (! $mayHaveReachedPaystack) {
            $payout->forceFill(['send_attempted_at' => now()])->save();
        }

        $source = CounsellorPayoutStatusSourceEnum::initiate->value;

        try {
            $response = PaystackClient::new()->initiateTransfer([
                'source' => 'balance',
                'reason' => $reason,
                'amount' => $payout->amount,
                'currency' => $payout->currency,
                'reference' => $payout->reference,
                'recipient' => $recipientCode,
            ]);
        } catch (RequestException $exception) {
            // A 5xx: we don't know whether the transfer went through -- retry the SAME payout/reference, never a new one.
            if ($exception->response->serverError()) {
                throw $exception;
            }

            if (! $mayHaveReachedPaystack) {
                return PaystackTransferOutcome::failed(self::NOT_INITIATED);
            }

            $response = $this->finalResponseOrRethrow($payout, $exception);
            $source = CounsellorPayoutStatusSourceEnum::retryLookup->value;
        }

        $this->rememberTransferCode($payout, $response);

        return PaystackTransferOutcome::fromResponse($response, $source);
    }

    // Asks Paystack what became of $payout's reference: a final, matching answer (success, or failed/reversed), or
    // $exception is thrown -- never a failure guessed from an inconclusive lookup, never a success Paystack didn't state.
    public function lookUpFinalOutcome(CounsellorPayout|OrganizationPayout $payout, Throwable $exception): PaystackTransferOutcome
    {
        $response = $this->finalResponseOrRethrow($payout, $exception);

        $this->rememberTransferCode($payout, $response);

        return PaystackTransferOutcome::fromResponse($response, CounsellorPayoutStatusSourceEnum::retryLookup->value);
    }

    // SCRUM-545 security review (L3): what Paystack says about a transfer -- a lookup by reference, or a transfer.*
    // webhook (ProcessPaystackWebhookJob) -- is recorded only if it is this payout's own transfer: the same reference,
    // amount (minor units) and currency. Otherwise it is logged and $exception thrown, so the job fails, the failed-job
    // alert fires and the payout is left exactly as it was for someone to check by hand. Counsellor and organisation
    // payouts both.
    public static function ensureTransferMatchesPayout(CounsellorPayout|OrganizationPayout $payout, array $data, Throwable $exception, string $logMessage): void
    {
        if (($data['reference'] ?? null) === $payout->reference
            && is_numeric($data['amount'] ?? null) && (int) $data['amount'] === (int) $payout->amount
            && strtoupper((string) ($data['currency'] ?? '')) === strtoupper((string) $payout->currency)) {
            return;
        }

        Log::warning($logMessage, [
            'payout' => $payout->id,
            'kind' => $payout instanceof OrganizationPayout ? 'organization' : 'counsellor',
        ]);

        throw $exception;
    }

    public static function mayHaveReachedPaystack(CounsellorPayout|OrganizationPayout $payout): bool
    {
        return ! is_null($payout->send_attempted_at);
    }

    private function rememberTransferCode(CounsellorPayout|OrganizationPayout $payout, array $response): void
    {
        $transferCode = $response['data']['transfer_code'] ?? null;

        if ($transferCode) {
            $payout->update(['transfer_code' => $transferCode]);
        }
    }

    private function finalResponseOrRethrow(CounsellorPayout|OrganizationPayout $payout, Throwable $exception): array
    {
        try {
            $response = PaystackClient::new()->verifyTransfer($payout->reference);
        } catch (HttpClientException) {
            throw $exception;
        }

        if (! in_array($response['data']['status'] ?? null, ['success', 'failed', 'reversed'], true)) {
            throw $exception;
        }

        // Security review: a new source of data on the money path, so it has to be this payout's own transfer. Anything
        // that doesn't match stays pending for someone to check by hand.
        self::ensureTransferMatchesPayout($payout, $response['data'], $exception, 'A payout lookup returned a transfer that does not match the payout; left for manual follow-up.');

        Log::info('A payout that may already have reached Paystack was looked up by its reference; recorded the outcome Paystack reports.', [
            'payout' => $payout->id,
            'kind' => $payout instanceof OrganizationPayout ? 'organization' : 'counsellor',
            'status' => $response['data']['status'],
        ]);

        return $response;
    }
}
