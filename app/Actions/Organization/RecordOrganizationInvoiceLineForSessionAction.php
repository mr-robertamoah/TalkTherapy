<?php

namespace App\Actions\Organization;

use App\Actions\Action;
use App\Actions\Therapy\GetTherapyClientsAction;
use App\Actions\Transaction\GetPayableAmountAction;
use App\Actions\Transaction\ResolvePlatformFeePolicyAction;
use App\Enums\OrganizationInvoiceStatusEnum;
use App\Enums\TherapyPerPaymentEnum;
use App\Enums\TransactionStatusEnum;
use App\Models\Counsellor;
use App\Models\Organization;
use App\Models\OrganizationCounsellorCompensation;
use App\Models\OrganizationInvoice;
use App\Models\OrganizationInvoiceLine;
use App\Models\PaymentAccessGrant;
use App\Models\Session;
use App\Models\Therapy;
use App\Models\User;
use App\Support\OrganizationReconciliationMemberLabel;
use App\Support\PlatformFeePolicy;
use App\Support\SimulatedPayments;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Throwable;

// TT-7.3b-e/SCRUM-236: hooked into ChangeSessionStatusAction's `held` transition (see the
// comment there) -- the ONE place a retainer-covered Session's billable value gets computed AND
// PERSISTED, at the moment the clinical event happens, not lazily recomputed at settlement time.
// Architect decision: unlike GenerateCounsellorEarningsAction's own same-request recomputation
// window, the gap here between a session occurring and month-end settlement can be weeks --
// locking the amount in here avoids that class of drift entirely rather than accepting and
// merely logging it the way TT-7.3b-d does for pay-per-use.
//
// This action must NEVER throw: a session reaching `held` is a clinical fact that must always be
// recorded regardless of the org's billing hygiene (unlike ChargeOrganizationForModelAction,
// invoked by someone actively trying to pay who CAN be told what's missing). Every precondition
// failure below is a logged warning and a skip, never an exception -- and the whole body is
// wrapped defensively so an unexpected error here can't ever propagate into the caller's own
// session-status transition.
class RecordOrganizationInvoiceLineForSessionAction extends Action
{
    // "organisation id:counsellor id" => their current terms, or null -- for this session.
    private array $terms = [];

    public function execute(Session $session): void
    {
        try {
            $this->record($session);
        } catch (Throwable $exception) {
            Log::warning('Unable to record an organization invoice line for a held session.', [
                'session_id' => $session->id,
                'exception' => $exception->getMessage(),
            ]);
        }
    }

