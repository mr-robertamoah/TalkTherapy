<?php

namespace App\Actions\Organization;

use App\Actions\Action;
use App\Enums\OrganizationAdminRoleEnum;
use App\Enums\OrganizationInvoiceStatusEnum;
use App\Enums\TransactionStatusEnum;
use App\Enums\TransactionStatusSourceEnum;
use App\Jobs\ProcessOrganizationInvoiceSettlementJob;
use App\Models\Organization;
use App\Models\OrganizationInvoice;
use App\Models\Transaction;
use App\Models\User;
use App\Support\OrganizationsFeature;
use App\Support\SimulatedPayments;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

// TT-7.3b-e/SCRUM-236: claims an `open` invoice for settlement and starts the real Paystack
// charge, mirroring TriggerCounsellorPayoutAction/ProcessCounsellorPayoutJob's own split -- lock,
// verify still claimable, and record the claim inside one DB::transaction() here; the actual
// gateway call happens in a queued job dispatched AFTER that transaction commits, so one org's
// slow/erroring settlement can never block or crash the periodic sweep's other invoices.
//
// This is NOT built on top of ChargeOrganizationForModelAction (architect decision, SCRUM-230
// review): that action's cost computation assumes a single counsellor/listed amount, which has no
// meaning for a whole settled period potentially covering many counsellors -- this action only
// mirrors its charge-and-record TAIL shape (Transaction creation, status history, a
// TransactionStatusSourceEnum case of its own).
//
// TT-7.3b-followup/SCRUM-245: also claims a `failed` invoice, not just `open` -- the only caller
// that ever reaches this action with a `failed` invoice is RetryOrganizationInvoiceSettlementAction
// (admin-triggered only); the periodic sweep's own query (`SettleDueOrganizationInvoicesAction`)
// filters to `status = OPEN` before this action is ever called, so a `failed` invoice can never be
// picked up automatically -- this relaxed guard only ever fires from that one deliberate, manual
// entry point.
//
// SCRUM-566 (SCRUM-561 M4): a simulated invoice (made while payments were simulated) is settled the same way -- claimed
// here, charged by the same job -- but its settlement transaction is simulated too (flag copied from the invoice, a
// reference with the simulated marker), so the job uses the simulated client: no Paystack call, and it always
// succeeds ("Simulated invoice: nothing to pay"). It needs no card (nothing is charged), so it never waits on one or
// fails for want of one. A real invoice is still only ever charged to a real card.
class SettleOrganizationInvoiceAction extends Action
{
    public const SIMULATED_MESSAGE = 'Simulated invoice: nothing to pay.';

