// SCRUM-522 (UI-13): resources/js/Support/counsellorPayouts.js -- run with `npm run test:js`.
import { describe, it } from 'node:test'
import assert from 'node:assert/strict'
import { payoutAvailability, payoutDestinationLabel } from '../../resources/js/Support/counsellorPayouts.js'

const account = { type: 'MOBILE_MONEY', maskedAccountNumber: '****1234', bankName: null, currency: 'GHS' }
const overview = (extra = {}) => ({ payoutAccount: account, availableAmount: 5000, minimumPayoutAmount: 1000, payoutHistory: [], onHold: false, ...extra })

describe('payoutAvailability', () => {
    it('allows a withdrawal with a destination and enough available', () => {
        assert.deepEqual(payoutAvailability(overview()), { canWithdraw: true, reason: null, params: {}, retry: false, hasDestination: true })
    })

    it('says why not, in the order that matters: on hold, no destination, in progress, below minimum, nothing', () => {
        assert.equal(payoutAvailability(overview({ onHold: true, payoutAccount: null })).reason, 'on_hold')
        assert.deepEqual(payoutAvailability(overview({ onHold: true, onHoldUntil: '2027-01-01' })).params, { until: '2027-01-01' })
        assert.equal(payoutAvailability(overview({ onHold: true, onHoldUntil: '2027-01-01' })).reason, 'on_hold_until')
        assert.equal(payoutAvailability(overview({ payoutAccount: null })).reason, 'no_destination_reason')
        assert.equal(payoutAvailability(overview({ payoutHistory: [{ status: 'PROCESSING' }] })).reason, 'in_progress')
        assert.equal(payoutAvailability(overview({ payoutHistory: [{ status: 'PENDING' }] })).reason, 'in_progress')
        assert.deepEqual(payoutAvailability(overview({ availableAmount: 500 })).params, { minimum: 1000 })
        assert.equal(payoutAvailability(overview({ availableAmount: 0, minimumPayoutAmount: null })).reason, 'nothing_available')
        assert.equal(payoutAvailability(null).canWithdraw, false)
    })

    it('offers a retry after a failed payout', () => {
        const state = payoutAvailability(overview({ payoutHistory: [{ status: 'FAILED' }, { status: 'SUCCEEDED' }] }))
        assert.equal(state.retry, true)
        assert.equal(state.canWithdraw, true)
    })
})

describe('payoutDestinationLabel', () => {
    const typeLabel = (type) => (type === 'MOBILE_MONEY' ? 'Mobile Money' : 'Bank Account')

    it('names the type, the masked number, the bank when there is one, and the currency', () => {
        assert.equal(payoutDestinationLabel(account, typeLabel), 'Mobile Money · ****1234 (GHS)')
        assert.equal(payoutDestinationLabel({ ...account, type: 'BANK', bankName: 'GCB' }, typeLabel), 'Bank Account · ****1234 · GCB (GHS)')
        assert.equal(payoutDestinationLabel(null, typeLabel), '')
    })
})