    private function record(Session $session): void
    {
        // SCRUM-616: a retainer covers one-to-one therapy only -- never a group's session (group places are paid per use,
        // by the member or their organisation's card). No line is written for one, whoever is in it.
        if (! $session->therapy()) {
            return;
        }

        // SCRUM-616 (security M2): the therapy's row, locked, with its client's opt-out read afresh -- the lock
        // DeclineTherapyOrganizationCoverAction takes, so the two can't overlap. Therapy before session, the app's order:
        // SessionService::withSessionLock (every held transition) has already taken this row ahead of the session's, so
        // here it is held already; a caller outside it (a seeder) takes it first. A session that started before the
        // opt-out stays billed (GetRetainerCoveringOrganizationAction::coveredDespiteDecline).
        $therapy = Therapy::query()->whereKey($session->for_id)->lockForUpdate()->first();

        if (! $therapy) {
            return;
        }

        // SCRUM-420 (security review): a session is billed once, for who was in it then. Ending a session
        // that's already held runs this again -- the line key alone would bill it twice over a changed client.
        if (OrganizationInvoiceLine::query()->where('session_id', $session->id)->exists()) {
            return;
        }

        // SCRUM-420: who the retainer may cover -- the therapy's client, with the organisation that covers them (its
        // counsellor's terms with it; GetRetainerCoveringOrganizationAction -- the payment gate's rule too, so a client
        // who turned the cover down for this therapy, SCRUM-616, isn't billed either). Therapy::addedby is polymorphic
        // (User or Counsellor) -- an org retainer covers a member, not a counsellor-initiated engagement.
        // SCRUM-600 (review): never a client who paid for it themselves (a successful payment, or an access grant that a
        // refund hasn't undone, for what they pay for -- the session, or the whole therapy when it is paid per therapy):
        // a client who paid while organisations were switched off isn't billed to the organisation too once they are
        // back on. While they are off nothing is billed at all -- coverage is empty, GetRetainerCoveringOrganizationAction.
        $retainer = GetRetainerCoveringOrganizationAction::new();
        $clients = GetTherapyClientsAction::new()->execute($therapy, $session->end_time);
        $payable = data_get($therapy->payment_data, 'per') === TherapyPerPaymentEnum::therapy->value ? $therapy : $session;
        $covered = $clients
            ->reject(fn (User $client) => self::paidThemselves($client, $payable))
            ->map(fn (User $client, int $seat) => ['client' => $client, 'seat' => $seat, 'organization' => $retainer->execute($therapy, $client, $session)])
            ->filter(fn (array $entry) => $entry['organization'] !== null)
            ->values();

        if ($covered->isEmpty()) {
            return;
        }

        $context = ['session_id' => $session->id, 'therapy_id' => $therapy->id];
        $counsellors = collect([$therapy->counsellor])->filter()->values();

        if ($counsellors->isEmpty()) {
            Log::warning('Cannot record a retainer invoice line -- therapy has no assigned counsellor.', $context + [
                'organization_id' => $covered->first()['organization']->id,
            ]);

            return;
        }

        $currency = GetPayableAmountAction::new()->execute($session)['currency'] ?? null;

        // TT-7.10a/SCRUM-467: the line's fee is decided when it's recorded (the session held), on the same clock that
        // picks the invoice's month. If it can't be worked out nothing is billed for this session (under-billing, never a
        // wrong fee) -- logged as an error, since it's lost revenue.
        $at = now();

        try {
            $fees = ResolvePlatformFeePolicyAction::new()->execute($at);
        } catch (Throwable $exception) {
            Log::error('Unable to resolve the platform fee for a held session -- no retainer invoice line recorded.', $context + [
                'exception' => $exception->getMessage(),
            ]);

            return;
        }

        foreach ($covered as $entry) {
            try {
                $this->recordFor($session, $therapy, $entry['client'], $entry['organization'], $counsellors, $currency, $context, [$entry['seat'], $clients->count()], $at, $fees);
            } catch (Throwable $exception) {
                Log::warning('Unable to record an organization invoice line for a held session.', $context + [
                    'organization_id' => $entry['organization']->id,
                    'exception' => $exception->getMessage(),
                ]);
            }
        }
    }

    // One line per counsellor for this client, as ComputeOrganizationPlaceLinesAction works them out from the counsellor's
    // terms -- the organisation's card charge's line-building too.
    private function recordFor(Session $session, Therapy $therapy, User $client, Organization $organization, Collection $counsellors, ?string $currency, array $context, array $seat, CarbonInterface $at, PlatformFeePolicy $fees): void
    {
        $context += ['organization_id' => $organization->id];

        $lines = $this->linesFor($session, $therapy, $organization, $counsellors, $seat, $fees, $context);

        if (! $lines) {
            return;
        }

        if (! $currency) {
            Log::warning('Cannot record a retainer invoice line -- this session has no resolvable currency.', $context);

            return;
        }

        $periodStart = $at->copy()->startOfMonth()->toDateString();
        $periodEnd = $at->copy()->endOfMonth()->toDateString();

        // Lookup key is (organization_id, currency, period_start), NOT just (organization_id,
        // period_start) -- architect finding: different counsellors covered by the same org can
        // have listed rates in different currencies, and summing mixed-currency amounts into one
        // invoice would be a real bug. Mirrors TriggerCounsellorPayoutAction's own
        // currency-scoped claiming.
        //
        // createOrFirst(), not firstOrCreate() -- mirrors GrantPaymentAccessAction's own
        // documented convention for a race against this exact unique constraint (two sessions for
        // the same org/currency/period reaching `held` concurrently).
        //
        // SCRUM-561: is_simulated is part of the unique key too (a period may have a real invoice and a simulated one),
        // so it is part of the lookup. SCRUM-566 (M4): the line goes on the period's simulated invoice when payments are
        // simulated now, or were when this therapy or group started (a free therapy under a real retainer -- the
        // user's decision), or the period OPENED while they were simulated (its simulated invoice carries
        // opened_while_simulated: the switch went off mid-period, and the period stays free). Otherwise the real
        // one. An invoice is never a mix of the two.
        $period = OrganizationInvoice::query()
            ->where('organization_id', $organization->id)
            ->where('currency', $currency)
            ->where('period_start', $periodStart);
        $simulated = SimulatedPayments::appliesTo($session)
            || (clone $period)->whereSimulated()->where('opened_while_simulated', true)->exists();

        $invoice = OrganizationInvoice::createOrFirst([
            'organization_id' => $organization->id,
            'currency' => $currency,
            'period_start' => $periodStart,
            'is_simulated' => $simulated,
        ], [
            'period_end' => $periodEnd,
            'status' => OrganizationInvoiceStatusEnum::open->value,
            // Only when made while the switch is on and before the period had any real invoice -- a simulated
            // invoice made for an older simulated therapy (switch off), or mid-period after real billing began,
            // never pulls real sessions onto it.
            'opened_while_simulated' => $simulated && SimulatedPayments::isOn() && ! (clone $period)->whereReal()->exists(),
        ]);

        // SCRUM-596: the invoice's row lock, held until the caller's transaction ends, so the over-billing report's --fix
        // (which deletes an emptied invoice under the same lock) can't delete it while this adds a line.
        OrganizationInvoice::query()->whereKey($invoice->id)->lockForUpdate()->first(['id']);

        // SCRUM-535: whether the member was anonymous in the therapy, as it is now -- the organisation's reconciliation
        // never names them on these lines if so, even if that changes later.
        $memberAnonymous = OrganizationReconciliationMemberLabel::isAnonymousIn($therapy, $client);

        // Unique on (session_id, counsellor_id, user_id) at the DB level -- this hook's own
        // idempotency guard. ChangeSessionStatusAction's `held` branch is not guaranteed to fire
        // only once per session (a replayed confirm, a retried request), so this must be
        // createOrFirst, never a bare create().
        foreach ($lines as $line) {
            $invoice->lines()->createOrFirst([
                'session_id' => $session->id,
                'counsellor_id' => $line['counsellor']->id,
                'user_id' => $client->id,
            ], [
                'net_amount' => $line['net'],
                'fee_amount' => $line['fee'],
                'platform_fee_waiver_id' => $line['platform_fee_waiver_id'],
                'waived_fee_amount' => $line['waived_fee_amount'],
                'currency' => $currency,
                'member_anonymous' => $memberAnonymous,
            ]);
        }
    }

