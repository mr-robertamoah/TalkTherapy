<?php

namespace App\Actions\Transaction;

use App\Actions\Action;
use App\Actions\Organization\ComputeOrganizationPlaceLinesAction;
use App\Actions\Organization\GetActiveOrganizationCounsellorAction;
use App\Actions\Therapy\GetTherapyClientsAction;
use App\DTOs\TransactionDTO;
use App\Enums\OrganizationMemberStatusEnum;
use App\Enums\SessionStatusEnum;
use App\Enums\TransactionStatusEnum;
use App\Enums\TransactionStatusSourceEnum;
use App\Exceptions\TransactionException;
use App\Models\Counsellor;
use App\Models\GroupTherapy;
use App\Models\OrganizationMember;
use App\Models\OrganizationPaymentInstrument;
use App\Models\Session;
use App\Models\Therapy;
use App\Models\Transaction;
use App\Models\User;
use App\Services\Paystack\PaystackClient;
use App\Support\GroupPlaceCover;
use App\Support\OrganizationReconciliationMemberLabel;
use App\Support\SimulatedPayments;
use App\Support\TherapyPrice;
use Illuminate\Http\Client\HttpClientException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

// TT-7.3b-b/SCRUM-233: charges an organization the actual cost of a SINGLE Therapy/Session
// engagement (SCRUM-420: or one member's place in a group) -- computing the cost, charging the saved instrument, and
// recording a Transaction, all in one place, so TT-7.3b-c (pay-per-use collection) builds no
// independent implementation of that combination for its own per-session charges.
//
// Callers own their OWN eligibility gate (mirrors TransactionService::initiateCharge()'s own
// ensure-chain) before ever reaching this action -- this action only re-checks the hard
// preconditions that would otherwise crash uninformatively (an instrument to charge, compensation
// terms to compute against), not full business eligibility. Security-engineer review itemized the
// full checklist TT-7.3b-c/-e must each build before calling in (none of it is this action's job):
// payment_type=paid, per-alignment (Therapy-as-a-whole vs. per-Session), a supported currency, the
// member's actual org-membership/billing-mode relationship to the org being charged (mirrors
// EnsureOrganizationCanPayForModelAction's own checks for the existing checkout-redirect org-pay
// flow), AND duplicate-charge protection (RecordTransactionStatusAction's terminal-status guard
// only protects a Transaction row that already exists from regressing status, not from a second,
// independent call creating a second successful charge) -- mirrors EnsureCanInitiateChargeAction's
// role in the personal-pay flow.
//
// SCRUM-420: a GroupTherapy (or one of its sessions) is charged once per member -- each member's place. The lock,
// the "already paid" check and the "still being confirmed" check are the member's own for a group: one member's
// charge never blocks another's. SCRUM-595 (the product owner's decision, 2027-01-01): a place is charged at the
// group's LISTED price -- exactly what the member would pay -- and split among its active counsellors exactly as the
// member's own payment is (SplitGroupPlaceAmongCounsellorsAction). No counsellor's terms with the organisation come
// into it, so a counsellor who joins later is covered without any. A therapy keeps its counsellor's terms
// (ComputeOrganizationChargeBreakdownAction).
//
// SCRUM-566 (SCRUM-561 M4): a charge for something whose payments are simulated (SimulatedPayments::appliesTo -- the
// switch is on, or the therapy or group started while it was) goes to the simulated client: same breakdown, same
// records, flagged is_simulated, a reference with the simulated marker after REFERENCE_PREFIX (so the prefix searches
// still match), and no Paystack call. A real charge never uses a card registered while payments were simulated.
class ChargeOrganizationForModelAction extends Action
{
    // SCRUM-248: every org charge's reference starts with this (the reconcile sweep selects by it).
    public const REFERENCE_PREFIX = 'org_charge_';

