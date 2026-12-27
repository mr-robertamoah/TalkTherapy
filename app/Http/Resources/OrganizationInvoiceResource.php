<?php

namespace App\Http\Resources;

use App\Actions\Transaction\ReconcileOrgFinancedRefundAction;
use App\Enums\OrganizationInvoiceStatusEnum;
use App\Models\Transaction;
use App\Support\OrganizationReconciliationMemberLabel;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Collection;

// TT-7.3b-j/SCRUM-241: one row per retainer settlement period -- the org-admin reconciliation
// view's own "invoice/settlement/suspension status" requirement (organization-level suspension
// itself is already exposed on OrganizationResource, not duplicated here).
class OrganizationInvoiceResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'currency' => $this->currency,
            // SCRUM-561: made while payments were simulated -- labelled wherever it is shown (SimulatedBadge).
            'isSimulated' => (bool) $this->is_simulated,
            'periodStart' => $this->period_start,
            'periodEnd' => $this->period_end,
            'status' => $this->status,
            // Reviewer finding: `amount` alone doesn't satisfy the ticket's own "current-period
            // accrued balance" requirement -- it's null until settlement (the organization_invoices
            // migration's own convention), so a still-`open` invoice would otherwise render no
            // total at all. `accruedAmount` is ALWAYS computed fresh from the loaded lines (works
            // for an open period, and doubles as a sanity cross-check against `amount` once
            // settled), rather than only ever reflecting whatever was true at claim time.
            'amount' => $this->amount,
            'accruedAmount' => $this->whenLoaded(
                'lines',
                fn () => (int) $this->lines->sum(fn ($line) => $line->net_amount + $line->fee_amount)
            ),
            // TT-7.10b/SCRUM-468: the platform fees waived on this invoice's lines (commission-free periods).
            'waivedFeeAmount' => $this->whenLoaded('lines', fn () => (int) $this->lines->sum('waived_fee_amount')),
            'lines' => OrganizationInvoiceLineResource::collection($this->whenLoaded('lines')),
            // SCRUM-533: the members its (listed) lines cover -- never names, nor how many, even for members who consented to be
            // named (SCRUM-535 names them only on their own lines; OrganizationReconciliationMemberLabel).
            'memberLabel' => $this->whenLoaded('lines', fn () => OrganizationReconciliationMemberLabel::several($this->lines->pluck('user_id'))),
            // SCRUM-533: refunds of its settlement charge(s), and what ReconcileOrgFinancedRefundAction did about them.
            // The whole settlement's, even when a counsellor filter lists only some lines: a refund isn't split by
            // counsellor, so reversedAmount can include other counsellors' shares.
            'refunds' => $this->whenLoaded('transactions', fn () => PaymentHistoryRowResource::refundRows($this->settlementRefunds())),
            'refundOutcome' => $this->whenLoaded('transactions', fn () => ReconcileOrgFinancedRefundAction::outcome(
                $this->transactions->flatMap(fn (Transaction $transaction) => $transaction->earnings),
                $this->settlementRefunds(),
            )),
            // SCRUM-533: only a settled invoice has a PDF (OrganizationReconciliationExportController::invoicePdf).
            'hasPdf' => $this->status === OrganizationInvoiceStatusEnum::settled->value,
        ];
    }

    private function settlementRefunds(): Collection
    {
        return $this->transactions->flatMap(fn (Transaction $transaction) => $transaction->refunds)->sortByDesc('id')->values();
    }
}
