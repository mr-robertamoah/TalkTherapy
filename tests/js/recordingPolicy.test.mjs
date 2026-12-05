// SCRUM-492 (TT-3.4e): resources/js/Video/recordingPolicy.js -- run with `npm run test:js`.
import { describe, it } from 'node:test'
import assert from 'node:assert/strict'
import {
    acceptsBroadcast,
    acceptsSnapshot,
    agreeFailure,
    askFailure,
    consentPromptFor,
    consentWordingUsable,
    createDismissedRequests,
    dismissedRequestFor,
    indicatorFor,
    normalizeRecordingState,
    showAskControl,
    showWithdrawControl,
    stateAfterBroadcast,
    wantsPeriodicResync,
    withdrawFailure,
    withdrawKind,
} from '../../resources/js/Video/recordingPolicy.js'

const IDLE = { status: 'not_recording', version: 0, canAsk: false, canWithdraw: false, askAgainInSeconds: null, pendingConsent: null }

function memoryStorage(initial = {}) {
    const data = { ...initial }

    return {
        data,
        getItem: (key) => (Object.hasOwn(data, key) ? data[key] : null),
        setItem: (key, value) => { data[key] = String(value) },
        removeItem: (key) => { delete data[key] },
    }
}

describe('normalizeRecordingState', () => {
    it('reads the join payload / state endpoint shape', () => {
        assert.deepEqual(normalizeRecordingState({
            status: 'requested', version: 3, canAsk: true, canWithdraw: true, askAgainInSeconds: 42,
            pendingConsent: { recordingId: 12, wordingVersion: '2026-12-04', retentionDays: 30 },
        }), {
            status: 'requested', version: 3, canAsk: true, canWithdraw: true, askAgainInSeconds: 42,
            pendingConsent: { recordingId: 12, wordingVersion: '2026-12-04', retentionDays: 30 },
        })
    })

    it('reads nothing, or anything unexpected, as nothing to show', () => {
        assert.deepEqual(normalizeRecordingState(null), IDLE)
        assert.deepEqual(normalizeRecordingState(undefined), IDLE)
        assert.deepEqual(normalizeRecordingState({ status: 'RECORDING', version: -1, canAsk: 'yes', canWithdraw: 1, askAgainInSeconds: -3, pendingConsent: { recordingId: 'x' } }), IDLE)
        assert.equal(normalizeRecordingState({ askAgainInSeconds: '1.5' }).askAgainInSeconds, null)
    })

    it('keeps a pending request whose wording version or days are missing, without them', () => {
        assert.deepEqual(normalizeRecordingState({ status: 'requested', version: 1, pendingConsent: { recordingId: 5 } }).pendingConsent,
            { recordingId: 5, wordingVersion: '', retentionDays: null })
    })
})

describe('versions', () => {
    it('takes a broadcast only when it is newer than the last version seen', () => {
        assert.equal(acceptsBroadcast(-1, { status: 'requested', version: 0 }), true)
        assert.equal(acceptsBroadcast(2, { status: 'recording', version: 3 }), true)
        assert.equal(acceptsBroadcast(3, { status: 'recording', version: 3 }), false)
        assert.equal(acceptsBroadcast(3, { status: 'not_recording', version: 2 }), false)
    })

    it('drops a broadcast with an unknown status or no usable version', () => {
        assert.equal(acceptsBroadcast(0, { status: 'declined', version: 5 }), false)
        assert.equal(acceptsBroadcast(0, { status: 'recording' }), false)
        assert.equal(acceptsBroadcast(0, { status: 'recording', version: '1.5' }), false)
        assert.equal(acceptsBroadcast(0, null), false)
    })

    it('takes a snapshot at the same version (its other fields may have changed), never an older one', () => {
        assert.equal(acceptsSnapshot(-1, { version: 0 }), true)
        assert.equal(acceptsSnapshot(4, { version: 4 }), true)
        assert.equal(acceptsSnapshot(4, { version: 3 }), false)
    })
})

describe('the indicator', () => {
    it('shows recording if the server or the provider says so', () => {
        assert.equal(indicatorFor({ status: 'recording' }), 'recording')
        assert.equal(indicatorFor({ status: 'not_recording', providerRecording: true }), 'recording')
        assert.equal(indicatorFor({ status: 'requested', providerRecording: true }), 'recording')
    })

    it('shows the asking state, and nothing when not recording', () => {
        assert.equal(indicatorFor({ status: 'requested' }), 'requested')
        assert.equal(indicatorFor({ status: 'not_recording' }), null)
    })
})

describe('controls', () => {
    it('offers "Ask to record" only with canAsk and nothing asked for or running', () => {
        assert.equal(showAskControl({ ...IDLE, canAsk: true }), true)
        assert.equal(showAskControl({ ...IDLE, canAsk: true, status: 'requested' }), false)
        assert.equal(showAskControl({ ...IDLE, canAsk: true, status: 'recording' }), false)
        assert.equal(showAskControl(IDLE), false)
    })

    it('offers withdraw only when the server says there is something to withdraw from', () => {
        assert.equal(showWithdrawControl({ ...IDLE, canWithdraw: true }), true)
        assert.equal(showWithdrawControl({ ...IDLE, status: 'recording' }), false)
    })

    it('maps failures to calm codes', () => {
        const error = (status, data = {}) => ({ response: { status, data } })
        assert.equal(askFailure(error(409, { code: 'recording_in_progress' })), 'in_progress')
        assert.equal(askFailure(error(409)), 'ask_failed')
        assert.equal(askFailure(error(429)), 'too_many')
        assert.equal(askFailure(error(422)), 'ask_failed')
        assert.equal(askFailure(new Error('network')), 'ask_failed')
        assert.equal(agreeFailure(error(409)), 'no_longer_open')
        assert.equal(agreeFailure(error(422)), 'agree_failed')
        assert.equal(withdrawFailure(error(429)), 'too_many')
        assert.equal(withdrawFailure(error(500)), 'withdraw_failed')
    })
})

