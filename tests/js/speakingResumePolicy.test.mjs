// SCRUM-498 (TT-3.3-follow-up-1c): resources/js/Video/speakingResumePolicy.js -- run with `npm run test:js`.
import { describe, it } from 'node:test'
import assert from 'node:assert/strict'
import {
    RESUME_APPLY,
    RESUME_FAILED,
    RESUME_LISTEN,
    RESUME_RETRY,
    carriedIdleRemaining,
    idleClockStart,
    listenOnlyCapabilities,
    mayRaiseHand,
    resumeAnswerCurrent,
    resumeOutcome,
    resumedCapabilities,
} from '../../resources/js/Video/speakingResumePolicy.js'

const NEUTRAL = { canSendAudio: false, canSendVideo: false, speakingGrantIdleRemaining: null }
const MEMBER = { receiveOnly: true, canSendAudio: false, canSendVideo: false, canRaiseHand: false, speakingNote: null, speakingGrantCarried: true }

describe('resumeOutcome', () => {
    it('gives the floor back only for a 2xx that says canSendAudio true', () => {
        assert.equal(resumeOutcome({ httpStatus: 200, data: { canSendAudio: true, canSendVideo: true, speakingGrantIdleRemaining: 240 } }), RESUME_APPLY)
        assert.equal(resumeOutcome({ httpStatus: 200, data: { canSendAudio: true, canSendVideo: false } }), RESUME_APPLY)
    })

    it('treats the neutral no-op like nothing carried -- listen, no notice', () => {
        assert.equal(resumeOutcome({ httpStatus: 200, data: NEUTRAL }), RESUME_LISTEN)
        assert.equal(resumeOutcome({ httpStatus: 200, data: null }), RESUME_LISTEN)
        // Only a real `true` counts.
        assert.equal(resumeOutcome({ httpStatus: 200, data: { canSendAudio: 'yes' } }), RESUME_LISTEN)
    })

    it('retries a busy join lock (409) once, then listens', () => {
        assert.equal(resumeOutcome({ httpStatus: 409 }), RESUME_RETRY)
        assert.equal(resumeOutcome({ httpStatus: 409, retried: true }), RESUME_LISTEN)
    })

    it('tells a provider failure (502), even on the retry', () => {
        assert.equal(resumeOutcome({ httpStatus: 502 }), RESUME_FAILED)
        assert.equal(resumeOutcome({ httpStatus: 502, retried: true }), RESUME_FAILED)
    })

    it('listens on anything else: no response, a throttle, other errors', () => {
        for (const httpStatus of [null, 401, 403, 404, 419, 422, 429, 500, 503]) {
            assert.equal(resumeOutcome({ httpStatus }), RESUME_LISTEN, `status ${httpStatus}`)
        }
        assert.equal(resumeOutcome(), RESUME_LISTEN)
    })
})

describe('resumeAnswerCurrent (the revoke guard)', () => {
    it('applies a success when none of our own revokes arrived meanwhile', () => {
        assert.equal(resumeAnswerCurrent({ revokesBefore: 1, revokesAfter: 1 }), true)
        assert.equal(resumeAnswerCurrent(), true)
    })

    it('drops a success that arrives after one of our own revokes', () => {
        assert.equal(resumeAnswerCurrent({ revokesBefore: 0, revokesAfter: 1 }), false)
    })
})

describe('carriedIdleRemaining (only the grant broadcast arrived)', () => {
    it('counts down from the join payload\'s remaining time', () => {
        assert.equal(carriedIdleRemaining({ remainingSeconds: 288, receivedAt: 10_000, now: 10_000 }), 288)
        assert.equal(carriedIdleRemaining({ remainingSeconds: 288, receivedAt: 10_000, now: 18_000 }), 280)
    })

    it('never goes below zero, nor up for a clock that went backwards', () => {
        assert.equal(carriedIdleRemaining({ remainingSeconds: 5, receivedAt: 0, now: 60_000 }), 0)
        assert.equal(carriedIdleRemaining({ remainingSeconds: 5, receivedAt: 60_000, now: 0 }), 5)
    })

    it('is null when the payload gave no time (a full countdown then)', () => {
        assert.equal(carriedIdleRemaining({ remainingSeconds: null, receivedAt: 0, now: 0 }), null)
        assert.equal(carriedIdleRemaining({ receivedAt: 0, now: 0 }), null)
        assert.equal(carriedIdleRemaining(), null)
    })
})

describe('capabilities after the resume', () => {
    it('a given-back floor: audio, video as the server says, raise hand as for a live grant', () => {
        assert.deepEqual(resumedCapabilities(MEMBER, { canSendAudio: true, canSendVideo: true }), {
            ...MEMBER, canSendAudio: true, canSendVideo: true, canRaiseHand: true,
        })
        // Anonymous: audio only.
        assert.equal(resumedCapabilities(MEMBER, { canSendAudio: true, canSendVideo: false }).canSendVideo, false)
        assert.equal(resumedCapabilities(MEMBER, { canSendAudio: true }).canSendVideo, false)
    })

    it('a refusal or failure: listen-only, raise hand offered as for a join that carried nothing', () => {
        assert.deepEqual(listenOnlyCapabilities(MEMBER), { ...MEMBER, canSendAudio: false, canSendVideo: false, canRaiseHand: true })
    })

    it('never offers raise hand where the join would not (a speaking note, or not receive-only)', () => {
        const minor = { ...MEMBER, speakingNote: 'Your guardian has chosen watch and listen only.' }
        assert.equal(listenOnlyCapabilities(minor).canRaiseHand, false)
        assert.equal(mayRaiseHand({ ...MEMBER, receiveOnly: false }), false)
        assert.equal(mayRaiseHand(null), false)
    })
})

describe('idleClockStart', () => {
    const now = 1_000_000

    it('backdates the last activity so the countdown matches the server', () => {
        // 300 s timeout, 240 s left -> 60 s already used.
        assert.equal(idleClockStart({ now, timeoutSeconds: 300, remainingSeconds: 240 }), now - 60_000)
        assert.equal(idleClockStart({ now, timeoutSeconds: 300, remainingSeconds: 300 }), now)
        assert.equal(idleClockStart({ now, timeoutSeconds: 300, remainingSeconds: 0 }), now - 300_000)
    })

    it('clamps to the timeout', () => {
        assert.equal(idleClockStart({ now, timeoutSeconds: 300, remainingSeconds: 900 }), now)
        assert.equal(idleClockStart({ now, timeoutSeconds: 300, remainingSeconds: -5 }), now - 300_000)
    })

    it('starts a full countdown when nothing usable was given (a live grant)', () => {
        assert.equal(idleClockStart({ now, timeoutSeconds: 300 }), now)
        assert.equal(idleClockStart({ now, timeoutSeconds: 300, remainingSeconds: null }), now)
        assert.equal(idleClockStart({ now, timeoutSeconds: 300, remainingSeconds: 'soon' }), now)
        assert.equal(idleClockStart({ now, timeoutSeconds: 0, remainingSeconds: 10 }), now)
    })
})
