// SCRUM-622 (SCRUM-593 M4): one card of the Guardian Hub's "Pay for <ward>" list (WardPayablesSection.vue), from a
// WardPayableResource row -- pure, so it runs in Node tests. Codes and numbers, never words: the component translates
// (with literal keys) and formats them.

// What a payment is started with, per the row's `subject` -- the usual transactions.initiate.* routes.
export const PAY_ROUTES = {
    therapy: 'transactions.initiate.therapy',
    group_therapy: 'transactions.initiate.group_therapy',
    session: 'transactions.initiate.session',
}

export function payRouteFor(row) {
    return Object.hasOwn(PAY_ROUTES, row?.subject ?? '') ? PAY_ROUTES[row.subject] : null
}

// null for a row that can't be paid from here (an unknown subject or no id) -- the list leaves it out.
export function wardPayableView(row) {
    const route = payRouteFor(row)
    if (!route || !row?.id) return null

    return {
        key: row.key || `${row.subject}-${row.id}`,
        route,
        id: row.id,
        label: row.label || null,
        // SCRUM-623: a group's own name (the user's decision: the card shows the group name) -- the card's title, with
        // the label under it; a 1:1 has none and is titled by its label.
        name: row.name || null,
        title: row.name || row.label || null,
        kind: row.kind === 'group' ? 'group' : 'individual',
        per: row.per === 'session' ? 'session' : 'therapy',
        amount: row.amount != null && row.currency ? { minor: row.amount, currency: row.currency } : null,
        // A session's date and whether it is online or in person -- nothing else about it.
        session: row.subject === 'session' ? { startsAt: row.startsAt ?? null, inPerson: !!row.inPerson } : null,
    }
}

export function wardPayableViews(rows) {
    return (Array.isArray(rows) ? rows : []).map(wardPayableView).filter(Boolean)
}

// SCRUM-622 (review): a refusal to start a payment that won't pass on its own -- anything but 409 (the ward's
// organisation's charge or someone else's checkout is still open) and 429 (too many price-change refunds) -- so the list
// may be stale. No status (the request never got an answer) isn't one.
export function refusalIsLasting(status) {
    return Number.isInteger(status) && status >= 400 && status < 500 && status !== 409 && status !== 429
}
