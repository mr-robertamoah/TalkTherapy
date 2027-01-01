<?php

namespace App\Actions\Transaction;

use App\Actions\Action;
use App\Actions\Organization\ComputeCounsellorCompensationShareAction;
use App\Actions\Organization\ComputeOrganizationRevenueShareAction;
use App\Actions\Organization\GetActiveOrganizationCounsellorAction;
use App\Actions\Organization\ResolveCounsellorRevenueShareTermsAction;
use App\Enums\CounsellorEarningShareBasisEnum;
use App\Enums\CounsellorEarningStatusEnum;
use App\Enums\CounsellorEarningStatusSourceEnum;
use App\Enums\OrganizationEarningStatusEnum;
use App\Enums\OrganizationEarningStatusSourceEnum;
use App\Models\Counsellor;
use App\Models\CounsellorEarning;
use App\Models\GroupTherapy;
use App\Models\Organization;
use App\Models\OrganizationInvoice;
use App\Models\PlatformFeeWaiver;
use App\Models\Therapy;
use App\Models\Transaction;
use App\Support\OrganizationsFeature;
use App\Support\PlatformFeePolicy;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;

// TT-7.6b/SCRUM-226: called from RecordTransactionStatusAction, the existing single choke point
// for a transaction actually becoming SUCCESS -- so this only ever runs once per transaction in
// practice (that action's own terminal-status guard prevents a second success transition). The
// lockForUpdate()+earnings()->exists() check below is a defensive backstop against a theoretical
// webhook/verify race reaching RecordTransactionStatusAction near-simultaneously, not this
// ticket's job to fully close (that race, if real, predates and is outside TT-7.6b's scope).
class GenerateCounsellorEarningsAction extends Action
{
    // TT-7.3b-a/SCRUM-231 (security-engineer finding): an org-payment-instrument-registration
    // charge's subject IS an Organization (a different concept from organization_id below, which
    // means "an org financed this Therapy/Session/GroupTherapy payment") -- this was already an
    // accidental no-op (neither instanceof check below ever matched), but an explicit guard makes
    // that intentional rather than incidental, so a future change to the $for-resolution logic
    // below can't silently start generating bogus earnings off one.
    public function execute(Transaction $transaction): void
    {
        if ($transaction->for instanceof Organization) {
            return;
        }

        DB::transaction(function () use ($transaction) {
            $transaction = Transaction::query()->whereKey($transaction->id)->lockForUpdate()->first();

            if (! $transaction) {
                return;
            }

            // TT-7.3b-e/SCRUM-236: checked BEFORE ResolveTransactionSubjectAction below, whose own
            // parameter type (Therapy|GroupTherapy|Session|null) has no OrganizationInvoice case --
            // passing one through would be a hard TypeError, not a graceful fallthrough. This
            // branch also skips the generic `$transaction->earnings()->exists()` idempotency guard
            // every other branch relies on: ONE settlement transaction fans out into MANY earnings
            // (one per line, potentially several per counsellor), so "any earning already exists
            // for this transaction" would wrongly block every later line -- generateForSettledInvoice
            // has its own, per-line idempotency guard instead (organization_invoice_line_id).
            if ($transaction->for instanceof OrganizationInvoice) {
                $this->generateForSettledInvoice($transaction, $transaction->for);

                return;
            }

            if ($transaction->earnings()->exists()) {
                return;
            }

            // SCRUM-420: an organisation card charge records its split between counsellors when it's made -- each
            // earning is that, not recomputed now (a group's counsellors or terms may have changed since).
            if ($transaction->organization_id !== null && $transaction->breakdown) {
                $this->generateFromBreakdown($transaction);

                return;
            }

            $for = ResolveTransactionSubjectAction::new()->execute($transaction->for);

            if ($for instanceof Therapy) {
                // TT-7.3b-d/SCRUM-235: this used to be a blanket no-op for every org-financed
                // transaction ($transaction->organization_id !== null) -- fully fixed now for the
                // individual-Therapy/Session case. Only an org charge made before SCRUM-420 has no
                // breakdown and is recomputed here.
                if ($transaction->organization_id !== null) {
                    $this->generateForOrgFinancedIndividual($transaction, $for);
                } else {
                    $this->generateForIndividual($transaction, $for);
                }

                return;
            }

            if ($for instanceof GroupTherapy) {
                // An org-financed group payment without a breakdown is the old "my organisation pays"
                // attribution: the member's own card was charged at the listed price with organization_id
                // set as a label only. The organisation-share formula doesn't apply to it, so a no-op. That
                // path is gone (SCRUM-420); this branch stays for the rows it left behind.
                if ($transaction->organization_id !== null) {
                    return;
                }

                $this->generateForGroup($transaction, $for);
            }
        });
    }