    public function execute(TransactionDTO $dto): Transaction
    {
        if (is_null($dto->organization)) {
            throw new TransactionException('An organization is required to charge via the org-charge primitive.', 422);
        }

        // SCRUM-620 (SCRUM-593): the organisation pays for the member's own place only -- never one a guardian is paying for.
        if (! $dto->beneficiary()?->is($dto->user)) {
            throw new TransactionException('An organisation pays only for its member\'s own place.', 403);
        }

        $therapy = ResolveTransactionSubjectAction::new()->execute($dto->for);

        // SCRUM-595: a group place is shared by GroupTherapy::payableCounsellorsFor() -- the same counsellors as a member's
        // own payment (not one who joined after the session ended).
        $counsellors = $therapy instanceof GroupTherapy
            ? $therapy->payableCounsellorsFor($dto->for instanceof Session ? $dto->for : null)
            : collect([$therapy?->counsellor])->filter()->values();

        if ($counsellors->isEmpty()) {
            throw new TransactionException($therapy instanceof GroupTherapy
                ? __('payments.errors.group_no_counsellor')
                : 'This engagement has no assigned counsellor to bill via an organization.', 422);
        }

        // SCRUM-595: only a therapy's counsellor needs terms; a group's place is charged at its listed price.
        $terms = $therapy instanceof GroupTherapy ? collect() : $counsellors->mapWithKeys(fn (Counsellor $counsellor) => [
            $counsellor->id => GetActiveOrganizationCounsellorAction::new()->execute($counsellor, $dto->organization)?->latestCompensation,
        ]);

        if ($terms->containsStrict(null)) {
            throw new TransactionException('This counsellor has no active compensation terms with this organization.', 422);
        }

        $simulated = SimulatedPayments::appliesTo($dto->for);
        $instrument = $dto->organization->paymentInstrumentFor($simulated);

        if (! $instrument) {
            throw new TransactionException('This organization has no payment instrument on file.', 422);
        }

        // Security-engineer finding: unlike the checkout-redirect flow (a link only -- real money
        // moves on a further, separate action on Paystack's own hosted page), this action moves
        // real money synchronously, in-request. Without a lock, two near-simultaneous calls for
        // the SAME engagement (a double-click, a client retry-on-timeout) could both pass the
        // caller's own duplicate-charge check before either commits a Transaction, charging the
        // org's card twice. Keyed on the exact subject being charged, held for the full
        // charge-and-record sequence below, and re-checked (not just locked) since the caller's
        // own check ran before this lock was acquired.
        $isGroup = $therapy instanceof GroupTherapy;
        $lock = Cache::lock('charge-organization-for:'.$dto->for::class.':'.$dto->for->id.($isGroup ? ':'.$dto->beneficiary()->id : ''), 30);

        if (! $lock->get()) {
            throw new TransactionException('This is already being charged. Please wait a moment before trying again.', 429);
        }

        try {
            return $this->chargeAndRecord($dto, $therapy, $counsellors, $terms, $instrument, $simulated);
        } finally {
            $lock->release();
        }
    }

