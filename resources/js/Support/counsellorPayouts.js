// SCRUM-522 (UI-13): what the counsellor settings page's Payouts section decides from GetCounsellorPayoutOverviewAction's
// payoutOverview -- free of Vue and the translations so the Node tests can run it (tests/js/counsellorPayouts.test.mjs).
// Money fields are minor units (pesewas/cents), as the overview sends them.

const IN_FLIGHT = ['PENDING', 'PROCESSING']

// Whether a withdrawal may be asked for now, and if not, why: `reason` is a translation key under
// counsellors.profile.payouts (with `params` holding what it names, e.g. { minimum } or { until }), or null.
export function payoutAvailability(overview) {
    const account = overview?.payoutAccount ?? null
    const latest = overview?.payoutHistory?.[0] ?? null
    const available = overview?.availableAmount ?? 0
    const minimum = overview?.minimumPayoutAmount ?? null
    // CounsellorPayoutStatusEnum has no "abandoned" state: a FAILED last payout is the one to retry.
    const retry = latest?.status === 'FAILED'

    let reason = null
    let params = {}
    if (overview?.onHold) {
        reason = overview.onHoldUntil ? 'on_hold_until' : 'on_hold'
        params = overview.onHoldUntil ? { until: overview.onHoldUntil } : {}
    } else if (!account) {
        reason = 'no_destination_reason'
    } else if (IN_FLIGHT.includes(latest?.status)) {
        reason = 'in_progress'
    } else if (minimum != null && available < minimum) {
        reason = 'below_minimum'
        params = { minimum }
    } else if (!(available > 0)) {
        reason = 'nothing_available'
    }

    return { canWithdraw: reason === null, reason, params, retry, hasDestination: !!account }
}

// The payout destination as one line, e.g. "Mobile Money · ****1234 · MTN (GHS)"; `typeLabel` words the account type.
export function payoutDestinationLabel(account, typeLabel) {
    if (!account) return ''

    return [typeLabel(account.type), account.maskedAccountNumber, account.bankName].filter(Boolean).join(' · ') + ` (${account.currency})`
}