    // SCRUM-420: one earning per counsellor line of an organisation card charge, as charged. Its gross is that line's
    // net plus its fee, so the earnings add up to the transaction's amount -- they do by construction; if not, it's
    // logged: an amount over the breakdown goes to the first written line's fee (one whose fee wasn't waived), and a breakdown over the amount pays out
    // nothing (never more than was collected) until it's reconciled by hand. A counsellor deleted since is still paid
    // (soft-deleted); one that's gone entirely is skipped and logged.
    private function generateFromBreakdown(Transaction $transaction): void
    {
        $lines = collect($transaction->breakdown['lines'] ?? [])->values();
        $difference = $transaction->amount - $lines->sum('net_amount') - $lines->sum('fee_amount');

        if ($difference !== 0) {
            Log::warning('Org-financed counsellor earning: the recorded breakdown does not add up to the amount charged. Flagging for manual reconciliation.', [
                'transaction_id' => $transaction->id,
                'transaction_amount' => $transaction->amount,
                'difference' => $difference,
            ]);

            if ($difference < 0) {
                return;
            }
        }

        $counsellors = Counsellor::withTrashed()->whereIn('id', $lines->pluck('counsellor_id'))->get()->keyBy('id');

        $written = $lines->filter(function (array $line) use ($counsellors, $transaction) {
            if ($counsellors->has($line['counsellor_id'])) {
                return true;
            }

            Log::warning('Cannot generate an org-financed counsellor earning -- the counsellor no longer exists.', [
                'transaction_id' => $transaction->id,
                'counsellor_id' => $line['counsellor_id'],
            ]);

            return false;
        })->values();

        // Any surplus is a fee taken, so it goes on the first line written whose fee wasn't waived; if every line's
        // was, on the first, which then records no waiver (a fee and a waiver never sit on one earning).
        $surplusAt = $written->search(fn (array $line) => ($line['platform_fee_waiver_id'] ?? null) === null);
        $surplusAt = $surplusAt === false ? 0 : $surplusAt;
        $waivers = $this->existingWaiverIds($written->pluck('platform_fee_waiver_id'));

        foreach ($written as $index => $line) {
            $net = (int) $line['net_amount'];
            $fee = (int) $line['fee_amount'];
            // TT-7.10a/SCRUM-467: the fee as decided when the charge was made, never decided again here.
            $waiver = $this->storedWaiver($transaction, $line['platform_fee_waiver_id'] ?? null, (int) ($line['waived_fee_amount'] ?? 0), $waivers);

            if ($index === $surplusAt && $difference > 0) {
                $fee += $difference;
                $waiver['waiverId'] = null;
            }

            $this->createEarning($transaction, $counsellors->get($line['counsellor_id']), $net + $fee, $fee, $net, waiver: $waiver);
        }
    }

    // TT-7.10a/SCRUM-467 (security review): which of these waiver ids still exist -- one query for all of them.
    private function existingWaiverIds(Collection $ids): Collection
    {
        $ids = $ids->filter()->unique()->values();

        return $ids->isEmpty() ? collect() : PlatformFeeWaiver::query()->whereIn('id', $ids)->pluck('id');
    }

    // A stored waiver decision as written onto an earning. A waiver that no longer exists isn't referenced (the
    // foreign key would roll back a successful payment's status with it); the fee and the amount waived stand.
    private function storedWaiver(Transaction $transaction, ?int $waiverId, int $waived, Collection $existing): array
    {
        if ($waiverId !== null && ! $existing->contains($waiverId)) {
            Log::warning('Counsellor earning: the platform fee waiver recorded for this fee no longer exists -- recording the earning without it.', [
                'transaction_id' => $transaction->id,
                'platform_fee_waiver_id' => $waiverId,
            ]);

            $waiverId = null;
        }

        return ['waiverId' => $waiverId, 'waived' => $waived];
    }

