// SCRUM-546 (P8-6): the organisation revenue page's pure helpers (Pages/Organization/Revenue.vue) -- which list, the
// filters as a URL query, and codes the page words. Pure, so they run in Node tests. Never words: the page translates.
// The list kinds, payout statuses and status tones are the counsellor history's own (one source); only the earning
// statuses differ (an organisation's share has no FAILED -- OrganizationEarningStatusEnum).
import { KIND_EARNINGS, KIND_PAYOUTS, knownStatus as knownCounsellorStatus, PAYOUT_STATUSES, statusTone } from './counsellorEarnings.js'

export { KIND_EARNINGS, KIND_PAYOUTS, PAYOUT_STATUSES, statusTone }

export const EARNING_STATUSES = ['PENDING', 'PROCESSING', 'PAID_OUT', 'REVERSED']

// Why a payout failed (OrganizationRevenuePayoutResource::failure()): the holds, the job's own refusals, or the transfer.
export const FAILURE_CODES = [
    'transfer_failed', 'refunded', 'account_changed', 'switched_off',
    'not_eligible', 'billing_suspended', 'no_account', 'account_not_approved', 'account_waiting',
]

export function knownStatus(status, kind = KIND_EARNINGS) {
    if (kind === KIND_PAYOUTS) return knownCounsellorStatus(status, KIND_PAYOUTS)

    return EARNING_STATUSES.includes(status) ? status : 'unknown'
}

export function failureCode(code) {
    return FAILURE_CODES.includes(code) ? code : 'transfer_failed'
}

function trimmed(value) {
    if (typeof value === 'number') return String(value)

    return typeof value === 'string' ? value.trim() : ''
}

// The query for a visit: the filters that are set (the counsellor only for earnings; a status only if this list can
// have it, so switching lists drops the other's status) and the list when it isn't the default (earnings).
export function revenueQuery(filters = {}, kind = KIND_EARNINGS) {
    const keys = kind === KIND_PAYOUTS ? ['from', 'to', 'status'] : ['from', 'to', 'status', 'counsellor']
    const query = Object.fromEntries(keys
        .map((key) => [key, trimmed(filters?.[key])])
        .filter(([key, value]) => value !== '' && (key !== 'status' || knownStatus(value, kind) !== 'unknown')))

    return kind === KIND_PAYOUTS ? { ...query, kind: KIND_PAYOUTS } : query
}

export function hasRevenueFilters(filters = {}, kind = KIND_EARNINGS) {
    const { kind: _kind, ...query } = revenueQuery(filters, kind)

    return Object.keys(query).length > 0
}

// A month as the server sends it ("2026-12") -> the first instant of that month in UTC (for Intl, in UTC), or null.
export function monthStart(month) {
    return typeof month === 'string' && /^\d{4}-(0[1-9]|1[0-2])$/.test(month) ? `${month}-01T00:00:00Z` : null
}

const MONTH = /^(\d{4})-(0[1-9]|1[0-2])$/
const DAY = /^(\d{4}-(0[1-9]|1[0-2]))-\d{2}$/

// The last day of a month ("2026-02" -> "2026-02-28"), or null.
export function monthEnd(month) {
    const match = typeof month === 'string' ? month.match(MONTH) : null
    if (!match) return null

    const days = new Date(Date.UTC(Number(match[1]), Number(match[2]), 0)).getUTCDate()

    return `${month}-${String(days).padStart(2, '0')}`
}

// Review fix: the earnings list filters by whole months (Y-m), payouts by days (Y-m-d). Switching lists converts the
// dates rather than carrying a value the other list refuses: a day becomes its month; a month becomes its first day
// (`from`) or last day (`to`). Anything else is dropped.
export function datesForKind(filters = {}, kind = KIND_EARNINGS) {
    const convert = (value, edge) => {
        if (typeof value !== 'string') return ''
        const text = value.trim()
        if (kind === KIND_PAYOUTS) {
            if (DAY.test(text)) return text
            if (MONTH.test(text)) return edge === 'from' ? `${text}-01` : monthEnd(text)

            return ''
        }
        if (MONTH.test(text)) return text
        const day = text.match(DAY)

        return day ? day[1] : ''
    }

    return { from: convert(filters?.from, 'from'), to: convert(filters?.to, 'to') }
}
