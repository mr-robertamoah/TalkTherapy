// SCRUM-599: one member's standing for one paid session, as GroupSessionPaymentRoster.vue shows it. The server says
// `paid`, `organisation`, `joined_later` or `unpaid`; an unpaid member's latest attempt (PENDING, FAILED) refines the last one.
export function standingKey(row) {
    if (['paid', 'organisation', 'joined_later'].includes(row?.standing)) return row.standing
    if (row?.paymentStatus === 'PENDING') return 'pending'
    if (row?.paymentStatus === 'FAILED') return 'failed'

    return 'unpaid'
}

const TONES = {
    paid: 'bg-green-50 text-green-800 border-green-200',
    organisation: 'bg-sky-50 text-sky-800 border-sky-200',
    pending: 'bg-amber-50 text-amber-800 border-amber-200',
    failed: 'bg-red-50 text-red-800 border-red-200',
    joined_later: 'bg-white text-gray-600 border-gray-200',
    unpaid: 'bg-gray-50 text-gray-700 border-gray-200',
}

export function standingTone(key) {
    return TONES[key] ?? TONES.unpaid
}
