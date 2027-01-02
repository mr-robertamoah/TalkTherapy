// SCRUM-530 / SCRUM-534: resources/js/Support/paymentHistory.js -- run with `npm run test:js`.
import { describe, it } from 'node:test'
import assert from 'node:assert/strict'
import { filtersQuery, hasFilters, payerLine, paymentRowView, paymentStatus, refundReasonProblem, refundRequestState, refundStatus, statusTone } from '../../resources/js/Support/paymentHistory.js'

const paid = {
    id: 1,
    reference: 'ref_123',
    amount: 15000,
    currency: 'GHS',
    status: 'SUCCESS',
    paidByOrganization: false,
    subjectLabel: 'Therapy with Dr. Ama',
    refunds: [{ id: 9, amount: 15000, currency: 'GHS', status: 'SUCCESS', createdAt: '2026-12-01T10:00:00Z' }],
    createdAt: '2026-11-30T10:00:00Z',
}

describe('paymentRowView', () => {
    it('shows a personal payment\'s amount, status and its refunds with their amounts', () => {
        const view = paymentRowView(paid)

        assert.equal(view.paidByOrganization, false)
        assert.equal(view.organization, null)
        assert.deepEqual(view.amount, { minor: 15000, currency: 'GHS' })
        assert.equal(view.status, 'SUCCESS')
        assert.equal(view.subjectLabel, 'Therapy with Dr. Ama')
        assert.equal(view.reference, 'ref_123')
        assert.deepEqual(view.refunds, [{ id: 9, status: 'SUCCESS', tone: statusTone('SUCCESS'), amount: { minor: 15000, currency: 'GHS' }, createdAt: '2026-12-01T10:00:00Z', simulated: false }])
    })

    it('never shows an amount for a payment an organisation made -- nor its refund\'s, even if one were sent', () => {
        const view = paymentRowView({ ...paid, paidByOrganization: true, amount: 15000, currency: 'GHS' })

        assert.equal(view.amount, null)
        assert.equal(view.organization, 'your')
        assert.equal(view.refunds[0].amount, null)
        assert.equal(view.refunds[0].status, 'SUCCESS')
    })

    it('says "their organisation" on a guardian\'s view', () => {
        assert.equal(paymentRowView({ ...paid, paidByOrganization: true, amount: null }, 'ward').organization, 'their')
    })

    it('offers a receipt only on the payer\'s own page, only when the server says there is one, never for an organisation\'s payment', () => {
        assert.equal(paymentRowView({ ...paid, receiptAvailable: true }).receipt, true)
        assert.equal(paymentRowView({ ...paid, receiptAvailable: true }, 'ward').receipt, false)
        assert.equal(paymentRowView({ ...paid, receiptAvailable: false }).receipt, false)
        assert.equal(paymentRowView(paid).receipt, false)
        assert.equal(paymentRowView({ ...paid, receiptAvailable: true, paidByOrganization: true }).receipt, false)
    })

    it('marks a simulated payment, and only that (SCRUM-564)', () => {
        assert.equal(paymentRowView({ ...paid, isSimulated: true }).simulated, true)
        assert.equal(paymentRowView({ ...paid, isSimulated: true }, 'ward').simulated, true)
        assert.equal(paymentRowView(paid).simulated, false)
        assert.equal(paymentRowView({ ...paid, isSimulated: false }).simulated, false)
    })

    it('marks a simulated payment\'s refund, and only that (SCRUM-568)', () => {
        const refund = { ...paid.refunds[0], isSimulated: true }

        assert.equal(paymentRowView({ ...paid, isSimulated: true, refunds: [refund] }).refunds[0].simulated, true)
        assert.equal(paymentRowView({ ...paid, isSimulated: true, refunds: [refund] }, 'ward').refunds[0].simulated, true)
        assert.equal(paymentRowView(paid).refunds[0].simulated, false)
    })

    it('copes with a row missing what it was for, a refund, or a known status', () => {
        const view = paymentRowView({ id: 2, status: 'WHATEVER', amount: null, currency: null })

        assert.equal(view.subjectLabel, null)
        assert.equal(view.amount, null)
        assert.deepEqual(view.refunds, [])
        assert.equal(view.status, 'unknown')
        assert.equal(view.tone, statusTone(undefined))
    })
})

