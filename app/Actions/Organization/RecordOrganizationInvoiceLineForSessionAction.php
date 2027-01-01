<?php

namespace App\Actions\Organization;

use App\Actions\Action;
use App\Actions\Therapy\GetTherapyClientsAction;
use App\Actions\Transaction\GetPayableAmountAction;
use App\Actions\Transaction\ResolvePlatformFeePolicyAction;
use App\Enums\OrganizationInvoiceStatusEnum;
use App\Enums\TherapyPaymentTypeEnum;
use App\Enums\TherapyPerPaymentEnum;
use App\Enums\TransactionStatusEnum;
use App\Models\Counsellor;
use App\Models\GroupTherapy;
use App\Models\Organization;
use App\Models\OrganizationCounsellorCompensation;
use App\Models\OrganizationInvoice;
use App\Models\OrganizationInvoiceLine;
use App\Models\PaymentAccessGrant;
use App\Models\Session;
use App\Models\Therapy;
use App\Models\User;
use App\Support\GroupPlacePrice;
use App\Support\OrganizationReconciliationMemberLabel;
use App\Support\PlatformFeePolicy;
use App\Support\SimulatedPayments;
use Carbon\CarbonInterface;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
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
        $therapy = $session->therapy() ?? $session->groupTherapy();

        // A free group has nothing for a retainer to pay (its members are never asked to pay either). SCRUM-596: nor has a
        // FREE session of a paid group -- its members read it without paying (the payment gate never applies to it).
        if (! $therapy || ($therapy instanceof GroupTherapy && (
            $therapy->payment_type !== TherapyPaymentTypeEnum::paid->value
            || $session->payment_type === TherapyPaymentTypeEnum::free->value
        ))) {
            return;
        }

        // SCRUM-420 (security review): a session is billed once, for who was in it then. Ending a session
        // that's already held runs this again, and a group's members and counsellors may have changed since
        // -- the line key alone would bill the newcomers for a session they weren't in.
        if (OrganizationInvoiceLine::query()->where('session_id', $session->id)->exists()) {
            return;
        }

        // SCRUM-420: who the retainer may cover -- a therapy's client, or each member of a group (its user
        // creator and current members, never one of its own counsellors), each with the organisation that
        // covers them. Therapy::addedby is polymorphic (User or Counsellor) -- an org retainer covers a
        // member, not a counsellor-initiated engagement. SCRUM-596: a group only through a retainer whose billing config
        // includes group therapy (GetRetainerCoveringOrganizationAction -- the payment gate's rule too).
        // SCRUM-596: a group paid for once per therapy (PER_THERAPY) is billed once per covered member, on the first held
        // session they are covered for -- the whole-therapy price (GetPayableAmountAction gives a session of such a group
        // that price) -- never again for a later session. Members already billed for it are left out here.
        $perTherapyGroup = $therapy instanceof GroupTherapy && data_get($therapy->payment_data, 'per') === TherapyPerPaymentEnum::therapy->value;
        $retainer = GetRetainerCoveringOrganizationAction::new();
        $clients = GetTherapyClientsAction::new()->execute($therapy, $session->end_time);
        $alreadyBilled = $perTherapyGroup ? self::billedForGroup($therapy, $clients->pluck('id')->all()) : [];
        // SCRUM-600 (review): never a member who paid for it themselves (a successful payment, or an access grant that a
        // refund hasn't undone, for what they pay for -- the session, or the whole therapy when it is paid per therapy):
        // a member who paid while organisations were switched off isn't billed to the organisation too once they are
        // back on. While they are off nothing is billed at all -- coverage is empty, GetRetainerCoveringOrganizationAction.
        $payable = data_get($therapy->payment_data, 'per') === TherapyPerPaymentEnum::therapy->value ? $therapy : $session;
        $covered = $clients
            ->reject(fn (User $client) => in_array((int) $client->id, $alreadyBilled, true))
            ->reject(fn (User $client) => self::paidThemselves($client, $payable))
            ->map(fn (User $client, int $seat) => ['client' => $client, 'seat' => $seat, 'organization' => $retainer->execute($therapy, $client, $session)])
            ->filter(fn (array $entry) => $entry['organization'] !== null)
            ->values();

        if ($covered->isEmpty()) {
            return;
        }

        $context = ['session_id' => $session->id, 'therapy_id' => $therapy->id];
        // SCRUM-595: a group's GroupTherapy::payableCounsellorsFor() -- those who had joined before the session ended, the
        // same counsellors a member's own payment or the organisation's card charge is split among.
        $counsellors = $therapy instanceof GroupTherapy ? $therapy->payableCounsellorsFor($session) : collect([$therapy->counsellor])->filter()->values();

        if ($counsellors->isEmpty()) {
            Log::warning('Cannot record a retainer invoice line -- therapy has no assigned counsellor.', $context + [
                'organization_id' => $covered->first()['organization']->id,
            ]);

            return;
        }

        // SCRUM-595: a group place's currency is its price's (GroupPlacePrice: the group's for a per-therapy group).
        $currency = $therapy instanceof GroupTherapy
            ? GroupPlacePrice::currencyFor($session)
            : (GetPayableAmountAction::new()->execute($session)['currency'] ?? null);

        // TT-7.10a/SCRUM-467: the line's fee is decided when it's recorded (the session held), on the same clock that
        // picks the invoice's month, once for every member and counsellor. If it can't be worked out nothing is billed
        // for this session (under-billing, never a wrong fee) -- logged as an error, since it's lost revenue.
        $at = now();

        try {
            $fees = ResolvePlatformFeePolicyAction::new()->execute($at);
        } catch (Throwable $exception) {
            Log::error('Unable to resolve the platform fee for a held session -- no retainer invoice line recorded.', $context + [
                'exception' => $exception->getMessage(),
            ]);

            return;
        }

        // Each member on their own: one that fails doesn't stop the others being billed.
        foreach ($covered as $entry) {
            try {
                // SCRUM-596: a member's lines together or not at all (a savepoint inside the caller's transaction), so one
                // refused by the per-therapy key leaves none of theirs behind.
                DB::transaction(fn () => $this->recordFor($session, $therapy, $entry['client'], $entry['organization'], $counsellors, $currency, $context, [$entry['seat'], $clients->count()], $at, $fees, $perTherapyGroup ? $therapy : null));
            } catch (UniqueConstraintViolationException) {
                // SCRUM-596: another of the group's sessions, held at the same moment, billed this member first (the
                // per-therapy unique key) -- nothing more to bill.
            } catch (Throwable $exception) {
                Log::warning('Unable to record an organization invoice line for a held session.', $context + [
                    'organization_id' => $entry['organization']->id,
                    'exception' => $exception->getMessage(),
                ]);
            }
        }
    }

    // One line per counsellor for this member, as ComputeOrganizationPlaceLinesAction works them out -- the organisation's
    // card charge's line-building too. A therapy: from the counsellor's terms. A group (SCRUM-595): the group's listed price
    // for the member's place (a per-therapy group's own price, never an in-person session's), split among its counsellors
    // exactly as their own payment is; no counsellor's terms, so one who joined without any is paid for the session too.
    // $seat is a therapy's only. $perTherapyGroup: the group the member is billed once for (SCRUM-596), its lines marked.
    private function recordFor(Session $session, Therapy|GroupTherapy $therapy, User $client, Organization $organization, Collection $counsellors, ?string $currency, array $context, array $seat, CarbonInterface $at, PlatformFeePolicy $fees, ?GroupTherapy $perTherapyGroup = null): void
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

        // SCRUM-535: whether the member was anonymous in the session's therapy or group, as it is now -- the
        // organisation's reconciliation never names them on these lines if so, even if that changes later.
        $memberAnonymous = OrganizationReconciliationMemberLabel::isAnonymousIn($session->therapy() ?? $session->groupTherapy(), $client);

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
                'per_therapy_group_id' => $perTherapyGroup?->id,
                'net_amount' => $line['net'],
                'fee_amount' => $line['fee'],
                'platform_fee_waiver_id' => $line['platform_fee_waiver_id'],
                'waived_fee_amount' => $line['waived_fee_amount'],
                'currency' => $currency,
                'member_anonymous' => $memberAnonymous,
            ]);
        }
    }

    private function linesFor(Session $session, Therapy|GroupTherapy $therapy, Organization $organization, Collection $counsellors, array $seat, PlatformFeePolicy $fees, array $context): array
    {
        $termsFor = fn (Counsellor $counsellor) => $this->termsFor($counsellor, $organization, $context);

        // A therapy whose counsellor has no terms with this organisation isn't its to pay (warned by termsFor()).
        if ($therapy instanceof Therapy && $counsellors->filter($termsFor)->isEmpty()) {
            return [];
        }

        $built = ComputeOrganizationPlaceLinesAction::new()->execute($therapy, $session, $counsellors, $fees, $termsFor, $seat);

        if ($built['unpriced']) {
            Log::warning('Cannot record a retainer invoice line -- this group session has no price.', $context);
        }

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

    // SCRUM-596: of $userIds, the members a retainer has already been billed for $group -- a line for one of its sessions
    // (any organisation, marked per-therapy or from before that), except a FREE session's (never billable) and one
    // recorded while the member's billing config left group therapy out (FindOverBilledGroupInvoiceLinesAction::
    // includedGroupsAt -- the over-billing report lists those, and --fix removes them, so they never count as the bill).
    // SCRUM-600 (review): the member paid for $payable themselves, or holds access to it that a refund hasn't undone.
    private static function paidThemselves(User $client, Therapy|GroupTherapy|Session $payable): bool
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

    /** @return array<int, int> */
    private static function billedForGroup(GroupTherapy $group, array $userIds): array
    {
        if (! $userIds) {
            return [];
        }

        $lines = OrganizationInvoiceLine::query()
            ->whereIn('user_id', $userIds)
            ->where(fn ($query) => $query
                ->where('per_therapy_group_id', $group->id)
                ->orWhereIn('session_id', Session::withTrashed()
                    ->select('id')
                    ->where('for_type', GroupTherapy::class)
                    ->where('for_id', $group->id)
                    ->where(fn ($query) => $query->whereNull('payment_type')->orWhere('payment_type', '!=', TherapyPaymentTypeEnum::free->value))))
            ->get(['id', 'organization_invoice_id', 'user_id', 'created_at']);

        $includesGroups = FindOverBilledGroupInvoiceLinesAction::includedGroupsAt($lines);

        return $lines
            ->reject(fn (OrganizationInvoiceLine $line) => ($includesGroups[$line->id] ?? null) === false)
            ->pluck('user_id')
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values()
            ->all();
    }

    // A counsellor's current terms with this organisation, or null (warned once per organisation and counsellor:
    // every covered member of a group asks the same).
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