    // TT-7.10a/SCRUM-467: a personal payment's fee is decided as it stood when checkout started. Paid more than the
    // grace period later (security review), it keeps a waiver only if that same waiver is still in force now -- so a
    // checkout opened during a fee-free period and paid long after it ended doesn't skip the fee. Now is when the
    // success is being recorded (this runs as the transaction becomes successful).
    private function personalPaymentPolicy(Transaction $transaction): PlatformFeePolicy
    {
        $policy = ResolvePlatformFeePolicyAction::new()->execute($transaction->created_at);

        if (now()->lessThanOrEqualTo($transaction->created_at->copy()->addMinutes(config('payments.fee_waiver_checkout_grace_minutes')))) {
            return $policy;
        }

        return $policy->keepingOnlyWaiversStillIn(ResolvePlatformFeePolicyAction::new()->execute(now()));
    }

    private function generateForIndividual(Transaction $transaction, Therapy $therapy): void
    {
        if (! $therapy->counsellor) {
            Log::warning('Cannot generate counsellor earnings -- therapy has no assigned counsellor.', [
                'transaction_id' => $transaction->id,
                'therapy_id' => $therapy->id,
            ]);

            return;
        }

        // TT-7.10a/SCRUM-467: the fee as it stood when checkout started -- a payment begun before a fee-free period
        // pays the fee even if it succeeds during one.
        $fee = $this->personalPaymentPolicy($transaction)->feeFor($transaction->amount, $therapy->counsellor);

        $this->createEarning($transaction, $therapy->counsellor, $transaction->amount, $fee['fee'], $transaction->amount - $fee['fee'], waiver: $fee, personalPayment: true);
    }

    // TT-7.3b-d/SCRUM-235: the collection side (TT-7.3b-b/-c) already computed and charged the
    // org `transaction->amount` = the counsellor's compensation-driven share + the platform fee
    // (Decision 2, SCRUM-230 review) -- never a gross client price to deduct a fee FROM the way
    // the personal-pay formula above does. This re-derives ONLY the counsellor's share (net_amount)
    // via the same shared compensation primitives TT-7.3b-b itself uses, then takes fee_amount as
    // the REMAINDER of transaction->amount, not an independently recomputed figure -- this is what
    // mechanically guarantees this ticket's own regression invariant
    // (earning.net_amount + earning.fee_amount == transaction.amount) holds by construction, even
    // if platform_fee_percentage or the counsellor's compensation terms were to drift between
    // charge-time and this (near-immediate, same-request) earnings-generation call.
    private function generateForOrgFinancedIndividual(Transaction $transaction, Therapy $therapy): void
    {
        if (! $therapy->counsellor) {
            Log::warning('Cannot generate an org-financed counsellor earning -- therapy has no assigned counsellor.', [
                'transaction_id' => $transaction->id,
                'therapy_id' => $therapy->id,
            ]);

            return;
        }

        $affiliation = GetActiveOrganizationCounsellorAction::new()->execute($therapy->counsellor, $transaction->organization);

        if (! $affiliation || ! $affiliation->latestCompensation) {
            Log::warning('Cannot generate an org-financed counsellor earning -- no active compensation terms with this organization.', [
                'transaction_id' => $transaction->id,
                'therapy_id' => $therapy->id,
                'organization_id' => $transaction->organization_id,
            ]);

            return;
        }

        $counsellorListedAmount = ResolveCounsellorListedAmountAction::new()->execute($transaction->for);

        // Security-engineer finding: ComputeCounsellorCompensationShareAction throws for a
        // COUNSELLOR_RATE-basis compensation with no listed amount available -- unlike this
        // method's other two guard clauses, that's not this method's own precondition to
        // pre-check (the basis is a property of $affiliation->latestCompensation this method
        // doesn't otherwise inspect), so it's caught here instead of propagating. Uncaught, it
        // would roll back RecordTransactionStatusAction's whole DB::transaction() (including the
        // status update itself, by that action's own design) via the outer webhook/verify-callback
        // caller, permanently stranding an already-successfully-charged transaction as pending --
        // Paystack retrying the identical webhook would just hit the same exception again.
        try {
            $netAmount = ComputeCounsellorCompensationShareAction::new()->execute($affiliation->latestCompensation, $counsellorListedAmount);
        } catch (InvalidArgumentException $exception) {
            Log::warning('Cannot generate an org-financed counsellor earning -- unable to compute the compensation-driven share.', [
                'transaction_id' => $transaction->id,
                'therapy_id' => $therapy->id,
                'organization_id' => $transaction->organization_id,
                'exception' => $exception->getMessage(),
            ]);

            return;
        }

        // Security-engineer finding: this remainder-based fee_amount mechanically satisfies the
        // regression invariant against whatever transaction->amount actually is, but says nothing
        // about whether $netAmount still matches what was ACTUALLY charged for at TT-7.3b-b's
        // charge time -- compensation terms (or platform_fee_percentage) could in principle change
        // in the window between that charge and this near-immediate earnings-generation call. A
        // drift silently reclassifies the difference as platform fee revenue with no other trace,
        // so it's surfaced here as a warning (not corrected -- there is no persisted charge-time
        // split to correct AGAINST) purely for finance/ops visibility, comparing against what the
        // SAME fee computation would independently yield off today's listed amount.
        // TT-7.10a/SCRUM-467: the fee as it stood when the charge was made, so a charge made in a fee-free period (no fee)
        // isn't flagged as drift.
        $expected = $counsellorListedAmount !== null
            ? ResolvePlatformFeePolicyAction::new()->execute($transaction->created_at)->feeFor($counsellorListedAmount, $therapy->counsellor)
            : null;
        $expectedFeeAmount = $expected['fee'] ?? null;

        if ($expectedFeeAmount !== null && $transaction->amount - $netAmount !== $expectedFeeAmount) {
            Log::warning('Org-financed counsellor earning: recomputed compensation share does not match the amount implied by the original charge -- compensation terms or the platform fee may have changed since. Flagging for manual reconciliation.', [
                'transaction_id' => $transaction->id,
                'therapy_id' => $therapy->id,
                'organization_id' => $transaction->organization_id,
                'recomputed_net_amount' => $netAmount,
                'expected_fee_amount' => $expectedFeeAmount,
                'transaction_amount' => $transaction->amount,
            ]);
        }

        // Defensive clamp, not expected in practice (see the method-level comment on the
        // drift assumption): a negative fee_amount would mean the counsellor's recomputed share
        // now exceeds what the org was actually charged -- never silently pay out more than the
        // transaction actually collected.
        $netAmount = max(0, min($netAmount, $transaction->amount));
        $feeAmount = $transaction->amount - $netAmount;

        // A waiver is recorded only when the fee taken is the waived one (none) -- a drifted remainder is a fee taken.
        $this->createEarning($transaction, $therapy->counsellor, $transaction->amount, $feeAmount, $netAmount, waiver: $feeAmount === 0 ? $expected : null);
    }

