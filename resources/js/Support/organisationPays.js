// SCRUM-595: a group's "accepts organisation-sponsored members" setting and a member's organisation paying for their
// place, pay-per-use. Free of Vue so the Node tests can run them.

// GroupTherapyResource's sponsoredMembers (ACCEPTED, NOT_ACCEPTED, UNDECIDED) worded with `t` (Support/i18n's, passed in
// so this stays free of Vue), or '' when there is nothing to show (a free group, or organisations are off). Literal keys.
export function sponsoredMembersText(state, t) {
    const lines = {
        ACCEPTED: () => t('therapy.sponsored_members.accepted'),
        NOT_ACCEPTED: () => t('therapy.sponsored_members.not_accepted'),
        UNDECIDED: () => t('therapy.sponsored_members.undecided'),
    }

    return lines[state]?.() ?? ''
}

// An organisation's card charge answers at once (no checkout page): the returned transaction's status -> what to tell
// the member (payments.organisation_pays.*). PENDING: Paystack is still confirming it; anything else that isn't a
// success is a failure they can retry (or pay themselves).
export function organisationChargeOutcome(status) {
    if (status === 'SUCCESS') return 'done'
    if (status === 'PENDING') return 'pending'
    // SCRUM-595: the place was already paid for (say, by the member meanwhile) -- this charge is refunded; nothing failed.
    if (status === 'ALREADY_PAID') return 'already_paid'

    return 'failed'
}

// What to tell the member once their organisation's card was charged for their place: { type, message } for the page's
// alert (success for done/pending, failed otherwise). `t` is Support/i18n's, passed in; literal keys.
export function organisationChargeAlert(status, t) {
    const outcome = organisationChargeOutcome(status)
    const message = {
        done: () => t('payments.organisation_pays.done'),
        pending: () => t('payments.organisation_pays.pending'),
        failed: () => t('payments.organisation_pays.failed'),
        already_paid: () => t('payments.organisation_pays.already_paid'),
    }[outcome]()

    return { type: outcome === 'failed' ? 'failed' : 'success', message }
}

// GroupTherapyResource's organizationCoverRefusal (own_group, no_cap, over_cap) worded for the member, or ''. Literal keys.
export function coverRefusalText(reason, t) {
    const lines = {
        own_group: () => t('therapy.sponsored_members.not_covered_own_group'),
        no_cap: () => t('therapy.sponsored_members.not_covered_no_cap'),
        over_cap: () => t('therapy.sponsored_members.not_covered_over_cap'),
    }

    return lines[reason]?.() ?? ''
}
