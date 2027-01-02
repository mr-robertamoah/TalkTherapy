// SCRUM-518: resources/js/Support/todaySessions.js -- run with `npm run test:js`.
import { describe, it } from 'node:test'
import assert from 'node:assert/strict'
import { JOIN_LEAD_MINUTES, todaySessionAction, todaySessionTarget } from '../../resources/js/Support/todaySessions.js'

const now = new Date('2026-12-13T12:00:00Z')
const at = (minutes) => new Date(now.getTime() + minutes * 60000).toISOString()
const session = (startMinutes, endMinutes, extra = {}) => ({ type: 'ONLINE', status: 'PENDING', startTime: at(startMinutes), endTime: at(endMinutes), ...extra })

describe('todaySessionAction', () => {
    it('offers Join for an online session that is due, in its window, or running over', () => {
        assert.equal(todaySessionAction(session(JOIN_LEAD_MINUTES, 60), now), 'join')
        assert.equal(todaySessionAction(session(-10, 50), now), 'join')
        assert.equal(todaySessionAction(session(-10, 50, { status: 'IN_SESSION' }), now), 'join')
        assert.equal(todaySessionAction(session(-70, -10, { status: 'IN_SESSION' }), now), 'join')
    })

    it('offers Open for one later today, one that is finished or missed, and any in-person session', () => {
        assert.equal(todaySessionAction(session(JOIN_LEAD_MINUTES + 1, 90), now), 'open')
        assert.equal(todaySessionAction(session(-70, -10, { status: 'HELD' }), now), 'open')
        assert.equal(todaySessionAction(session(-70, -10), now), 'open')
        assert.equal(todaySessionAction(session(-10, 50, { type: 'IN_PERSON', status: 'IN_SESSION' }), now), 'open')
        assert.equal(todaySessionAction({}, now), 'open')
        assert.equal(todaySessionAction(null, now), 'open')
    })

    // Session-join fixes: the chat would refuse a session still waiting for this client's payment; paying is on the
    // therapy page.
    it('offers Open, never Join, for a session waiting for payment', () => {
        assert.equal(todaySessionAction(session(-10, 50, { status: 'IN_SESSION', paymentLocked: true }), now), 'open')
        assert.equal(todaySessionAction(session(2, 60, { paymentLocked: true }), now), 'open')
        assert.equal(todaySessionAction(session(2, 60, { paymentLocked: false }), now), 'join')
    })
})

describe('todaySessionTarget', () => {
    it('joins in the chat and opens the therapy page, for a therapy or a group', () => {
        assert.deepEqual(todaySessionTarget({ forType: 'individual', for: { id: 4 } }, 'join'), ['therapies.chat', { therapyId: 4 }])
        assert.deepEqual(todaySessionTarget({ forType: 'individual', for: { id: 4 } }, 'open'), ['therapies.get', { therapyId: 4 }])
        assert.deepEqual(todaySessionTarget({ forType: 'group', for: { id: 9 } }, 'join'), ['group.therapies.chat', { groupTherapyId: 9 }])
        assert.deepEqual(todaySessionTarget({ forType: 'group', for: { id: 9 } }, 'open'), ['group.therapies.get', { groupTherapyId: 9 }])
    })

    it('has nowhere to go without a therapy', () => {
        assert.equal(todaySessionTarget({ forType: 'group' }, 'join'), null)
        assert.equal(todaySessionTarget(null), null)
    })
})