describe('statuses', () => {
    it('keeps every known payment and refund status, anything else is "unknown"', () => {
        for (const status of ['SUCCESS', 'PENDING', 'FAILED', 'ABANDONED', 'PRICE_CHANGED', 'ALREADY_PAID']) assert.equal(paymentStatus(status), status)
        for (const status of ['PENDING', 'PROCESSING', 'SUCCESS', 'FAILED']) assert.equal(refundStatus(status), status)
        assert.equal(paymentStatus('PROCESSING'), 'unknown')
        assert.equal(paymentStatus('constructor'), 'unknown')
        assert.equal(refundStatus(undefined), 'unknown')
        assert.equal(statusTone('constructor'), statusTone(undefined))
    })

    it('shows a payment refused for a price change by its own status and colour, with its refund (SCRUM-612)', () => {
        const view = paymentRowView({ id: 3, status: 'PRICE_CHANGED', amount: 15000, currency: 'GHS', refunds: [{ id: 4, status: 'PROCESSING', amount: 15000, currency: 'GHS' }] })

        assert.equal(view.status, 'PRICE_CHANGED')
        assert.match(view.tone, /orange/)
        assert.notEqual(view.tone, statusTone(undefined))
        assert.equal(view.refunds[0].status, 'PROCESSING')
    })

    // SCRUM-620 (SCRUM-593): a guardian paying for their ward's place.
    it('says a guardian paid, on the ward\'s own page, with the amount and no receipt unless the server offers one', () => {
        const view = paymentRowView({ ...paid, paidBy: 'guardian', paidByName: 'Ama Mensah', receiptAvailable: false })

        assert.equal(view.payer, 'guardian')
        assert.equal(view.payerName, 'Ama Mensah')
        assert.deepEqual(view.amount, { minor: 15000, currency: 'GHS' })
        assert.equal(view.receipt, false)
    })

    it('says who a guardian\'s own payment was for, and on a ward\'s view who of the guardians paid', () => {
        const forWard = { ...paid, paidBy: 'you', paidForName: 'Kofi' }

        assert.equal(paymentRowView(forWard).payer, 'for_ward')
        assert.equal(paymentRowView(forWard).payerName, 'Kofi')
        assert.equal(paymentRowView(forWard, 'ward').payer, 'you')
        assert.equal(paymentRowView({ ...paid, paidBy: 'another_guardian' }, 'ward').payer, 'another_guardian')
        assert.equal(paymentRowView({ ...paid, paidBy: 'you', paidForName: null, paidForFormerWard: true }).payer, 'for_former_ward')
        assert.equal(paymentRowView({ ...paid, paidBy: 'guardian', paidByName: null }).payerName, '')
    })

    it('says nothing about who paid when the place\'s own client did, an organisation did, or the code is unknown', () => {
        assert.equal(paymentRowView(paid).payer, null)
        assert.equal(paymentRowView(paid, 'ward').payer, null)
        assert.equal(paymentRowView({ ...paid, paidByOrganization: true, paidBy: 'guardian' }).payer, null)
        assert.equal(payerLine({ paidBy: 'constructor' }), null)
        assert.equal(payerLine({ paidBy: 'guardian' }, 'ward'), null)
        assert.equal(payerLine({ paidBy: 'another_guardian' }), null)
        assert.equal(payerLine({ paidBy: 'you' }), null)
    })

    it('colours a failure red and a success green', () => {
        assert.match(statusTone('FAILED'), /red/)
        assert.match(statusTone('SUCCESS'), /green/)
    })
})

describe('filtersQuery', () => {
    it('keeps only the filters that are set, trimmed', () => {
        assert.deepEqual(filtersQuery({ from: '2026-01-01', to: '', status: ' FAILED ', page: '3', extra: 'x' }), { from: '2026-01-01', status: 'FAILED' })
        assert.deepEqual(filtersQuery({}), {})
        assert.deepEqual(filtersQuery(undefined), {})
        assert.deepEqual(filtersQuery({ from: null, to: 5 }), {})
    })

    it('knows whether any filter is on', () => {
        assert.equal(hasFilters({ status: 'SUCCESS' }), true)
        assert.equal(hasFilters({ from: '  ' }), false)
        assert.equal(hasFilters([]), false)
    })
})

// SCRUM-623: the payer's refund request for a payment made for someone else's place.
describe('refundRequest', () => {
    it('follows the server: can ask, waiting, or nothing', () => {
        assert.equal(refundRequestState({ canRequestRefund: true }), 'can')
        assert.equal(refundRequestState({ canRequestRefund: false, refundRequestPending: true }), 'pending')
        assert.equal(refundRequestState({}), null)
        assert.equal(refundRequestState(null), null)
    })

    it('only on the person\'s own page, never for an organisation\'s payment', () => {
        assert.equal(paymentRowView({ canRequestRefund: true }).refundRequest, 'can')
        assert.equal(paymentRowView({ canRequestRefund: true }, 'ward').refundRequest, null)
        assert.equal(paymentRowView({ canRequestRefund: true, paidByOrganization: true }).refundRequest, null)
    })

    it('says an earlier request was declined only while they may ask again (review)', () => {
        assert.equal(paymentRowView({ canRequestRefund: true, refundRequestRejected: true }).refundRequestDeclined, true)
        assert.equal(paymentRowView({ canRequestRefund: false, refundRequestRejected: true }).refundRequestDeclined, false)
        assert.equal(paymentRowView({ canRequestRefund: true, refundRequestRejected: true }, 'ward').refundRequestDeclined, false)
        assert.equal(paymentRowView({ canRequestRefund: true }).refundRequestDeclined, false)
    })

    it('a reason of 10 to 1000 characters, trimmed', () => {
        assert.equal(refundReasonProblem('   too short   '), 'too_short') // nine characters once trimmed
        assert.equal(refundReasonProblem('short'), 'too_short')
        assert.equal(refundReasonProblem('          '), 'too_short')
        assert.equal(refundReasonProblem(undefined), 'too_short')
        assert.equal(refundReasonProblem('ten chars!'), null)
        assert.equal(refundReasonProblem('x'.repeat(1001)), 'too_long')
    })
})
