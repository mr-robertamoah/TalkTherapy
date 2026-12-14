<?php

namespace App\Support;

// SCRUM-533: the ONE place that decides how a sponsoring organisation's reconciliation -- its page, its CSV export and
// a settled invoice's PDF -- refers to the members a row covers. Every row builder (OrganizationFinancedTransactionResource,
// OrganizationInvoiceResource, OrganizationInvoiceLineResource) calls this; the CSV and the PDF only ever copy what
// those resources produced, so nothing else words a member.
//
// Today a member is never named: "Member", or a count for a row covering several. SCRUM-535 (P7) adds per-membership
// consent to be named -- that change belongs here (and in what callers pass in), nowhere else.
class OrganizationReconciliationMemberLabel
{
    /**
     * @param  iterable<int, int|null>  $memberIds  the users (members) the row covers
     */
    public static function for(iterable $memberIds): ?string
    {
        $count = collect($memberIds)->filter()->unique()->count();

        return match (true) {
            $count === 0 => null,
            $count === 1 => __('organizations.reconciliation.member'),
            default => __('organizations.reconciliation.members', ['count' => $count]),
        };
    }
}
