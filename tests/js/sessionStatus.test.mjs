// SCRUM-514: resources/js/Support/sessionStatus.js -- run with `npm run test:js`.
import { describe, it } from 'node:test'
import assert from 'node:assert/strict'
import { isRunning, othersOnline, sessionActionGates, sessionPhase } from '../../resources/js/Support/sessionStatus.js'

const now = new Date('2026-12-13T12:00:00Z')
const window = (startMinutes, endMinutes, status = 'PENDING') => ({
    status,
    startTime: new Date(now.getTime() + startMinutes * 60000).toISOString(),
    endTime: new Date(now.getTime() + endMinutes * 60000).toISOString(),
})

describe('sessionPhase', () => {
    it('counts down to the start, rounding up', () => {
        assert.deepEqual(sessionPhase(window(12, 72), now), { phase: 'upcoming', minutes: 12 })
        assert.deepEqual(sessionPhase(window(0.5, 60), now), { phase: 'upcoming', minutes: 1 })
    })

    it('is live once someone has started it, ready until then -- counting the minutes left, rounded down', () => {
        assert.deepEqual(sessionPhase(window(-10, 18.7, 'IN_SESSION'), now), { phase: 'live', minutes: 18 })
        assert.deepEqual(sessionPhase(window(-10, 18, 'IN_SESSION_CONFIRMATION'), now), { phase: 'live', minutes: 18 })
        assert.deepEqual(sessionPhase(window(-10, 18, 'PENDING'), now), { phase: 'ready', minutes: 18 })
    })

    it('counts the minutes past the end, never negative', () => {
        assert.deepEqual(sessionPhase(window(-65, -5, 'IN_SESSION'), now), { phase: 'over', minutes: 5 })
        assert.deepEqual(sessionPhase(window(-40966, -40906, 'HELD_CONFIRMATION'), now), { phase: 'over', minutes: 40906 })
    })

    it('shows nothing for a finished session, or without times', () => {
        for (const status of ['HELD', 'ABANDONED', 'FAILED']) assert.equal(sessionPhase(window(-10, 10, status), now).phase, 'finished')
        assert.equal(sessionPhase({ status: 'PENDING' }, now).phase, 'finished')
        assert.equal(sessionPhase(undefined, now).phase, 'finished')
    })

    it('is running only while live or over', () => {
        assert.deepEqual(['upcoming', 'ready', 'live', 'over', 'finished'].filter(isRunning), ['live', 'over'])
    })
})

describe('sessionActionGates', () => {
    const session = (status, updatedById = null, type = 'ONLINE') => ({ status, updatedById, type })
    const base = { userId: 7, isInSession: true, isParticipant: true }

    it('lets a participant start a pending session, or confirm one the other side started, before its end', () => {
        assert.equal(sessionActionGates({ ...base, session: session('PENDING'), minutesToEnd: 30 }).canStart, true)
        assert.equal(sessionActionGates({ ...base, session: session('IN_SESSION_CONFIRMATION', 9), minutesToEnd: 30 }).canStart, true)
        // Not one they started themselves, not after its end, not while paused.
        assert.equal(sessionActionGates({ ...base, session: session('IN_SESSION_CONFIRMATION', 7), minutesToEnd: 30 }).canStart, false)
        assert.equal(sessionActionGates({ ...base, session: session('PENDING'), minutesToEnd: -1 }).canStart, false)
        assert.equal(sessionActionGates({ ...base, session: session('PENDING'), minutesToEnd: 30, accessPaused: true }).canStart, false)
        assert.equal(sessionActionGates({ ...base, session: session('IN_SESSION'), minutesToEnd: 30 }).canStart, false)
    })

    it('lets them abandon it before its end, while it is due', () => {
        assert.equal(sessionActionGates({ ...base, session: session('IN_SESSION'), minutesToEnd: 30 }).canAbandon, true)
        assert.equal(sessionActionGates({ ...base, session: session('IN_SESSION'), minutesToEnd: -1 }).canAbandon, false)
        assert.equal(sessionActionGates({ ...base, isInSession: false, session: session('PENDING'), minutesToEnd: 30 }).canAbandon, false)
        assert.equal(sessionActionGates({ ...base, session: session('HELD_CONFIRMATION', 9), minutesToEnd: 30 }).canAbandon, false)
    })

    it('lets them end it after its end -- running, or confirming the other side', () => {
        assert.equal(sessionActionGates({ ...base, session: session('IN_SESSION'), minutesToEnd: -2 }).canEnd, true)
        assert.equal(sessionActionGates({ ...base, session: session('HELD_CONFIRMATION', 9), minutesToEnd: -2 }).canEnd, true)
        assert.equal(sessionActionGates({ ...base, session: session('HELD_CONFIRMATION', 7), minutesToEnd: -2 }).canEnd, false)
        assert.equal(sessionActionGates({ ...base, session: session('IN_SESSION'), minutesToEnd: 5 }).canEnd, false)
        assert.equal(sessionActionGates({ ...base, session: session('PENDING'), minutesToEnd: -2 }).canEnd, false)
    })

    it('offers video in a started online session, except to a group minor without consent', () => {
        assert.equal(sessionActionGates({ ...base, session: session('IN_SESSION') }).canJoinVideo, true)
        assert.equal(sessionActionGates({ ...base, session: session('IN_SESSION', null, 'IN_PERSON') }).canJoinVideo, false)
        assert.equal(sessionActionGates({ ...base, session: session('PENDING') }).canJoinVideo, false)
        assert.equal(sessionActionGates({ ...base, isParticipant: false, session: session('IN_SESSION') }).canJoinVideo, false)
        assert.equal(sessionActionGates({ ...base, accessPaused: true, session: session('IN_SESSION') }).canJoinVideo, false)

        const minor = sessionActionGates({ ...base, therapyType: 'group', needsGuardianVideoConsent: true, session: session('IN_SESSION') })
        assert.deepEqual([minor.canJoinVideo, minor.videoNeedsConsent], [false, true])
        // The consent rule is a group one.
        assert.equal(sessionActionGates({ ...base, needsGuardianVideoConsent: true, session: session('IN_SESSION') }).canJoinVideo, true)
    })

    it('gives nothing without a session', () => {
        assert.deepEqual(sessionActionGates({ ...base, minutesToEnd: 30 }), { canStart: false, canAbandon: false, canEnd: false, canJoinVideo: false, videoNeedsConsent: false })
    })
})

describe('othersOnline', () => {
    it('lists everyone online but this browser, once each, as the channel named them', () => {
        const people = [
            { id: 'a', name: 'Dr Sarah', isMe: false },
            { id: 'me', name: 'Ama', isMe: true },
            { id: 'b', name: 'Client (Anonymous User)', isMe: false },
            { id: 'a', name: 'Dr Sarah', isMe: false },
        ]
        assert.deepEqual(othersOnline(people).map((p) => p.name), ['Dr Sarah', 'Client (Anonymous User)'])
        assert.deepEqual(othersOnline(null), [])
    })
})
