// SCRUM-546 (P8-6): the organisation revenue page's helpers (resources/js/Support/organizationRevenue.js) -- the filters
// as a query, statuses and failure codes kept to the server's, and every failure code worded. Run with `npm run test:js`.
import { describe, it } from 'node:test'
import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'
import { datesForKind, EARNING_STATUSES, FAILURE_CODES, failureCode, hasRevenueFilters, KIND_EARNINGS, KIND_PAYOUTS, knownStatus, monthEnd, monthStart, PAYOUT_STATUSES, revenueQuery } from '../../resources/js/Support/organizationRevenue.js'
import * as counsellorEarnings from '../../resources/js/Support/counsellorEarnings.js'

const ROOT = new URL('../../', import.meta.url).pathname

// A PHP enum's case values, read from its source.
function enumValues(file) {
    return [...readFileSync(`${ROOT}${file}`, 'utf8').matchAll(/case \w+ = '([A-Z_]+)';/g)].map(([, value]) => value)
}

describe('organisation revenue helpers', () => {
    it('knows exactly the server\'s statuses for each list', () => {
        assert.deepEqual([...EARNING_STATUSES].sort(), enumValues('app/Enums/OrganizationEarningStatusEnum.php').sort())
        assert.deepEqual([...PAYOUT_STATUSES].sort(), enumValues('app/Enums/CounsellorPayoutStatusEnum.php').sort())
        assert.equal(knownStatus('PAID_OUT'), 'PAID_OUT')
        assert.equal(knownStatus('SUCCEEDED'), 'unknown')
        assert.equal(knownStatus('SUCCEEDED', KIND_PAYOUTS), 'SUCCEEDED')
    })

    it('words every failure code, and the server sends no other', () => {
        const lang = readFileSync(`${ROOT}lang/en/organizations.php`, 'utf8')
        const failures = lang.slice(lang.indexOf("'failure' => ["), lang.indexOf("'failure' => [") + 3000)
        FAILURE_CODES.forEach((code) => assert.match(failures, new RegExp(`'${code}' =>`), code))

        const hold = readFileSync(`${ROOT}app/Actions/Organization/Payout/GetOrganizationPayoutHoldAction.php`, 'utf8')
        const holds = [...hold.matchAll(/public const [A-Z_]+ = '([a-z_]+)';/g)].map(([, code]) => code)
        const resource = readFileSync(`${ROOT}app/Http/Resources/OrganizationRevenuePayoutResource.php`, 'utf8')
        const own = [...resource.matchAll(/public const FAILURE_[A-Z_]+ = '([a-z_]+)';/g)].map(([, code]) => code)
        assert.deepEqual([...holds, ...own].sort(), [...FAILURE_CODES].sort())

        assert.equal(failureCode('billing_suspended'), 'billing_suspended')
        assert.equal(failureCode('Paystack said no'), 'transfer_failed')
    })

    it('builds the query from the filters that are set', () => {
        assert.deepEqual(revenueQuery({ from: ' 2026-12-01 ', to: '', status: 'PAID_OUT', counsellor: 7 }), { from: '2026-12-01', status: 'PAID_OUT', counsellor: '7' })
        // Payouts: no counsellor, the list named, and an earnings-only status dropped.
        assert.deepEqual(revenueQuery({ from: '2026-12-01', status: 'PAID_OUT', counsellor: '7' }, KIND_PAYOUTS), { from: '2026-12-01', kind: 'payouts' })
        assert.deepEqual(revenueQuery({ status: 'FAILED' }, KIND_PAYOUTS), { status: 'FAILED', kind: 'payouts' })
        assert.equal(hasRevenueFilters({}, KIND_PAYOUTS), false)
        assert.equal(hasRevenueFilters({ counsellor: '3' }, KIND_PAYOUTS), false)
        assert.equal(hasRevenueFilters({ counsellor: '3' }), true)
    })

    it('shares the kinds and payout statuses with the counsellor history rather than redefining them', () => {
        assert.equal(KIND_EARNINGS, counsellorEarnings.KIND_EARNINGS)
        assert.equal(KIND_PAYOUTS, counsellorEarnings.KIND_PAYOUTS)
        assert.equal(PAYOUT_STATUSES, counsellorEarnings.PAYOUT_STATUSES)
        assert.equal(knownStatus('FAILED'), 'unknown', 'an organisation share is never FAILED')
    })

    it('converts dates when switching lists: months for earnings, days for payouts', () => {
        assert.deepEqual(datesForKind({ from: '2026-12-09', to: '2026-12-20' }, KIND_EARNINGS), { from: '2026-12', to: '2026-12' })
        assert.deepEqual(datesForKind({ from: '2026-02', to: '2026-02' }, KIND_PAYOUTS), { from: '2026-02-01', to: '2026-02-28' })
        assert.deepEqual(datesForKind({ from: '2024-02', to: '2024-02' }, KIND_PAYOUTS), { from: '2024-02-01', to: '2024-02-29' })
        assert.deepEqual(datesForKind({ from: 'tomorrow', to: null }, KIND_PAYOUTS), { from: '', to: '' })
        assert.equal(monthEnd('2026-12'), '2026-12-31')
        assert.equal(monthEnd('2026-13'), null)
    })

    it('reads a month only as YYYY-MM', () => {
        assert.equal(monthStart('2026-12'), '2026-12-01T00:00:00Z')
        assert.equal(monthStart('2026-13'), null)
        assert.equal(monthStart(null), null)
    })
})
