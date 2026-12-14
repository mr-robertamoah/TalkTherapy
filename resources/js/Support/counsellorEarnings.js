// SCRUM-532: what each field of a counsellor's earnings and payouts history shows (Pages/Counsellor/Earnings.vue) --
// pure, so it runs in Node tests (tests/js/counsellorEarnings.test.mjs). The page is sent its fields' names
// (`columns`, ExportCounsellorEarningHistoryAction::columns() -- the CSV's own), and asks columnCell() for each; this
// returns a type and a value, never words: the component translates and formats. Money is in minor units.

export const EARNING_STATUSES = ['PENDING', 'PROCESSING', 'PAID_OUT', 'FAILED', 'REVERSED']
export const PAYOUT_STATUSES = ['PENDING', 'PROCESSING', 'SUCCEEDED', 'FAILED']

// Every field a row can have -- the same names as ExportCounsellorEarningHistoryAction's EARNING_COLUMNS and
// PAYOUT_COLUMNS (the test checks they match).
export const KNOWN_COLUMNS = ['date', 'description', 'paid_by', 'currency', 'gross', 'fee', 'fee_waived', 'net', 'reference', 'amount', 'status', 'earnings']

export const KIND_EARNINGS = 'earnings'
export const KIND_PAYOUTS = 'payouts'

// A status pill's colours (solid, readable on white).
const TONES = {
    PENDING: 'bg-amber-100 text-amber-900',
    PROCESSING: 'bg-amber-100 text-amber-900',
    PAID_OUT: 'bg-green-100 text-green-800',
    SUCCEEDED: 'bg-green-100 text-green-800',
    FAILED: 'bg-red-100 text-red-800',
    REVERSED: 'bg-gray-200 text-gray-800',
}
const NEUTRAL = 'bg-gray-100 text-gray-700'

export function statusTone(status) {
    return Object.hasOwn(TONES, status ?? '') ? TONES[status] : NEUTRAL
}

// A known status of this kind of row, or 'unknown'.
export function knownStatus(status, kind = KIND_EARNINGS) {
    const statuses = kind === KIND_PAYOUTS ? PAYOUT_STATUSES : EARNING_STATUSES

    return statuses.includes(status) ? status : 'unknown'
}

function money(minor, currency) {
    return minor == null || !currency ? { type: 'none' } : { type: 'money', minor: Number(minor), currency }
}

function text(value) {
    return value == null || value === '' ? { type: 'none' } : { type: 'text', value: String(value) }
}

// What one field of a row shows: { type: 'date' | 'subject' | 'paid_by' | 'money' | 'text' | 'count' | 'status' |
// 'none', ... }.
export function columnCell(column, row, kind = KIND_EARNINGS) {
    switch (column) {
        case 'date':
            return row?.createdAt ? { type: 'date', value: row.createdAt } : { type: 'none' }
        case 'description':
            return { type: 'subject', value: row?.subjectLabel || null }
        case 'paid_by':
            return { type: 'paid_by', value: row?.paidByOrganization ? 'organisation' : 'client' }
        case 'currency':
            return text(row?.currency)
        case 'gross':
            return money(row?.grossAmount, row?.currency)
        case 'fee':
            return money(row?.feeAmount, row?.currency)
        case 'fee_waived':
            return row?.commissionFree ? money(row?.waivedFeeAmount ?? 0, row?.currency) : { type: 'none' }
        case 'net':
        case 'amount':
            return money(row?.amount, row?.currency)
        case 'reference':
            return text(row?.reference)
        case 'earnings':
            return row?.earningsCount == null ? { type: 'none' } : { type: 'count', value: Number(row.earningsCount) }
        case 'status':
            return { type: 'status', value: knownStatus(row?.status, kind), tone: statusTone(row?.status) }
        default:
            return { type: 'none' }
    }
}

// The query for a visit (or the CSV link): the date filters that are set, trimmed, and the list when it isn't the
// default (earnings) -- so "Clear" and an empty field leave no `?from=` behind.
export function historyQuery(filters = {}, kind = KIND_EARNINGS) {
    const query = Object.fromEntries(['from', 'to']
        .map((key) => [key, typeof filters?.[key] === 'string' ? filters[key].trim() : ''])
        .filter(([, value]) => value !== ''))

    return kind === KIND_PAYOUTS ? { ...query, kind: KIND_PAYOUTS } : query
}

export function hasDateFilters(filters = {}) {
    return Object.keys(historyQuery(filters)).length > 0
}