    private function chargeAndRecord(TransactionDTO $dto, Therapy|GroupTherapy $therapy, Collection $counsellors, Collection $terms, OrganizationPaymentInstrument $instrument, bool $simulated): Transaction
    {
        if ($this->transactionsOf($dto, $therapy)->where('status', TransactionStatusEnum::success->value)->exists()) {
            throw new TransactionException('This has already been paid for.', 422);
        }

        $this->ensureNoChargeIsStillBeingConfirmed($dto, $therapy);

        // SCRUM-420 (security review): a group session that didn't take place has nothing for the organisation to pay.
        if ($dto->for instanceof Session && $dto->for->status === SessionStatusEnum::failed->value) {
            throw new TransactionException('This session did not take place, so there is nothing for your organization to pay.', 422);
        }

        // SCRUM-605: the price is read, and the pending charge recorded, under the row lock a price change takes
        // (TherapyPrice::lockForPayment) -- a change can't land between the two: either it landed first and this charge is
        // worked out from the new price, or this pending charge is recorded first and locks the price
        // (TherapyPrice::lockingPayments). Nothing slow happens under the lock: the card is charged after it (below).
        [$transaction, $minorUnitsAmount, $currency, $reference] = DB::transaction(function () use ($dto, $therapy, $counsellors, $terms, $simulated) {
            TherapyPrice::lockForPayment($dto->for);

            // The price's payment type and per, as they stand under the lock, must still allow this charge.
            EnsureCanInitiateChargeAction::new()->ensurePaidAsPriced($dto);

            // SCRUM-595 (security re-check NEW-2): the group cover rule again, under the price's lock -- the price (or the
            // organisation's cap) may have changed since the gate asked (EnsureOrganizationCanPayForModelAction), and this
            // is the price the charge is worked out from.
            if ($therapy instanceof GroupTherapy) {
                $this->ensureIsMemberOfPlace($dto, $therapy);
                $this->ensureGroupPlaceStillCovered($dto, $therapy);
            }

            $payable = GetPayableAmountAction::new()->execute($dto->for);
            $currency = $payable['currency'];
            // TT-7.10a/SCRUM-467: the fee is decided as it stood at this moment -- the transaction's created_at, set to the
            // same instant below -- and stored in the breakdown; a fee-free period means nothing on top for the organisation.
            $at = now();
            $policy = ResolvePlatformFeePolicyAction::new()->execute($at);

            // SCRUM-595: ComputeOrganizationPlaceLinesAction -- the retainer invoice's line-building too. A group place at its
            // listed price split like the member's own payment; a therapy by its counsellor's terms (Decision 2, SCRUM-230:
            // the fee on the listed rate, so a FREE arrangement is the fee alone).
            $built = ComputeOrganizationPlaceLinesAction::new()->execute(
                $therapy,
                $dto->for,
                $counsellors,
                $policy,
                fn (Counsellor $counsellor) => $terms[$counsellor->id] ?? null,
            );

            // A charge that can't be worked out (no price, or a share) is refused rather than billing nothing or a part.
            if ($built['unpriced'] || $built['skipped'] || ! $built['lines']) {
                throw (new TransactionException('We could not work out this organization charge. Please contact support.', 422))->withContactSupport();
            }

            $lines = $built['lines'];

            $minorUnitsAmount = array_sum(array_column($lines, 'net')) + array_sum(array_column($lines, 'fee'));

            // SCRUM-243: the Transaction row is created BEFORE the real charge, not after -- a
            // caller-generated reference (mirrors SettleOrganizationInvoiceAction/
            // ProcessOrganizationInvoiceSettlementJob's own identical, already-proven precedent: it
            // already passes its own locally-generated reference to this same chargeAuthorization()
            // endpoint) means a failure creating this row now fails CLOSED -- no charge is ever
            // attempted -- instead of the previous ordering, where a failure creating the row AFTER a
            // successful Paystack charge (a DB outage, a constraint violation) would have silently
            // moved real money with no local record left to reconcile against.
            $reference = $simulated ? SimulatedPayments::identifier(self::REFERENCE_PREFIX) : self::REFERENCE_PREFIX.Str::uuid();

            $transaction = new Transaction([
                'for_type' => $dto->for::class,
                'for_id' => $dto->for->id,
                // SCRUM-619: the member whose place this is (payer_id defaults to the same person -- an organisation's
                // charge is made for its member, never by a guardian).
                'user_id' => $dto->beneficiary()->id,
                'organization_id' => $dto->organization->id,
                'reference' => $reference,
                'amount' => $minorUnitsAmount,
                'currency' => $currency,
                'status' => TransactionStatusEnum::pending->value,
                'is_simulated' => $simulated,
                // SCRUM-612: the price this charge was worked out from -- a success that comes back after it changed is
                // refunded to the organisation rather than accepted (RecordTransactionStatusAction).
                'price_snapshot' => TherapyPrice::snapshotOfPayable($payable),
                // SCRUM-535: whether the member was anonymous in what this pays for, as it is now -- the organisation's
                // reconciliation never names them on this row if so, even if that changes later.
                'member_anonymous' => OrganizationReconciliationMemberLabel::isAnonymousIn($therapy, $dto->beneficiary()),
                // SCRUM-420: what each counsellor is owed from this charge, as charged -- earnings are made from this.
                // TT-7.10a/SCRUM-467: and the waiver each line's fee was waived under (null: the fee was taken) with what
                // it waived. Rows from before waivers don't have these and read as none.
                'breakdown' => ['lines' => array_map(fn (array $line) => [
                    'counsellor_id' => $line['counsellor']->id,
                    'net_amount' => $line['net'],
                    'fee_amount' => $line['fee'],
                    'platform_fee_waiver_id' => $line['platform_fee_waiver_id'],
                    'waived_fee_amount' => $line['waived_fee_amount'],
                ], $lines)],
            ]);
            $transaction->created_at = $at;
            $transaction->save();

            $transaction->statusHistories()->create([
                'status' => TransactionStatusEnum::pending->value,
                'source' => TransactionStatusSourceEnum::orgCharge->value,
                'message' => $simulated ? 'Organization charge initiated (simulated: no card is charged).' : 'Organization charge initiated.',
            ]);

            return [$transaction, $minorUnitsAmount, $currency, $reference];
        });

        try {
            $response = PaystackClient::for($simulated)->chargeAuthorization([
                'authorization_code' => $instrument->authorization_code,
                'email' => $dto->user->email,
                'amount' => $minorUnitsAmount,
                'currency' => $currency,
                'reference' => $reference,
            ]);
        } catch (HttpClientException $exception) { // SCRUM-272: an error response or no response at all
            // Left pending, not marked failed -- a webhook still arrives for every charge
            // regardless of how it started (this action's own comment below), so an ambiguous
            // HTTP-level failure here (was the charge actually received before the connection
            // dropped?) can still resolve correctly once it does, mirroring this same method's
            // existing handling of an unrecognized Paystack response status a few lines down.
            // Marking this failed outright here risks RecordTransactionStatusAction's own
            // terminal-status guard permanently blocking a later, genuine success webhook.
            // SCRUM-248 (security review): not "try again" -- the charge may have gone through; it is
            // confirmed automatically, and a retry meanwhile is refused (ensureNoChargeIsStillBeingConfirmed).
            throw new TransactionException('We could not confirm the charge with the payment provider. It will be checked automatically.', 502, $exception);
        }

        // Unlike the checkout-redirect flow, chargeAuthorization() already returns a definitive
        // status in this same response -- a webhook may still arrive afterward too (Paystack fires
        // one for every charge regardless of how it started), but RecordTransactionStatusAction's
        // own terminal-status guard makes that a safe, idempotent no-op replay.
        // SCRUM-244: 'abandoned' counts as failed here (no human present on a server-to-server
        // charge); RecordPaystackChargeOutcomeAction logs it distinctly.
        return RecordPaystackChargeOutcomeAction::new()->execute(
            $transaction,
            $response['data'] ?? [],
            TransactionStatusSourceEnum::orgCharge->value,
            abandonedIsFailure: true
        );
    }

