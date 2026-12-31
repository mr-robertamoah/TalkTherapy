import { describe, it } from 'node:test'
import assert from 'node:assert/strict'
import { standingKey, standingTone } from '../../resources/js/Support/sessionPaymentRoster.js'

// SCRUM-599: a member's standing for one paid session of a per-session group.
describe('standingKey', () => {
    it('keeps paid and organisation as the server says', () => {
        assert.equal(standingKey({ standing: 'paid', paymentStatus: 'SUCCESS' }), 'paid')
        assert.equal(standingKey({ standing: 'organisation', paymentStatus: null }), 'organisation')
        assert.equal(standingKey({ standing: 'joined_later', paymentStatus: null }), 'joined_later')
    })

    it('tells an unpaid member\'s started or failed attempt apart from no attempt', () => {
        assert.equal(standingKey({ standing: 'unpaid', paymentStatus: 'PENDING' }), 'pending')
        assert.equal(standingKey({ standing: 'unpaid', paymentStatus: 'FAILED' }), 'failed')
        assert.equal(standingKey({ standing: 'unpaid', paymentStatus: 'ABANDONED' }), 'unpaid')
        assert.equal(standingKey({ standing: 'unpaid', paymentStatus: null }), 'unpaid')
        assert.equal(standingKey(null), 'unpaid')
    })
})

describe('standingTone', () => {
    it('has a solid tone for every standing, and falls back to unpaid', () => {
        for (const key of ['paid', 'organisation', 'joined_later', 'pending', 'failed', 'unpaid']) {
            assert.match(standingTone(key), /^bg-(\w+-50|white) /)
            assert.ok(!standingTone(key).includes('/'))
        }
        assert.equal(standingTone('nope'), standingTone('unpaid'))
    })
})