    private function generateForGroup(Transaction $transaction, GroupTherapy $groupTherapy): void
    {
        $counsellors = $groupTherapy->activeCounsellors()->values();

        if ($counsellors->isEmpty()) {
            Log::warning('Cannot generate counsellor earnings -- group therapy has no active counsellors.', [
                'transaction_id' => $transaction->id,
                'group_therapy_id' => $groupTherapy->id,
            ]);

            return;
        }

        $shareEqually = (bool) data_get($groupTherapy->payment_data, 'shareEqually');

        // "What percentage will you give to the participating counsellors?" (GroupTherapyFormModal.vue)
        // -- the % of the total transaction allocated to the counsellor pool AS A WHOLE, not to
        // any one named counsellor (this codebase has never modeled a per-counsellor split within
        // that pool, only equal-vs-percentage-of-the-whole -- see this file's counterpart entry in
        // documentation/decision-log.md for the full reasoning). Defaults to the full amount if
        // payment_data is missing this (shouldn't happen for a paid group therapy per
        // EnsureTherapyDataIsValidAction's own validation, but a successful payment must never
        // end up with nobody entitled to any of it).
        $poolPercentage = $shareEqually ? 100 : (int) (data_get($groupTherapy->payment_data, 'sharePercentage') ?: 100);
        // Defensive clamp (security review): EnsureTherapyDataIsValidAction is the only current
        // writer of payment_data and already bounds this to 40-100/70-100, but this action
        // handles real money and must not silently over/under-allocate a transaction if that
        // invariant is ever bypassed by a future write path (an admin tool, a migration, tinker).
        $poolPercentage = max(0, min(100, $poolPercentage));

        $poolAmount = intdiv($transaction->amount * $poolPercentage, 100);

        $count = $counsellors->count();
        $baseShare = intdiv($poolAmount, $count);
        // Pesewas/cents left over from an uneven division are never simply dropped -- assigned to
        // the first counsellor rather than lost.
        $remainder = $poolAmount - ($baseShare * $count);

        $shareBasis = $shareEqually
            ? CounsellorEarningShareBasisEnum::equal->value
            : CounsellorEarningShareBasisEnum::percentage->value;

        // TT-7.10a/SCRUM-467: the fee as it stood when checkout started, looked up once for every counsellor.
        $fees = $this->personalPaymentPolicy($transaction);

        foreach ($counsellors as $index => $counsellor) {
            $gross = $baseShare + ($index === 0 ? $remainder : 0);
            $fee = $fees->feeFor($gross, $counsellor);

            $this->createEarning(
                $transaction,
                $counsellor,
                $gross,
                $fee['fee'],
                $gross - $fee['fee'],
                $shareBasis,
                $shareEqually ? null : $poolPercentage,
                waiver: $fee,
                // SCRUM-542: each counsellor's earning is split by that counsellor's own revenue-share terms.
                personalPayment: true
            );
        }
    }

