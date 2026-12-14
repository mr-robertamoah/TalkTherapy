// SCRUM-532: what each field of a counsellor's earnings and payouts history shows (Pages/Counsellor/Earnings.vue) --
// pure, so it runs in Node tests (tests/js/counsellorEarnings.test.mjs). The page is sent its fields' names
// (`columns`, ExportCounsellorEarningHistoryAction::columns() -- the CSV's own), and asks columnCell() for each; this
// returns a type and a value, never words: the component translates and formats. Money is in minor units. Status
// colours and the date query are the payment history's own (Support/paymentHistory.js).
import { filtersQuery, hasFilters, statusTone } from './paymentHistory.js'

export { statusTone }

export const EARNING_STATUSES = ['PENDING', 'PROCESSING', 'PAID_OUT', 'FAILED', 'REVERSED']
export const PAYOUT_STATUSES = ['PENDING', 'PROCESSING', 'SUCCEEDED', 'FAILED']

// Every field a row can have -- the same names as ExportCounsellorEarningHistoryAction's EARNING_COLUMNS and
// PAYOUT_COLUMNS (the test checks they match).
export const KNOWN_COLUMNS = ['date', 'description', 'paid_by', 'currency', 'gross', 'fee', 'fee_waived', 'net', 'reference', 'amount', 'status', 'earnings']

export const KIND_EARNINGS = 'earnings'
export const KIND_PAYOUTS = 'payouts'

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

// The query for a visit (or the CSV link): the date filters that are set (filtersQuery -- this page has no status
// filter), and the list when it isn't the default (earnings).
export function historyQuery(filters = {}, kind = KIND_EARNINGS) {
    const { from, to } = filtersQuery(filters)
    const query = Object.fromEntries(Object.entries({ from, to }).filter(([, value]) => value !== undefined))

    return kind === KIND_PAYOUTS ? { ...query, kind: KIND_PAYOUTS } : query
}

export function hasDateFilters(filters = {}) {
    return hasFilters({ from: filters?.from, to: filters?.to })
}

// Whether the form holds dates other than the ones applied -- the CSV link (built from the applied ones) waits until
// they are applied, so it never downloads something other than what the form shows.
export function formChanged(form = {}, applied = {}) {
    return JSON.stringify(historyQuery(form)) !== JSON.stringify(historyQuery(applied))
}