    private function linesFor(Session $session, Therapy $therapy, Organization $organization, Collection $counsellors, array $seat, PlatformFeePolicy $fees, array $context): array
    {
        $termsFor = fn (Counsellor $counsellor) => $this->termsFor($counsellor, $organization, $context);

        // A therapy whose counsellor has no terms with this organisation isn't its to pay (warned by termsFor()).
        if ($counsellors->filter($termsFor)->isEmpty()) {
            return [];
        }

        $built = ComputeOrganizationPlaceLinesAction::new()->execute($therapy, $session, $counsellors, $fees, $termsFor, $seat);

        foreach ($built['skipped'] as $skipped) {
            if ($skipped['reason'] === 'unable_to_compute') {
                Log::warning('Cannot record a retainer invoice line -- unable to compute the compensation-driven share.', $context + [
                    'counsellor_id' => $skipped['counsellor']->id,
                    'exception' => $skipped['message'],
                ]);
            }
        }

        return $built['lines'];
    }

    // SCRUM-600 (review): the client paid for $payable themselves, or holds access to it that a refund hasn't undone.
    private static function paidThemselves(User $client, Therapy|Session $payable): bool
    {
        // A grant counts unless the payment it came from is no longer successful (refunded); one with no payment behind
        // it (given, not bought) always counts.
        return PaymentAccessGrant::query()
            ->where('user_id', $client->id)
            ->where('for_type', $payable::class)
            ->where('for_id', $payable->id)
            ->where(fn ($query) => $query->whereNull('transaction_id')
                ->orWhereHas('transaction', fn ($query) => $query->where('status', TransactionStatusEnum::success->value)))
            ->exists()
            || $payable->transactions()
                ->where('user_id', $client->id)
                ->where('status', TransactionStatusEnum::success->value)
                ->exists();
    }

    // A counsellor's current terms with this organisation, or null (warned once per organisation and counsellor:
    // a retry asks the same).
    private function termsFor(Counsellor $counsellor, Organization $organization, array $context): ?OrganizationCounsellorCompensation
    {
        $key = $organization->id.':'.$counsellor->id;

        if (! array_key_exists($key, $this->terms)) {
            $this->terms[$key] = GetActiveOrganizationCounsellorAction::new()->execute($counsellor, $organization)?->latestCompensation;

            if (! $this->terms[$key]) {
                Log::warning('Cannot record a retainer invoice line -- no active compensation terms with this organization.', $context + ['counsellor_id' => $counsellor->id]);
            }
        }

        return $this->terms[$key];
    }
}
