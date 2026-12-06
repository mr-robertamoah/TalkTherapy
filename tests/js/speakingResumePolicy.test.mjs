// SCRUM-498 (TT-3.3-follow-up-1c): resources/js/Video/speakingResumePolicy.js -- run with `npm run test:js`.
import { describe, it } from 'node:test'
import assert from 'node:assert/strict'
import {
    CARRIED_FLOOR_MEDIA,
    RESUME_APPLY,
    RESUME_FAILED,
    RESUME_LISTEN,
    RESUME_RETRY,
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

describe('resumeAnswerCurrent (the sequence guard)', () => {
    it('acts on an answer for the join that asked, with no revoke since', () => {
        assert.equal(resumeAnswerCurrent({ joinBefore: 3, joinAfter: 3, revokesBefore: 1, revokesAfter: 1 }), true)
    })

    it('drops an answer that arrives after a newer join, rejoin, drop or leave', () => {
        assert.equal(resumeAnswerCurrent({ joinBefore: 3, joinAfter: 4, revokesBefore: 0, revokesAfter: 0 }), false)
    })

    it('drops a success that arrives after one of our own revokes', () => {
        assert.equal(resumeAnswerCurrent({ joinBefore: 3, joinAfter: 3, revokesBefore: 0, revokesAfter: 1 }), false)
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

    it('a carried floor always comes back muted with the camera off', () => {
        assert.deepEqual({ ...CARRIED_FLOOR_MEDIA }, { muted: true, cameraOn: false })
        assert.equal(Object.isFrozen(CARRIED_FLOOR_MEDIA), true)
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
