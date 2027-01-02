<?php

namespace App\Actions\Transaction;

use App\Actions\Action;
use App\Actions\Organization\GetRetainerCoveringOrganizationAction;
use App\DTOs\TransactionDTO;
use App\Enums\TherapyPaymentTypeEnum;
use App\Enums\TherapyPerPaymentEnum;
use App\Enums\TransactionStatusEnum;
use App\Exceptions\TransactionException;
use App\Models\GroupTherapy;
use App\Models\OrganizationInvoiceLine;
use App\Models\Session;
use App\Models\Therapy;
use App\Models\Transaction;
use App\Support\TherapyPrice;
use Illuminate\Support\Collection;

class EnsureCanInitiateChargeAction extends Action
{
    /** @var array<int, Collection<int, Transaction>> */
    private array $selfCausedByPayer = [];

    public function execute(TransactionDTO $dto)
    {
        // Who is allowed to pay is EnsureCanPayForModelAction's job, which runs before this --
        // by the time this runs, $dto->user is already known to be a legitimate payer for
        // $dto->for. This action is only about whether the item itself is payable right now.
        $payable = GetPayableAmountAction::new()->execute($dto->for);

        if ($payable['paymentType'] !== TherapyPaymentTypeEnum::paid->value) {
            throw new TransactionException('There is nothing to pay for here.', 422);
        }

        if (is_null($payable['amount']) || is_null($payable['currency'])) {
            throw new TransactionException('This does not have a valid price set yet.', 422);
        }

        // SCRUM-153 (TT-7.2a): defense-in-depth -- request-level validation already restricts
        // currency to config('currencies.supported') at Therapy/GroupTherapy creation/update
        // time, but this re-checks the value actually stored on payment_data before it ever
        // reaches Paystack, in case it was set through some other path (a legacy row, a direct
        // write, a future bypass of the request classes). config('currencies.supported') is
        // already normalized to uppercase, so only the stored value needs normalizing here.
        if (! in_array(strtoupper($payable['currency']), config('currencies.supported'))) {
            throw new TransactionException('This currency is not currently supported.', 422);
        }

        $this->ensureChargedAsPriced($dto, $payable);

        // SCRUM-594/595 (the product owner's decision, 2027-01-01): a group place can't be paid for -- by the member or an
        // organisation -- while no counsellor would share the payment (GroupTherapy::payableCounsellorsFor), so every unit
        // of it always belongs to someone.
        $group = ResolveTransactionSubjectAction::new()->execute($dto->for);

        if ($group instanceof GroupTherapy && $group->payableCounsellorsFor($dto->for instanceof Session ? $dto->for : null)->isEmpty()) {
            throw new TransactionException(__('payments.errors.group_no_counsellor'), 422);
        }

        // SCRUM-257: a GroupTherapy (or one of its own Sessions, for a PER_SESSION setup) has
        // multiple legitimate payers -- one member's successful payment must never permanently
        // block every OTHER member from ever paying against the same GroupTherapy. Scoped to the
        // place's client (the beneficiary -- SCRUM-619) specifically in that case. An individual Therapy/Session keeps its
        // existing model-scoped "one successful transaction, period" behavior unchanged, since
        // there is exactly one legitimate payer there.
        $isGroupTherapyPayable = $dto->for instanceof GroupTherapy
            || ($dto->for instanceof Session && $dto->for->for_type === GroupTherapy::class);

        $alreadyPaidQuery = $dto->for->transactions()->where('status', TransactionStatusEnum::success->value);

        if ($isGroupTherapyPayable) {
            $alreadyPaidQuery->where('user_id', $dto->beneficiary()->id);
        }

        if ($alreadyPaidQuery->exists()) {
            throw new TransactionException('This has already been paid for.', 422);
        }

        // SCRUM-616 (review): never charge for a place an organisation's retainer has already been billed for (a session
        // held before the client turned the cover down; a group session billed under the rule before SCRUM-616), nor for a
        // session of a declined therapy that started before the choice -- it is still the organisation's.
        $member = $dto->beneficiary();
        $subject = ResolveTransactionSubjectAction::new()->execute($dto->for);

        if (OrganizationInvoiceLine::billedFor($member->id, $dto->for)
            || ($dto->for instanceof Session && $subject instanceof Therapy
                && GetRetainerCoveringOrganizationAction::coveredDespiteDecline($subject, $dto->for)
                && GetRetainerCoveringOrganizationAction::new()->execute($subject, $member, $dto->for))) {
            // SCRUM-620: worded for a guardian when they are paying for their ward's place.
            throw new TransactionException(__($this->forWard($dto) ? 'payments.errors.ward_already_billed_to_organisation' : 'payments.errors.already_billed_to_organisation'), 422);
        }

        // SCRUM-612 (security review M2): a creator who is also the payer could otherwise start a payment, change the price
        // and collect a refund again and again, the platform paying the provider's fees each time -- see
        // ensureUnderPriceChangeRefundCaps().
        $this->ensureUnderPriceChangeRefundCaps($dto);

        // SCRUM-600 (review): a member's own checkout waits while a charge to their organisation's card for the same thing is
        // still PENDING (its outcome isn't known yet -- ReconcileStalePendingOrganizationChargesAction or the webhook settles
        // it), so the two can't both succeed. Matters most when organisations have just been switched off. Only for as
        // long as the reconciliation has before it raises the charge for manual follow-up
        // (organization.stale_charge_alert_after_hours): a charge Paystack never answers for doesn't block them for good.
        if (is_null($dto->organizationId) && $dto->for->transactions()
            ->where('status', TransactionStatusEnum::pending->value)
            ->where('user_id', $dto->beneficiary()->id)
            ->where('reference', 'like', ChargeOrganizationForModelAction::REFERENCE_PREFIX.'%')
            ->where('created_at', '>', now()->subHours((int) config('organization.stale_charge_alert_after_hours')))
            ->exists()) {
            throw new TransactionException(__($this->forWard($dto) ? 'payments.errors.ward_organisation_charge_pending' : 'payments.errors.organisation_charge_pending'), 409);
        }
    }

