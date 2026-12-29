// SCRUM-569 (SCRUM-561 M7): resources/js/Support/adminPayouts.js -- run with `npm run test:js`.
import { describe, it } from 'node:test'
import assert from 'node:assert/strict'
import { organizationPayoutBlockedReason, payoutStatusTone, simulatedPayoutLabel } from '../../resources/js/Support/adminPayouts.js'

const money = (amount, currency) => `${currency} ${(amount / 100).toFixed(2)}`
const row = (extra = {}) => ({ available: 5000, minimum: 1000, currency: 'GHS', holdMessage: null, payOutMessage: null, ...extra })

describe('payoutStatusTone', () => {
    it('greens a success, reds a failure, greys the rest', () => {
        assert.equal(payoutStatusTone('SUCCEEDED'), 'green')
        assert.equal(payoutStatusTone('FAILED'), 'red')
        assert.equal(payoutStatusTone('PENDING'), 'gray')
    })
})

describe('simulatedPayoutLabel', () => {
    it('says a succeeded simulated payout was not sent, and leaves the rest to the badge', () => {
        assert.equal(simulatedPayoutLabel({ status: 'SUCCEEDED' }), 'Simulated: not sent')
        assert.equal(simulatedPayoutLabel({ status: 'FAILED' }), null)
    })
})

describe('organizationPayoutBlockedReason', () => {
    it('is null when the organisation can be paid out', () => {
        assert.equal(organizationPayoutBlockedReason(row(), money), null)
    })

    it('puts the server\'s real-or-simulated reason before a hold, an empty balance and the minimum', () => {
        assert.equal(organizationPayoutBlockedReason(row({ payOutMessage: 'Paid out once payments are real again.', holdMessage: 'On hold.', available: 0 }), money), 'Paid out once payments are real again.')
        assert.equal(organizationPayoutBlockedReason(row({ holdMessage: 'On hold.', available: 0 }), money), 'On hold.')
        assert.equal(organizationPayoutBlockedReason(row({ available: 0 }), money), 'Nothing in the payout account\'s currency to pay out.')
        assert.equal(organizationPayoutBlockedReason(row({ available: 500 }), money), 'Below the minimum payout of GHS 10.00.')
    })
})