    // SCRUM-248/272 (security review): a charge that timed out may still have gone through. Charging
    // again with a new reference could take the money twice, so an earlier charge still pending for
    // the same thing is settled first: while it is younger than the reconcile grace period Paystack
    // may simply not have it yet, so this refuses; once older, Paystack is asked, and only a definite
    // failure lets a new charge go ahead.
    private function ensureNoChargeIsStillBeingConfirmed(TransactionDTO $dto, Therapy|GroupTherapy $therapy): void
    {
        $pending = $this->transactionsOf($dto, $therapy)
            ->where('status', TransactionStatusEnum::pending->value)
            ->where('reference', 'like', self::REFERENCE_PREFIX.'%')
            ->get();

        // SCRUM-420 (security review): a checkout on the member's own card may still be completed, and the place would be
        // paid twice. SCRUM-595 (security review): for as long as that checkout holds the price (SCRUM-612's hold,
        // TherapyPrice::lockingPayments -- an hour from the member's first attempt), not only its first 30 minutes. One
        // still paid after that is refused as ALREADY_PAID and refunded (RecordTransactionStatusAction).
        $personalCheckoutInProgress = TherapyPrice::lockingPayments(Transaction::query()
            ->where('for_type', $dto->for::class)
            ->where('for_id', $dto->for->id)
            ->where('user_id', $dto->beneficiary()->id)
            ->whereNull('organization_id')
            ->where('status', TransactionStatusEnum::pending->value))
            ->exists();

        if ($personalCheckoutInProgress) {
            throw new TransactionException('A payment you started for this is still open. Finish or leave it, then try again later.', 409);
        }

        foreach ($pending as $transaction) {
            $stillConfirming = new TransactionException('A previous charge for this is still being confirmed. It is checked automatically; please try again later.', 409);

            if ($transaction->created_at->gt(now()->subMinutes(config('organization.stale_charge_reconcile_after_minutes')))) {
                throw $stillConfirming;
            }

            try {
                $resolved = ResolveTransactionWithPaystackAction::new()->execute($transaction, TransactionStatusSourceEnum::reconcile->value, serverCharge: true);
            } catch (HttpClientException $exception) {
                throw $stillConfirming;
            }

            if ($resolved->status === TransactionStatusEnum::success->value) {
                throw new TransactionException('This has already been paid for.', 422);
            }

            // SCRUM-612: one refused because the price changed since is being refunded -- a new charge (at the new price)
            // may go ahead, as after a failure.
            if (! in_array($resolved->status, [TransactionStatusEnum::failed->value, TransactionStatusEnum::priceChanged->value, TransactionStatusEnum::alreadyPaid->value], true)) {
                throw $stillConfirming;
            }
        }
    }

