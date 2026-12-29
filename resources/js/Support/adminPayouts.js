// SCRUM-569 (SCRUM-561 M7): small helpers the admin payouts page's lists share (Components/Admin/Payouts/*) -- free of
// Vue, so the Node tests can run them (tests/js/adminPayouts.test.mjs).

// A payout's status pill colour.
export function payoutStatusTone(status) {
    if (status === 'SUCCEEDED') return 'green'
    if (status === 'FAILED') return 'red'

    return 'gray'
}

// The SimulatedBadge's word for a simulated payout: a succeeded one was never sent (SCRUM-565), anything else is just
// simulated (null: the badge's own word).
export function simulatedPayoutLabel(payout) {
    return payout?.status === 'SUCCEEDED' ? 'Simulated: not sent' : null
}

// Why an organisation can't be paid out from an admin list right now, or null when it can: the list being the other
// kind from what Pay out pays now, or its payout account being the other kind (payOutMessage, from the server), then a
// hold, then nothing in the account's currency, then the minimum. `formatMoney(amount, currency)` formats the minimum.
export function organizationPayoutBlockedReason(organization, formatMoney) {
    if (organization.payOutMessage) return organization.payOutMessage
    if (organization.holdMessage) return organization.holdMessage
    if (!(organization.available > 0)) return 'Nothing in the payout account\'s currency to pay out.'
    if (organization.minimum != null && organization.available < organization.minimum) {
        return `Below the minimum payout of ${formatMoney(organization.minimum, organization.currency)}.`
    }

    return null
}