    // TT-7.3b-e/SCRUM-236: iterates every line of a settled retainer invoice, creating ONE
    // CounsellorEarning per line using that line's ALREADY-COMPUTED net_amount/fee_amount
    // directly -- no recomputation, unlike generateForOrgFinancedIndividual above, because these
    // figures were locked in at session-held time (RecordOrganizationInvoiceLineForSessionAction),
    // so the drift concern that method's own comment describes structurally cannot occur here.
    private function generateForSettledInvoice(Transaction $transaction, OrganizationInvoice $invoice): void
    {
        $waivers = $this->existingWaiverIds($invoice->lines->pluck('platform_fee_waiver_id'));

        foreach ($invoice->lines as $line) {
            if (! $line->counsellor) {
                Log::warning('Cannot generate a retainer counsellor earning -- invoice line has no assigned counsellor.', [
                    'transaction_id' => $transaction->id,
                    'organization_invoice_line_id' => $line->id,
                ]);

                continue;
            }

            // Per-line idempotency guard, not the transaction-level earnings()->exists() check
            // every other branch uses (skipped above) -- ONE settlement transaction fans out into
            // MANY lines, so "at least one earning already exists for this transaction" would
            // wrongly block every other line from ever being generated.
            if (CounsellorEarning::query()->where('organization_invoice_line_id', $line->id)->exists()) {
                continue;
            }

            // Architect finding (blocking): gross_amount here is THIS LINE's own total, never
            // $transaction->amount -- that column is the SUM across every line/every counsellor
            // for the whole settled period, not any one counsellor's gross.
            $this->createEarning(
                $transaction,
                $line->counsellor,
                $line->fee_amount + $line->net_amount,
                $line->fee_amount,
                $line->net_amount,
                organizationInvoiceLineId: $line->id,
                // TT-7.10a/SCRUM-467: as decided when the line was recorded, never decided again at settlement.
                waiver: $this->storedWaiver($transaction, $line->platform_fee_waiver_id, $line->waived_fee_amount, $waivers)
            );
        }
    }

