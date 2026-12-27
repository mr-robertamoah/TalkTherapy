// SCRUM-522 (UI-13): what the counsellor settings page's Payouts section decides from GetCounsellorPayoutOverviewAction's
// payoutOverview -- free of Vue and the translations so the Node tests can run it (tests/js/counsellorPayouts.test.mjs).
// Money fields are minor units (pesewas/cents), as the overview sends them.

const IN_FLIGHT = ['PENDING', 'PROCESSING']

// Reasons whose fix is setting the payout destination up (again) -- the reason opens that form.
export const DESTINATION_REASONS = ['no_destination_reason', 'destination_simulated', 'destination_real_while_simulated']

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
    } else if (!!account.isSimulated !== !!overview?.simulated) {
        // SCRUM-565: a payout and its destination are both real or both simulated (TriggerCounsellorPayoutAction).
        reason = account.isSimulated ? 'destination_simulated' : 'destination_real_while_simulated'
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

// SCRUM-544: what a pending balance line says about withdrawing it -- 'withdrawable', 'not_withdrawable' (another
// currency than the payout destination's), or null with no destination yet (nothing can be withdrawn, and "not in your
// payout currency" would be wrong: there is no payout currency).
export function pendingBalanceNote(balance, hasDestination) {
    if (!hasDestination) return null

    return balance?.withdrawable ? 'withdrawable' : 'not_withdrawable'
}

// SCRUM-532/544: the pending balances worth listing under the Available Balance -- any in another currency than the one
// it shows (with a destination, that's the destination's; without, the latest earning's), so a lone balance in that
// currency isn't repeated.
export function otherPendingBalances(overview) {
    const balances = overview?.pendingBalances ?? []

    return balances.filter((balance) => balance.currency !== overview?.currency)
}
