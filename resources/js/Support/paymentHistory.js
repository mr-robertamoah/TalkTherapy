// SCRUM-530 / SCRUM-534: what one payment-history row shows (PaymentHistoryList.vue) -- pure, so it runs in Node tests.
// Returns codes and numbers, never words: the component translates (with literal keys) and formats them. The server
// already left out what a viewer may not see (an organisation's amounts -- PaymentHistoryRowResource); this follows it.

// SCRUM-612: PRICE_CHANGED -- paid after the price changed, not accepted, refunded automatically.
// SCRUM-595: ALREADY_PAID -- a group place paid twice; the later payment isn't accepted and is refunded automatically.
export const PAYMENT_STATUSES = ['SUCCESS', 'PENDING', 'FAILED', 'ABANDONED', 'PRICE_CHANGED', 'ALREADY_PAID']
export const REFUND_STATUSES = ['PENDING', 'PROCESSING', 'SUCCESS', 'FAILED']

// A status pill's colours (solid, readable on white).
// SCRUM-532: also a counsellor's earning (PAID_OUT, REVERSED) and payout (SUCCEEDED) statuses -- one map for every
// money list (Support/counsellorEarnings.js).
const TONES = {
    SUCCESS: 'bg-green-100 text-green-800',
    PAID_OUT: 'bg-green-100 text-green-800',
    SUCCEEDED: 'bg-green-100 text-green-800',
    PENDING: 'bg-amber-100 text-amber-900',
    PROCESSING: 'bg-amber-100 text-amber-900',
    FAILED: 'bg-red-100 text-red-800',
    ABANDONED: 'bg-gray-100 text-gray-700',
    // SCRUM-612: nothing kept (refunded), but worth noticing -- not a plain grey.
    PRICE_CHANGED: 'bg-orange-100 text-orange-900',
    ALREADY_PAID: 'bg-orange-100 text-orange-900',
    REVERSED: 'bg-gray-200 text-gray-800',
}
const NEUTRAL = 'bg-gray-100 text-gray-700'

// A known payment status, or 'unknown'.
export function paymentStatus(status) {
    return PAYMENT_STATUSES.includes(status) ? status : 'unknown'
}

// A known refund status, or 'unknown'.
export function refundStatus(status) {
    return REFUND_STATUSES.includes(status) ? status : 'unknown'
}

export function statusTone(status) {
    return Object.hasOwn(TONES, status ?? '') ? TONES[status] : NEUTRAL
}

// `mode` is 'own' (the person's own page) or 'ward' (a guardian's view): only the organisation line's wording differs
// -- `organization` is 'your' or 'their' for a payment an organisation made, else null.
export function paymentRowView(row, mode = 'own') {
    const paidByOrganization = !!row?.paidByOrganization
    const hasAmount = !paidByOrganization && row?.amount != null && !!row?.currency

    return {
        paidByOrganization,
        organization: paidByOrganization ? (mode === 'ward' ? 'their' : 'your') : null,
        amount: hasAmount ? { minor: row.amount, currency: row.currency } : null,
        subjectLabel: row?.subjectLabel || null,
        status: paymentStatus(row?.status),
        tone: statusTone(row?.status),
        reference: row?.reference || null,
        // SCRUM-564 (SCRUM-561): made while payments were simulated -- labelled (SimulatedBadge); no money moved.
        simulated: !!row?.isSimulated,
        createdAt: row?.createdAt ?? null,
        // SCRUM-531: a PDF receipt only for the payer's own page -- a guardian can't download a ward's.
        receipt: mode === 'own' && !paidByOrganization && !!row?.receiptAvailable,
        // SCRUM-620 (SCRUM-593): who paid, when it wasn't the place's own client -- payerLine(), from the server's labels.
        payer: paidByOrganization ? null : payerLine(row, mode),
        payerName: row?.paidByName || row?.paidForName || '',
        // SCRUM-623 (SCRUM-593): on the payer's own page, a payment they made for someone else's place -- 'can' (the server
        // says asking for a refund would pass: canRequestRefund), 'pending' (one is waiting for an administrator) or null.
        // Never on a guardian's view of a ward, nor for an organisation's payment.
        refundRequest: mode === 'own' && !paidByOrganization ? refundRequestState(row) : null,
        // SCRUM-623 (review): the latest request was declined, and they may ask again.
        refundRequestDeclined: mode === 'own' && !paidByOrganization && refundRequestState(row) === 'can' && !!row?.refundRequestRejected,
        refunds: (row?.refunds ?? []).map((refund) => ({
            id: refund.id,
            status: refundStatus(refund.status),
            tone: statusTone(refund.status),
            // An organisation's refund amount is its payment's amount: never shown where the payment's isn't.
            amount: !paidByOrganization && refund.amount != null && refund.currency ? { minor: refund.amount, currency: refund.currency } : null,
            createdAt: refund.createdAt ?? null,
            // SCRUM-568 (SCRUM-561 M6): a simulated payment's refund -- labelled; no money moved.
            simulated: !!refund.isSimulated,
        })),
    }
}

// SCRUM-620 (SCRUM-593): the "who paid" line's code. On the person's own page: 'guardian' (their guardian paid for their
// place -- "Paid by your guardian <name>", or without a name when that account is gone), 'for_ward' (they paid for a
// ward's place -- "For <name>") or 'for_former_ward' (no longer their ward, or a minor -- "For a former ward"). On a
// guardian's view of a ward: 'you' or 'another_guardian'. Null when the place's own client paid (nothing to say).
export function payerLine(row, mode = 'own') {
    const paidBy = row?.paidBy ?? null

    if (mode === 'ward') {
        return paidBy === 'you' || paidBy === 'another_guardian' ? paidBy : null
    }

    if (paidBy === 'guardian') {
        return 'guardian'
    }

    if (paidBy !== 'you') {
        return null
    }

    if (row?.paidForName) {
        return 'for_ward'
    }

    return row?.paidForFormerWard ? 'for_former_ward' : null
}

// SCRUM-623: see paymentRowView's refundRequest.
export function refundRequestState(row) {
    if (row?.refundRequestPending) return 'pending'

    return row?.canRequestRefund ? 'can' : null
}

// SCRUM-623: a refund reason the server would take (RequestRefundRequest: 10 to 1000 characters, trimmed here as the
// action trims it).
export const REFUND_REASON_MIN = 10
export const REFUND_REASON_MAX = 1000

export function refundReasonProblem(reason) {
    const length = typeof reason === 'string' ? reason.trim().length : 0
    if (length < REFUND_REASON_MIN) return 'too_short'

    return length > REFUND_REASON_MAX ? 'too_long' : null
}

// The filters as a query: only the ones set, trimmed -- so "Clear" and an empty field leave no `?from=` behind.
export function filtersQuery(filters = {}) {
    return Object.fromEntries(['from', 'to', 'status']
        .map((key) => [key, typeof filters?.[key] === 'string' ? filters[key].trim() : ''])
        .filter(([, value]) => value !== ''))
}

export function hasFilters(filters = {}) {
    return Object.keys(filtersQuery(filters)).length > 0
}