describe('"Don\'t record" is remembered here only', () => {
    const pending = { recordingId: 7, wordingVersion: '2026-12-04', retentionDays: 30 }

    it('hides the prompt for a dismissed request, not for a new one', () => {
        const dismissed = createDismissedRequests(memoryStorage(), 1)
        const state = { ...IDLE, status: 'requested', pendingConsent: pending }

        assert.deepEqual(consentPromptFor(state, dismissed.has), pending)
        dismissed.add(7)
        assert.equal(consentPromptFor(state, dismissed.has), null)
        assert.deepEqual(consentPromptFor({ ...state, pendingConsent: { ...pending, recordingId: 8 } }, dismissed.has), { ...pending, recordingId: 8 })
        assert.equal(consentPromptFor(IDLE, dismissed.has), null)
    })

    it('survives a reload in the same tab, per session', () => {
        const storage = memoryStorage()
        createDismissedRequests(storage, 1).add(7)

        assert.equal(createDismissedRequests(storage, 1).has(7), true)
        assert.equal(createDismissedRequests(storage, 2).has(7), false)
    })

    it('forgets a request once the server stops listing it', () => {
        const storage = memoryStorage()
        const dismissed = createDismissedRequests(storage, 1)
        dismissed.add(7)

        dismissed.retainOnly(7)
        assert.equal(dismissed.has(7), true)
        dismissed.retainOnly(null)
        assert.equal(dismissed.has(7), false)
        assert.deepEqual(storage.data, {})
    })

    it('works in memory when storage is missing, blocked or holds junk', () => {
        const throwing = { getItem: () => { throw new Error('blocked') }, setItem: () => { throw new Error('blocked') }, removeItem: () => {} }
        for (const storage of [null, throwing, memoryStorage({ 'tt.recording.dismissed.1': '{nope' })]) {
            const dismissed = createDismissedRequests(storage, 1)
            dismissed.add(7)
            assert.equal(dismissed.has(7), true)
        }
        assert.equal(createDismissedRequests(memoryStorage({ 'tt.recording.dismissed.1': '["7", 8]' }), 1).has(7), false)
    })
})

describe('review fixes', () => {
    const pending = { recordingId: 7, wordingVersion: '2026-12-04', retentionDays: 30 }
    const asked = { ...IDLE, status: 'requested', canAsk: true, canWithdraw: true, pendingConsent: pending }

    it('a not_recording broadcast drops the prompt and the ask button until the refresh', () => {
        assert.deepEqual(stateAfterBroadcast(asked, 'not_recording'), { ...asked, status: 'not_recording', canAsk: false, pendingConsent: null })
        assert.deepEqual(stateAfterBroadcast(asked, 'recording'), { ...asked, status: 'recording' })
    })

    it('re-reads periodically only while something is asked for or recording', () => {
        assert.equal(wantsPeriodicResync({ status: 'requested' }), true)
        assert.equal(wantsPeriodicResync({ status: 'recording' }), true)
        assert.equal(wantsPeriodicResync({ status: 'not_recording' }), false)
    })

    it('hides a request just agreed to, and offers to reopen one closed by mistake', () => {
        const none = () => false
        const seven = (id) => id === 7
        assert.equal(consentPromptFor(asked, none, seven), null)
        assert.deepEqual(dismissedRequestFor(asked, seven, none), pending)
        assert.equal(dismissedRequestFor(asked, none, none), null)
        assert.equal(dismissedRequestFor(asked, seven, seven), null)
        assert.equal(dismissedRequestFor(IDLE, seven, none), null)
    })

    it('a dismissed request can be put back', () => {
        const dismissed = createDismissedRequests(null, 1)
        dismissed.add(7)
        dismissed.remove(7)
        assert.equal(dismissed.has(7), false)
    })

    it('agrees only with the whole wording on screen', () => {
        const known = ['2026-12-04']
        assert.equal(consentWordingUsable(pending, known), true)
        assert.equal(consentWordingUsable({ ...pending, wordingVersion: '2027-01-01' }, known), false)
        assert.equal(consentWordingUsable({ ...pending, retentionDays: null }, known), false)
        assert.equal(consentWordingUsable(null, known), false)
    })

    it('no withdraw while this person still has their own answer to give', () => {
        assert.equal(showWithdrawControl(asked, true), false)
        assert.equal(showWithdrawControl(asked, false), true)
    })

    it('words withdraw as stopping while something is going on, deleting otherwise', () => {
        assert.equal(withdrawKind({ status: 'recording' }), 'stop')
        assert.equal(withdrawKind({ status: 'requested' }), 'stop')
        assert.equal(withdrawKind({ status: 'not_recording' }), 'delete')
    })

    it('a changed wording is its own failure', () => {
        assert.equal(agreeFailure({ response: { status: 409, data: { code: 'wording_changed' } } }), 'wording_changed')
    })
})
