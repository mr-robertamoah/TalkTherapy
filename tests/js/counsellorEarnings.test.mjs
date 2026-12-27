// SCRUM-532: what each field of a counsellor's earnings and payouts history shows (resources/js/Support/counsellorEarnings.js),
// and that the page knows every field the CSV has (ExportCounsellorEarningHistoryAction's columns). Run with `npm run test:js`.
import { describe, it } from 'node:test'
import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'
import { columnCell, formChanged, hasDateFilters, historyQuery, KNOWN_COLUMNS, knownStatus, OPTIONAL_COLUMNS, shownColumns, simulatedNote, statusTone } from '../../resources/js/Support/counsellorEarnings.js'
import { statusTone as paymentStatusTone } from '../../resources/js/Support/paymentHistory.js'

const ROOT = new URL('../../', import.meta.url).pathname

// The PHP constant's list, read from its source.
function phpColumns(name) {
    const source = readFileSync(`${ROOT}app/Actions/PaymentHistory/ExportCounsellorEarningHistoryAction.php`, 'utf8')
    const match = source.match(new RegExp(`${name} = \\[([^\\]]*)\\]`))

    return [...match[1].matchAll(/'([a-z_]+)'/g)].map(([, column]) => column)
}

const EARNING = {
    id: 1, kind: 'earning', amount: 7200, grossAmount: 10000, feeAmount: 0, waivedFeeAmount: 1000, commissionFree: true,
    organizationShareAmount: 1800, organizationName: 'Accra Clinic',
    paidByOrganization: true, currency: 'GHS', status: 'REVERSED', subjectLabel: 'Therapy with Jane', createdAt: '2026-03-01T10:00:00Z',
}

