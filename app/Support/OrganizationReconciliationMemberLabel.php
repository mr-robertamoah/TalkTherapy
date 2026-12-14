<?php

namespace App\Support;

// SCRUM-533: the ONE place that decides how a sponsoring organisation's reconciliation -- its page, its CSV export and
// a settled invoice's PDF -- refers to the members a row covers. Every row builder (OrganizationFinancedTransactionResource,
// OrganizationInvoiceResource, OrganizationInvoiceLineResource) calls this; the CSV and the PDF only ever copy what
// those resources produced, so nothing else words a member.
//
// Today a member is never named, and a row covering several members never says how many (security review L2): in a
// small organisation, "1 member" on a month's invoice -- or a count that moves by one between months -- points at a
// person as surely as a name. A charge's or a line's member is "Member"; an invoice's are "Members".
// SCRUM-535 (P7) adds per-membership consent to be named -- that change belongs here (and in what callers pass in),
// nowhere else.
class OrganizationReconciliationMemberLabel
{
    // The one member a charge or an invoice line was for.
    public static function one(?int $memberId): ?string
    {
        return is_null($memberId) ? null : __('organizations.reconciliation.member');
    }

    /**
     * The members an invoice's lines cover -- never how many.
     *
     * @param  iterable<int, int|null>  $memberIds
     */
    public static function several(iterable $memberIds): ?string
    {
        return collect($memberIds)->filter()->isEmpty() ? null : __('organizations.reconciliation.members');
    }
}
