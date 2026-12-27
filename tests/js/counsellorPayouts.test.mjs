// SCRUM-522 (UI-13): resources/js/Support/counsellorPayouts.js -- run with `npm run test:js`.
import { describe, it } from 'node:test'
import assert from 'node:assert/strict'
import { DESTINATION_REASONS, otherPendingBalances, payoutAvailability, payoutDestinationLabel, pendingBalanceNote } from '../../resources/js/Support/counsellorPayouts.js'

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

// SCRUM-544: "Not in your payout currency" only once there is a payout currency.
describe('pendingBalanceNote', () => {
    it('says withdrawable or not only when a payout destination exists', () => {
        assert.equal(pendingBalanceNote({ currency: 'GHS', withdrawable: true }, true), 'withdrawable')
        assert.equal(pendingBalanceNote({ currency: 'USD', withdrawable: false }, true), 'not_withdrawable')
        assert.equal(pendingBalanceNote({ currency: 'USD', withdrawable: false }, false), null)
        assert.equal(pendingBalanceNote({ currency: 'GHS', withdrawable: false }, false), null)
    })
})

describe('otherPendingBalances', () => {
    const ghs = { currency: 'GHS', amount: 5000, withdrawable: true }
    const usd = { currency: 'USD', amount: 2000, withdrawable: false }

    it('lists the balances in any other currency than the one the Available Balance shows', () => {
        assert.deepEqual(otherPendingBalances({ currency: 'GHS', pendingBalances: [ghs, usd] }), [usd])
        assert.deepEqual(otherPendingBalances({ currency: 'GHS', pendingBalances: [ghs] }), [])
    })

    it('does not repeat a lone balance with no destination yet', () => {
        assert.deepEqual(otherPendingBalances({ currency: 'GHS', pendingBalances: [{ ...ghs, withdrawable: false }] }), [])
        assert.deepEqual(otherPendingBalances(null), [])
    })
})

// SCRUM-565 (SCRUM-561): a payout and its destination are both real or both simulated (TriggerCounsellorPayoutAction).
describe('payoutAvailability with simulated payments', () => {
    it('allows a simulated withdrawal to a simulated destination', () => {
        assert.equal(payoutAvailability(overview({ simulated: true, payoutAccount: { ...account, isSimulated: true } })).canWithdraw, true)
    })

    it('refuses a real destination while simulated, and a simulated one once real -- each fixed by setting it up again', () => {
        const realWhileSimulated = payoutAvailability(overview({ simulated: true, payoutAccount: { ...account, isSimulated: false } }))
        const simulatedOnceReal = payoutAvailability(overview({ simulated: false, payoutAccount: { ...account, isSimulated: true } }))

        assert.equal(realWhileSimulated.reason, 'destination_real_while_simulated')
        assert.equal(simulatedOnceReal.reason, 'destination_simulated')
        assert.ok(DESTINATION_REASONS.includes(realWhileSimulated.reason))
        assert.ok(DESTINATION_REASONS.includes(simulatedOnceReal.reason))
        assert.ok(DESTINATION_REASONS.includes('no_destination_reason'))
    })

    it('still says on hold first', () => {
        assert.equal(payoutAvailability(overview({ onHold: true, simulated: true })).reason, 'on_hold')
    })
})