describe('counsellor earnings history fields', () => {
    it('knows every field the CSV has, for earnings and for payouts, and shows each', () => {
        const payout = { id: 2, amount: 5000, currency: 'USD', status: 'SUCCEEDED', reference: 'payout_x', earningsCount: 3, createdAt: '2026-03-01' }
        for (const [name, row, kind] of [['EARNING_COLUMNS', EARNING, 'earnings'], ['PAYOUT_COLUMNS', payout, 'payouts']]) {
            const columns = phpColumns(name)
            assert.ok(columns.length > 0, name)
            for (const column of columns) {
                assert.ok(KNOWN_COLUMNS.includes(column), `${name}: ${column}`)
                assert.notEqual(columnCell(column, row, kind).type, 'none', `${name}: ${column} shows nothing`)
            }
        }
    })

    it('shows an earning\'s amounts, its waived fee, who paid and its status', () => {
        assert.deepEqual(columnCell('gross', EARNING), { type: 'money', minor: 10000, currency: 'GHS' })
        assert.deepEqual(columnCell('fee', EARNING), { type: 'money', minor: 0, currency: 'GHS' })
        assert.deepEqual(columnCell('fee_waived', EARNING), { type: 'money', minor: 1000, currency: 'GHS' })
        assert.deepEqual(columnCell('net', EARNING), { type: 'money', minor: 7200, currency: 'GHS' })
        assert.deepEqual(columnCell('paid_by', EARNING), { type: 'paid_by', value: 'organisation' })
        assert.deepEqual(columnCell('paid_by', { ...EARNING, paidByOrganization: false }), { type: 'paid_by', value: 'client' })
        assert.equal(columnCell('status', EARNING).value, 'REVERSED')
        assert.equal(columnCell('description', EARNING).value, 'Therapy with Jane')
    })

    it('shows no waived fee when the fee was taken, and copes with a missing label or amount', () => {
        assert.deepEqual(columnCell('fee_waived', { ...EARNING, commissionFree: false }), { type: 'none' })
        assert.equal(columnCell('description', { ...EARNING, subjectLabel: null }).value, null)
        assert.deepEqual(columnCell('gross', { ...EARNING, grossAmount: null }), { type: 'none' })
        assert.deepEqual(columnCell('nonsense', EARNING), { type: 'none' })
    })

    it('shows an organisation\'s revenue share and who took it, only on an earning that has one (SCRUM-542)', () => {
        assert.deepEqual(columnCell('organisation_share', EARNING), { type: 'money', minor: 1800, currency: 'GHS' })
        assert.deepEqual(columnCell('organisation', EARNING), { type: 'text', value: 'Accra Clinic' })

        const unshared = { ...EARNING, organizationShareAmount: 0, organizationName: null }
        assert.deepEqual(columnCell('organisation_share', unshared), { type: 'none' })
        assert.deepEqual(columnCell('organisation', { ...unshared, organizationName: 'Accra Clinic' }), { type: 'none' })

        const columns = phpColumns('EARNING_COLUMNS')
        for (const column of OPTIONAL_COLUMNS) assert.ok(columns.includes(column), column)
        assert.deepEqual(shownColumns(columns, EARNING), columns)
        assert.deepEqual(shownColumns(columns, unshared), columns.filter((column) => !OPTIONAL_COLUMNS.includes(column)))
        // Every other field still shows, even when empty (a fee that wasn't waived reads "--").
        assert.ok(shownColumns(columns, { ...unshared, commissionFree: false }).includes('fee_waived'))
    })

    it('shows a payout\'s reference, amount and how many earnings it claims', () => {
        const payout = { id: 2, kind: 'payout', amount: 5000, currency: 'USD', status: 'SUCCEEDED', reference: 'payout_x', earningsCount: 3, createdAt: '2026-03-01' }
        assert.deepEqual(columnCell('amount', payout, 'payouts'), { type: 'money', minor: 5000, currency: 'USD' })
        assert.deepEqual(columnCell('reference', payout, 'payouts'), { type: 'text', value: 'payout_x' })
        assert.deepEqual(columnCell('earnings', payout, 'payouts'), { type: 'count', value: 3 })
        assert.equal(columnCell('status', payout, 'payouts').value, 'SUCCEEDED')
    })

    it('keeps each kind\'s own statuses, anything else is "unknown"', () => {
        for (const status of ['PENDING', 'PROCESSING', 'PAID_OUT', 'FAILED', 'REVERSED']) assert.equal(knownStatus(status), status)
        for (const status of ['PENDING', 'PROCESSING', 'SUCCEEDED', 'FAILED']) assert.equal(knownStatus(status, 'payouts'), status)
        assert.equal(knownStatus('SUCCEEDED'), 'unknown')
        assert.equal(knownStatus('PAID_OUT', 'payouts'), 'unknown')
        assert.equal(knownStatus(undefined), 'unknown')
        assert.match(statusTone('FAILED'), /red/)
        assert.match(statusTone('PAID_OUT'), /green/)
        assert.match(statusTone('constructor'), /gray/)
    })

    it('builds the query from the dates set, and names the list only when it is payouts', () => {
        assert.deepEqual(historyQuery({ from: ' 2026-01-01 ', to: '' }), { from: '2026-01-01' })
        assert.deepEqual(historyQuery({ to: '2026-02-01' }, 'payouts'), { to: '2026-02-01', kind: 'payouts' })
        assert.deepEqual(historyQuery({}, 'earnings'), {})
        assert.equal(hasDateFilters({ from: '' }), false)
        assert.equal(hasDateFilters({ to: '2026-02-01' }), true)
    })

    it('uses the payment history\'s one status colour map', () => {
        assert.equal(statusTone, paymentStatusTone)
        assert.match(statusTone('SUCCEEDED'), /green/)
        assert.match(statusTone('REVERSED'), /gray/)
    })

    it('says the form differs from the applied dates only when the dates themselves differ', () => {
        assert.equal(formChanged({ from: '2026-01-01', to: '' }, { from: '2026-01-01' }), false)
        assert.equal(formChanged({ from: ' 2026-01-01 ' }, { from: '2026-01-01' }), false)
        assert.equal(formChanged({ from: '2026-02-01' }, { from: '2026-01-01' }), true)
        assert.equal(formChanged({ from: '', to: '' }, {}), false)
        assert.equal(formChanged({ to: '2026-03-01' }, {}), true)
    })
})

// SCRUM-565 (SCRUM-561): the label a simulated row carries.
describe('simulatedNote', () => {
    it('labels a simulated earning or payout, and nothing real', () => {
        assert.equal(simulatedNote({ isSimulated: true }), 'earning')
        assert.equal(simulatedNote({ isSimulated: true }, 'payouts'), 'payout')
        assert.equal(simulatedNote({ isSimulated: false }, 'payouts'), null)
        assert.equal(simulatedNote({}), null)
        assert.equal(simulatedNote(null), null)
    })
})