    private function createEarning(
        Transaction $transaction,
        Counsellor $counsellor,
        int $grossAmount,
        int $feeAmount,
        int $netAmount,
        ?string $shareBasis = null,
        ?int $sharePercentage = null,
        ?int $organizationInvoiceLineId = null,
        // TT-7.10a/SCRUM-467: the fee-free period the fee was waived under and what it waived (PlatformFeePolicy::feeFor()'s
        // shape), or null when none applied.
        ?array $waiver = null,
        // SCRUM-542 (P8-2): a client's own payment (Therapy, Session or GroupTherapy, no organization_id) -- the only
        // kind a provider organisation's revenue share is taken from. Never an organisation's card charge, retainer
        // settlement or payment-method check: there the organisation is the payer.
        bool $personalPayment = false
    ): void {
        $share = $personalPayment ? $this->organizationRevenueShare($transaction, $counsellor, $grossAmount, $feeAmount, (int) ($waiver['waived'] ?? 0)) : null;

        $earning = $transaction->earnings()->create([
            'counsellor_id' => $counsellor->id,
            'organization_invoice_line_id' => $organizationInvoiceLineId,
            'gross_amount' => $grossAmount,
            'fee_amount' => $feeAmount,
            // gross = fee + organisation share + net, on every earning.
            'net_amount' => $share['netAmount'] ?? $netAmount,
            'organization_share_amount' => $share['amount'] ?? 0,
            'revenue_share_organization_id' => $share ? $share['terms']->organizationCounsellor->organization_id : null,
            'platform_fee_waiver_id' => $waiver['waiverId'] ?? null,
            'waived_fee_amount' => $waiver['waived'] ?? 0,
            'currency' => $transaction->currency,
            'share_basis' => $shareBasis,
            'share_percentage' => $sharePercentage,
            'status' => CounsellorEarningStatusEnum::pending->value,
            // SCRUM-565 (SCRUM-561 M3): copied from the payment, explicitly -- what a simulated payment earns is
            // simulated ("This is what you would have been paid"), never in a real balance or payout.
            'is_simulated' => (bool) $transaction->is_simulated,
        ]);

        $earning->statusHistories()->create([
            'status' => CounsellorEarningStatusEnum::pending->value,
            'source' => CounsellorEarningStatusSourceEnum::generation->value,
        ]);

        if ($share) {
            $this->recordOrganizationEarning($earning, $share);
        }
    }

    // SCRUM-542 (P8-2): the provider organisation's revenue share of this personal-payment earning, or null when none
    // is taken -- the feature is off, no terms apply (ResolveCounsellorRevenueShareTermsAction), or the share rounds to
    // nothing. Computed only by ComputeOrganizationRevenueShareAction. Runs inside execute()'s locked transaction, so
    // the earning and the organisation's row are written together or not at all.
    private function organizationRevenueShare(Transaction $transaction, Counsellor $counsellor, int $grossAmount, int $feeAmount, int $waivedFeeAmount): ?array
    {
        if (! OrganizationsFeature::revenueShareEnabled() || $transaction->organization_id !== null) {
            return null;
        }

        $terms = ResolveCounsellorRevenueShareTermsAction::new()->execute($counsellor, $transaction->created_at);

        if (! $terms) {
            return null;
        }

        // Out-of-range terms can't come through the negotiation (0..10000 is validated there); if one ever did, the
        // counsellor keeps the earning whole rather than the successful payment's status being rolled back with it
        // (the same reasoning as generateForOrgFinancedIndividual's catch).
        try {
            $split = ComputeOrganizationRevenueShareAction::new()->execute($grossAmount, $feeAmount, $waivedFeeAmount, $terms->revenue_share_bps);
        } catch (InvalidArgumentException $exception) {
            // Error, not warning: the organisation is owed this share and didn't get it -- reconcile it by hand.
            Log::error('Cannot take an organisation revenue share -- recording the counsellor earning without one. Needs manual reconciliation.', [
                'transaction_id' => $transaction->id,
                'counsellor_id' => $counsellor->id,
                'organization_counsellor_compensation_id' => $terms->id,
                'exception' => $exception->getMessage(),
            ]);

            return null;
        }

        return $split['amount'] > 0 ? [...$split, 'terms' => $terms] : null;
    }

    // SCRUM-542 (P8-2): the organisation's own claim on the share, PENDING until a payout claims it (P8-5), with the
    // terms row, the base and the basis points copied so the amount can always be explained. counsellor_earning_id is
    // unique, so a second share for the same earning can never be written.
    private function recordOrganizationEarning(CounsellorEarning $earning, array $share): void
    {
        $organizationEarning = $earning->organizationEarning()->create([
            'organization_id' => $earning->revenue_share_organization_id,
            'transaction_id' => $earning->transaction_id,
            'counsellor_id' => $earning->counsellor_id,
            'organization_counsellor_compensation_id' => $share['terms']->id,
            'base_amount' => $share['baseAmount'],
            'share_bps' => $share['terms']->revenue_share_bps,
            'amount' => $share['amount'],
            'currency' => $earning->currency,
            'status' => OrganizationEarningStatusEnum::pending->value,
            // SCRUM-565: copied from the earning it is a share of (so from the payment).
            'is_simulated' => (bool) $earning->is_simulated,
        ]);

        $organizationEarning->statusHistories()->create([
            'status' => OrganizationEarningStatusEnum::pending->value,
            'source' => OrganizationEarningStatusSourceEnum::generation->value,
        ]);
    }
}