    // SCRUM-420: a group has a payer per member, so "already paid" and "still being confirmed" are the member's own
    // (EnsureCanInitiateChargeAction's rule); a therapy has one payer, so any charge for it counts.
    private function transactionsOf(TransactionDTO $dto, Therapy|GroupTherapy $therapy)
    {
        return $dto->for->transactions()
            ->when($therapy instanceof GroupTherapy, fn ($query) => $query->where('user_id', $dto->beneficiary()->id));
    }

    // A group place is paid only for one of its members: for a session, those who had joined before it ended (the
    // retainer's rule) -- someone who joined later can't have their organisation pay for it. The caller's gate already
    // checked membership; a counsellor never pays into a group.
    private function ensureIsMemberOfPlace(TransactionDTO $dto, GroupTherapy $group): void
    {
        $member = $dto->beneficiary();
        $clients = GetTherapyClientsAction::new()->execute($group, $dto->for instanceof Session ? $dto->for->end_time : null);

        if (! $member || ! $clients->contains(fn (User $client) => $client->is($member))) {
            throw new TransactionException('You are not authorised to pay for this through this organisation.', 403);
        }
    }

    // SCRUM-595: refuses, with the member's own reason, a group place GroupPlaceCover no longer lets the organisation pay
    // for -- read from the member's current billing config with this organisation, at the session's price when there is one.
    private function ensureGroupPlaceStillCovered(TransactionDTO $dto, GroupTherapy $group): void
    {
        $member = $dto->beneficiary();
        $config = OrganizationMember::query()
            ->where('organization_id', $dto->organization->id)
            ->where('user_id', $member?->id)
            ->where('status', OrganizationMemberStatusEnum::active->value)
            ->first()
            ?->currentBillingConfig();

        $reason = $member ? GroupPlaceCover::refusal($group, $member, $config, $dto->for instanceof Session ? $dto->for : null) : 'not_accepted';

        if ($reason !== null) {
            throw new TransactionException(EnsureOrganizationCanPayForModelAction::groupRefusalMessage($reason), 422);
        }
    }
}
