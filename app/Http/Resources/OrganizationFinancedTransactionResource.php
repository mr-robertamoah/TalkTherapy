<?php

namespace App\Http\Resources;

use App\Actions\Transaction\ReconcileOrgFinancedRefundAction;
use App\Models\CounsellorEarning;
use App\Models\Therapy;
use App\Support\OrganizationReconciliationMemberLabel;
use Illuminate\Http\Request;

// TT-7.3b-j/SCRUM-241: one row per pay-per-use financed Transaction. Deliberately not the full
// SessionResource/TherapyResource for the subject -- an org admin's reconciliation view has no
// legitimate need for clinical content, only "which engagement, which counsellor, how much" (the
// same data-minimization call already made for OrganizationMemberResource, SCRUM-159).
//
// Security-engineer finding: `subjectLabel` is deliberately built from system/professional data
// only (SCRUM-385: the counsellor's name, or a group's start date -- no longer a raw "#<id>"),
// NEVER the therapy's own `name` -- that field is client-authored free text (typed in the same
// form step as background_story), not a system-generated label, and this org-billing admin is a
// genuinely new category of viewer with no other route to ever see therapy content at all (unlike
// the counsellor/client/admin-with-full-access viewers TherapyResource/SessionResource already
// serve `name` to). Showing it verbatim here -- especially for an `anonymous`-flagged therapy --
// would be exactly the identity/condition-revealing leak TherapyResource's own orgRetainerCoverage()
// masking (SCRUM-242) exists to prevent, just in the opposite direction.
//
// SCRUM-529: the shared payment-history row (PaymentHistoryRowResource -- subject label, refunds, amount in minor
// units) plus the org ledger's own columns. The label rules now live in PaymentSubjectLabel.
class OrganizationFinancedTransactionResource extends PaymentHistoryRowResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $subject = $this->subjectOf($this->resource);
        // SCRUM-420: a group charge has one earning per counsellor running it (a settlement Transaction, which fans
        // out per invoice line, is excluded from this list by GetOrganizationFinancedTransactionsAction), so the row
        // shows their totals and every counsellor's name; a therapy has one.
        $earnings = $this->whenLoaded('earnings', fn () => $this->earnings, collect());
        $payoutStatuses = $earnings->map(fn (CounsellorEarning $earning) => $earning->payout?->status)->unique();
        $breakdownLines = collect($this->breakdown['lines'] ?? [])->filter(fn ($line) => is_array($line));

        return [
            ...parent::toArray($request),
            // The counsellor's own name is professional/public information (already shown
            // throughout this org's existing dashboard, e.g. CounsellorsSection.vue) -- unlike the
            // client-authored subjectLabel above, this is not a client-anonymity concern. For a group,
            // the counsellors its earnings went to (none for a payment from before SCRUM-420).
            'counsellorName' => $subject instanceof Therapy
                ? $subject->counsellor?->name
                : ($earnings->isNotEmpty() ? $earnings->map(fn (CounsellorEarning $earning) => $earning->counsellor?->name)->filter()->join(', ') : null),
            'counsellorShare' => $earnings->isNotEmpty() ? $earnings->sum('net_amount') : null,
            'platformFee' => $earnings->isNotEmpty() ? $earnings->sum('fee_amount') : null,
            // TT-7.10b/SCRUM-468: from the charge as made (its breakdown) -- whether the platform fee was waived on any
            // part of it (a commission-free period) and how much. Never which period, nor its reason.
            'feeWaived' => $breakdownLines->contains(fn (array $line) => ($line['platform_fee_waiver_id'] ?? null) !== null),
            'waivedFeeAmount' => (int) $breakdownLines->sum(fn (array $line) => (int) ($line['waived_fee_amount'] ?? 0)),
            // One status when they all agree; "MIXED" when some counsellors have been paid out and others not.
            'payoutStatus' => $earnings->isEmpty() ? null : ($payoutStatuses->count() === 1 ? $payoutStatuses->first() : 'MIXED'),
            // SCRUM-533/535: who the charge was for -- "Member", or their name if they consented to this organisation
            // naming them and the subject isn't anonymous (OrganizationReconciliationMemberLabel decides).
            'memberLabel' => OrganizationReconciliationMemberLabel::one($this->resource),
            // SCRUM-533: what ReconcileOrgFinancedRefundAction did once a refund went through (the refunds column).
            'refundOutcome' => ReconcileOrgFinancedRefundAction::outcome(
                $earnings,
                $this->relationLoaded('refunds') ? $this->refunds : collect(),
            ),
        ];
    }

    // SCRUM-530: the organisation's own ledger is where its payments' amounts belong (a member's history leaves them out).
    protected function showsOrganizationAmounts(): bool
    {
        return true;
    }
}
