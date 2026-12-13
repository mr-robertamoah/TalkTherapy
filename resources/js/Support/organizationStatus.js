// SCRUM-519: what an organisation's dashboard shows for each counsellor affiliation and membership, and which actions
// an owner or admin gets on it -- pure functions, so they run in Node tests (tests/js/organizationStatus.test.mjs).
// Display only: the server re-checks every action. The components map the codes to their words (literal t() calls).

// A counsellor's affiliation, as OrganizationCounsellorResource sends it:
//   status      -- pending (affiliated, no agreed terms yet) | active | ended
//   negotiation -- null, or whose turn a compensation negotiation still waiting is: awaiting_counsellor (the
//                  organisation proposed) | awaiting_organization (the counsellor countered: answered under Requests)
//   canSetTerms -- not ended, and no negotiation waiting (only one at a time)
//   canEnd      -- not ended
export function affiliationState(affiliation = {}) {
    const status = { PENDING: 'pending', ACTIVE: 'active' }[affiliation?.status] ?? 'ended'
    const awaiting = affiliation?.pendingTerms?.awaiting
    const negotiation = status === 'ended' || !awaiting
        ? null
        : (awaiting === 'COUNSELLOR' ? 'awaiting_counsellor' : 'awaiting_organization')

    return {
        status,
        negotiation,
        canSetTerms: status !== 'ended' && negotiation === null,
        canEnd: status !== 'ended',
    }
}

// A membership, as OrganizationMemberResource sends it: active | ended; billing is edited and the membership ended
// only while it's active.
export function membershipState(member = {}) {
    const status = member?.status === 'ACTIVE' ? 'active' : 'ended'

    return { status, canEditBilling: status === 'active', canEnd: status === 'active' }
}

// The compensation-terms form's fields -> what the endpoints accept. Only the type's own fields are sent:
// CreateOrganizationCounsellorCompensationRequest cross-validates them ("a fixed compensation cannot carry a
// percentage"), and an empty string would reach the DTO as 0, not null.
export function compensationPayload(form = {}) {
    const payload = { type: form.type }

    if (form.type === 'FIXED') {
        payload.amount = form.amount
        payload.currency = form.currency
    }

    if (form.type === 'PERCENTAGE') {
        payload.percentage = form.percentage
        payload.basis = form.basis
        if (form.basis === 'NEGOTIATED_RATE') payload.negotiatedRateAmount = form.negotiatedRateAmount
    }

    if (form.expiryDays) payload.expiryDays = form.expiryDays

    return payload
}
