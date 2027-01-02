// SCRUM-624: Support/guardianPayAsk.js -- the ward's "Ask a guardian to pay". Run with `npm run test:js`.
import { describe, it } from 'node:test'
import assert from 'node:assert/strict'
import { askKey, askRouteFor, canAskGuardian, markAsked, payableSubject, wasAsked } from '../../resources/js/Support/guardianPayAsk.js'

describe('askRouteFor', () => {
    it('maps each subject to its ask route', () => {
        assert.equal(askRouteFor('therapy'), 'therapies.guardian_payment.ask')
        assert.equal(askRouteFor('group_therapy'), 'group.therapies.guardian_payment.ask')
        assert.equal(askRouteFor('session'), 'sessions.guardian_payment.ask')
    })

    it('has no route for anything else', () => {
        assert.equal(askRouteFor('organization'), null)
        assert.equal(askRouteFor('toString'), null)
        assert.equal(askRouteFor(undefined), null)
    })
})

describe('payableSubject', () => {
    it('is the group place on a group page, else the therapy', () => {
        assert.equal(payableSubject('group'), 'group_therapy')
        assert.equal(payableSubject('individual'), 'therapy')
        assert.equal(payableSubject(undefined), 'therapy')
    })
})

describe('canAskGuardian / wasAsked', () => {
    const state = { asked: [askKey('therapy', 5), askKey('session', 9)] }

    it('no state (an adult, or no guardian to ask): no button', () => {
        assert.equal(canAskGuardian(null, 'therapy', 5), false)
        assert.equal(canAskGuardian(undefined, 'therapy', 5), false)
        assert.equal(canAskGuardian({}, 'therapy', 5), false)
        assert.equal(wasAsked(null, 'therapy', 5), false)
    })

    it('a guardian to ask: the button, for a known subject with an id', () => {
        assert.equal(canAskGuardian({ asked: [] }, 'therapy', 5), true)
        assert.equal(canAskGuardian({ asked: [] }, 'organization', 5), false)
        assert.equal(canAskGuardian({ asked: [] }, 'session', null), false)
    })

    it('asked in the last day: only that place', () => {
        assert.equal(wasAsked(state, 'therapy', 5), true)
        assert.equal(wasAsked(state, 'session', 9), true)
        assert.equal(wasAsked(state, 'session', 5), false)
        assert.equal(wasAsked(state, 'group_therapy', 5), false)
    })
})

describe('markAsked', () => {
    it('adds the place once, so another button on the page reads it as asked', () => {
        const state = { asked: [] }
        markAsked(state, 'session', 9)
        markAsked(state, 'session', 9)
        assert.deepEqual(state.asked, ['session-9'])
        assert.equal(wasAsked(state, 'session', 9), true)
        assert.equal(wasAsked(state, 'session', 10), false)
    })

    it('does nothing without a state or for an unknown subject', () => {
        assert.equal(markAsked(null, 'session', 9), null)
        const state = { asked: [] }
        markAsked(state, 'organization', 9)
        assert.deepEqual(state.asked, [])
    })
})