    public function execute(OrganizationInvoice $invoice): ?Transaction
    {
        // SCRUM-600: no invoice is settled while organisations are switched off (paused, never cancelled).
        if (OrganizationsFeature::skipped('settle-organization-invoice')) {
            return null;
        }

        $transaction = DB::transaction(function () use ($invoice) {
            $locked = OrganizationInvoice::query()->whereKey($invoice->id)->lockForUpdate()->first();

            if (! $locked || ! ($locked->isOpen() || $locked->isFailed())) {
                return null;
            }

            // Security-engineer finding: without this, nothing stops a caller (today only the
            // periodic sweep, but a future admin manual-settle action -- TT-7.3b-j -- could call
            // this directly) from claiming a STILL-ACCRUING invoice mid-period. RecordOrganizationInvoiceLineForSessionAction's
            // own invoice lookup is keyed on the CURRENT calendar month at write time and does not
            // filter by status, so a line held after this invoice was prematurely claimed would
            // silently attach to an invoice whose `amount` was already fixed -- generating a real
            // CounsellorEarning for money that was never actually charged. Requiring the period to
            // have fully closed first makes that structurally impossible: once period_end has
            // passed, no future `held` session can ever compute this same period_start again.
            //
            // Mirrors SettleDueOrganizationInvoicesAction's own `< today` boundary exactly
            // -- period_end is a bare date (the whole day it names still belongs to the period),
            // so a plain isFuture() check on a date read back at midnight would already read as
            // "past" partway through period_end's own day, wrongly allowing same-day settlement.
            if ($locked->period_end->greaterThanOrEqualTo(today())) {
                Log::warning('Cannot settle an organization invoice -- its period has not closed yet.', [
                    'organization_invoice_id' => $locked->id,
                    'organization_id' => $locked->organization_id,
                    'period_end' => $locked->period_end->toDateString(),
                ]);

                return null;
            }

            $lines = $locked->lines()->get();

            if ($lines->isEmpty()) {
                return null;
            }

            // SCRUM-566: a real invoice is never claimed while payments are simulated -- the real client would refuse
            // the charge and leave it stuck pending. It stays open, and the sweep settles it once the switch is off.
            if (! $locked->is_simulated && SimulatedPayments::isOn()) {
                Log::info('Not settling a real organization invoice while payments are simulated -- left open until the switch is off.', [
                    'organization_invoice_id' => $locked->id,
                    'organization_id' => $locked->organization_id,
                ]);

                return null;
            }

            if (! $locked->is_simulated && ! $this->hasUsableInstrument($locked)) {
                return null;
            }

            $billingUser = $this->resolveBillingUser($locked->organization);

            if (! $billingUser) {
                Log::warning('Cannot settle an organization invoice -- this organization has no admin to attribute the settlement to.', [
                    'organization_invoice_id' => $locked->id,
                    'organization_id' => $locked->organization_id,
                ]);

                return null;
            }

            $amount = (int) $lines->sum(fn ($line) => $line->net_amount + $line->fee_amount);

            $transaction = Transaction::query()->create([
                'for_type' => OrganizationInvoice::class,
                'for_id' => $locked->id,
                'user_id' => $billingUser->id,
                'organization_id' => $locked->organization_id,
                'reference' => $locked->is_simulated ? SimulatedPayments::identifier('org_settlement_') : 'org_settlement_'.Str::uuid(),
                'amount' => $amount,
                'currency' => $locked->currency,
                'status' => TransactionStatusEnum::pending->value,
                'is_simulated' => $locked->is_simulated,
            ]);

            $transaction->statusHistories()->create([
                'status' => TransactionStatusEnum::pending->value,
                'source' => TransactionStatusSourceEnum::orgSettlement->value,
                'message' => $locked->is_simulated ? self::SIMULATED_MESSAGE : 'Retainer invoice settlement initiated.',
            ]);

            $locked->update([
                'status' => OrganizationInvoiceStatusEnum::pending->value,
                'amount' => $amount,
            ]);

            return $transaction;
        });

        // Dispatched AFTER the transaction commits, not from inside it -- same reasoning as
        // TriggerCounsellorPayoutAction's own identical comment: this queue connection's
        // `after_commit` config is false, so a job dispatched inside the transaction could be
        // picked up by a worker before the invoice/transaction rows are actually committed.
        if ($transaction) {
            ProcessOrganizationInvoiceSettlementJob::dispatch($transaction->id);
        }

        return $transaction;
    }

    // Whether to claim a real invoice: it needs a real card on file, in its currency -- each refusal logged.
    private function hasUsableInstrument(OrganizationInvoice $locked): bool
    {
        $instrument = $locked->organization->paymentInstrument;

        // SCRUM-561: a simulated card (registered while payments were simulated) can never pay a real invoice.
        // SCRUM-566 (security review): it is claimed anyway, so the job finds no real card and records the settlement
        // failed -- the invoice fails and billing is suspended, as for a card removed after the claim -- rather than
        // the invoice sitting open forever, unpaid, with nobody told. Logged as itself so the follow-up is to register
        // a real card.
        if ($instrument?->is_simulated) {
            Log::warning('Settling an organization invoice whose only payment instrument is a simulated one (registered while payments were simulated) -- it will fail for want of a real card.', [
                'organization_invoice_id' => $locked->id,
                'organization_id' => $locked->organization_id,
            ]);

            return true;
        }

        if (! $instrument) {
            Log::warning('Cannot settle an organization invoice -- this organization has no payment instrument on file.', [
                'organization_invoice_id' => $locked->id,
                'organization_id' => $locked->organization_id,
            ]);

            return false;
        }

        // Security-engineer finding: an org with retainer counsellors listed in more than one
        // currency can have its single payment instrument registered in a currency that
        // doesn't match every invoice it settles (invoices are deliberately per-currency --
        // see the organization_invoices migration comment). Checked explicitly rather than
        // left to Paystack to reject, matching this method's other precondition guards.
        if (strtoupper($instrument->currency) !== strtoupper($locked->currency)) {
            Log::warning('Cannot settle an organization invoice -- the organization\'s payment instrument currency does not match the invoice currency.', [
                'organization_invoice_id' => $locked->id,
                'organization_id' => $locked->organization_id,
                'invoice_currency' => $locked->currency,
                'instrument_currency' => $instrument->currency,
            ]);

            return false;
        }

        return true;
    }

    // No acting user initiates a periodic settlement sweep (unlike, e.g., a member-initiated
    // payment-instrument registration) -- an owner-role admin is the closest analogue to "who
    // this organization's billing belongs to", falling back to any admin if no owner somehow
    // exists (EnsureOrganizationRetainsAnOwnerAction should make that impossible, but this action
    // must never crash on it).
    private function resolveBillingUser(Organization $organization): ?User
    {
        return $organization->admins()->wherePivot('role', OrganizationAdminRoleEnum::owner->value)->first()
            ?? $organization->admins()->first();
    }
}