    // SCRUM-620: a guardian paying for their ward's place (the beneficiary isn't the payer).
    private function forWard(TransactionDTO $dto): bool
    {
        return ! $dto->beneficiary()->is($dto->user);
    }

    // SCRUM-612 (security review): the caps on automatic price-change refunds in 24 hours -- per thing paid for
    // (payments.price_change_refunds_per_day) and across everything (payments.price_change_refunds_per_day_total).
    // Only refunds the payer could have caused count: their own card payments (not an organisation's charge) for
    // something whose price they may change themselves (TherapyPrice::mayEdit -- its creator, or an administrator
    // overseeing it). A member refunded because someone else changed the price is never held back by it. Counted from
    // when each was refused (its PRICE_CHANGED status-history row). SCRUM-619: keyed on who paid (payer_id), whoever the
    // place was for -- the payer is the one who can cause the refund.
    private function ensureUnderPriceChangeRefundCaps(TransactionDTO $dto): void
    {
        // SCRUM-622: kept per payer on this instance -- only GetWardPayablesAction reuses one instance (across the cards it
        // checks in one request); a payment itself makes a new one, so it always reads afresh.
        $selfCaused = $this->selfCausedByPayer[$dto->user->id] ??= Transaction::query()
            ->with('for')
            ->paidBy($dto->user)
            ->whereNull('organization_id')
            ->where('status', TransactionStatusEnum::priceChanged->value)
            ->whereHas('statusHistories', fn ($query) => $query
                ->where('status', TransactionStatusEnum::priceChanged->value)
                ->where('created_at', '>', now()->subDay()))
            ->get()
            ->filter(function (Transaction $transaction) use ($dto) {
                $owner = ResolveTransactionSubjectAction::new()->forTransaction($transaction);

                return $owner && TherapyPrice::mayEdit($dto->user, $owner);
            });

        $forThis = $selfCaused->filter(fn (Transaction $transaction) => $transaction->for_type === $dto->for::class
            && (int) $transaction->for_id === (int) $dto->for->getKey());

        if ($forThis->count() >= (int) config('payments.price_change_refunds_per_day')
            || $selfCaused->count() >= (int) config('payments.price_change_refunds_per_day_total')) {
            throw new TransactionException(__('payments.errors.price_changed_too_often'), 429);
        }
    }

    // SCRUM-605: that $dto->for is still paid, and charged the way its per says, at its price as it stands --
    // ChargeOrganizationForModelAction asks it again under the price's row lock (TherapyPrice::lockForPayment), where a
    // change to the payment type or per can no longer land.
    public function ensurePaidAsPriced(TransactionDTO $dto): void
    {
        $payable = GetPayableAmountAction::new()->execute($dto->for);

        if ($payable['paymentType'] !== TherapyPaymentTypeEnum::paid->value) {
            throw new TransactionException('There is nothing to pay for here.', 422);
        }

        $this->ensureChargedAsPriced($dto, $payable);
    }

    private function ensureChargedAsPriced(TransactionDTO $dto, array $payable): void
    {
        // A PER_THERAPY setup is charged once, for the Therapy/GroupTherapy itself -- never for
        // one of its individual Sessions, which would double the charge. A PER_SESSION setup is
        // the other way round: each Session is its own charge, the Therapy/GroupTherapy itself
        // is never charged directly. See EnsureTherapyDataIsValidAction for where `per` itself
        // is validated at creation time; this only enforces that the charge target matches it.
        $isSessionFor = $dto->for instanceof Session;

        if ($payable['per'] === TherapyPerPaymentEnum::therapy->value && $isSessionFor) {
            throw new TransactionException('This therapy is paid for as a whole, not per session.', 422);
        }

        if ($payable['per'] === TherapyPerPaymentEnum::session->value && ! $isSessionFor) {
            throw new TransactionException('This therapy is paid for per session, not as a whole.', 422);
        }
    }
}
