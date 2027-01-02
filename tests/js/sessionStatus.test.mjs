// SCRUM-514: resources/js/Support/sessionStatus.js -- run with `npm run test:js`.
import { describe, it } from 'node:test'
import assert from 'node:assert/strict'
import { confirmsOtherSide, isActiveSession, isRunning, othersOnline, scheduleWordKeys, sessionActionGates, sessionBarLayout, sessionEndNotice, sessionPhase } from '../../resources/js/Support/sessionStatus.js'

const now = new Date('2026-12-13T12:00:00Z')
const at = (minutes) => new Date(now.getTime() + minutes * 60000).toISOString()
const window = (startMinutes, endMinutes, status = 'PENDING') => ({ status, startTime: at(startMinutes), endTime: at(endMinutes) })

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

    it('runs over only when it was started -- counting the minutes past the end, never negative', () => {
        assert.deepEqual(sessionPhase(window(-65, -5, 'IN_SESSION'), now), { phase: 'over', minutes: 5 })
        assert.deepEqual(sessionPhase(window(-40966, -40906, 'HELD_CONFIRMATION'), now), { phase: 'over', minutes: 40906 })
    })

    it('is missed when it was never started and its end has passed (sessions and discussions alike)', () => {
        assert.deepEqual(sessionPhase(window(-65, -5, 'PENDING'), now), { phase: 'missed', minutes: 5 })
        assert.deepEqual(sessionPhase(window(-3000, -2940), now), { phase: 'missed', minutes: 2940 })
        assert.equal(isRunning(sessionPhase(window(-65, -5), now).phase), false)
    })

    it('shows nothing for a finished session, or without times', () => {
        for (const status of ['HELD', 'ABANDONED', 'FAILED']) assert.equal(sessionPhase(window(-10, 10, status), now).phase, 'finished')
        assert.equal(sessionPhase({ status: 'PENDING' }, now).phase, 'finished')
        assert.equal(sessionPhase({ status: 'PENDING', startTime: 'nope', endTime: 'nope' }, now).phase, 'finished')
        assert.equal(sessionPhase(undefined, now).phase, 'finished')
    })

    it('is running only while live or over', () => {
        assert.deepEqual(['upcoming', 'ready', 'live', 'over', 'missed', 'finished'].filter(isRunning), ['live', 'over'])
    })
})

describe('sessionActionGates (from the wall clock)', () => {
    // A session ending `end` minutes from now, started 60 minutes before that unless said otherwise.
    const session = (status, end, { updatedById = null, viewerConfirms = undefined, type = 'ONLINE', start = end - 60, viewerActsAsAdmin = undefined } = {}) => ({ status, updatedById, viewerConfirms, type, viewerActsAsAdmin, startTime: at(start), endTime: at(end) })
    const gates = (s, extra = {}) => sessionActionGates({ userId: 7, isParticipant: true, now, session: s, ...extra })

    it('lets a participant start a pending session, or confirm one someone else started, before its end', () => {
        assert.equal(gates(session('PENDING', 30)).canStart, true)
        assert.equal(gates(session('IN_SESSION_CONFIRMATION', 30, { updatedById: 9 })).canStart, true)
        // Not one they started themselves, not after its end, not while paused, not once running.
        assert.equal(gates(session('IN_SESSION_CONFIRMATION', 30, { updatedById: 7 })).canStart, false)
        assert.equal(gates(session('PENDING', -1)).canStart, false)
        assert.equal(gates(session('PENDING', 30), { accessPaused: true }).canStart, false)
        assert.equal(gates(session('IN_SESSION', 30)).canStart, false)
    })

    it('lets them abandon it before its end once it is due (started, or starting within 5 minutes)', () => {
        // SCRUM-559: before half its booked time has passed (this one: 10 of 60 minutes in).
        assert.equal(gates(session('IN_SESSION', 50)).canAbandon, true)
        assert.equal(gates(session('PENDING', 63, { start: 3 })).canAbandon, true)
        assert.equal(gates(session('PENDING', 70, { start: 10 })).canAbandon, false)
        assert.equal(gates(session('IN_SESSION', -1)).canAbandon, false)
        assert.equal(gates(session('HELD_CONFIRMATION', 30, { updatedById: 9 })).canAbandon, false)
    })

    // SCRUM-559: the server refuses a participant's abandon of a running session once half the booked time has passed (now >=
    // the midpoint).
    it('stops a participant abandoning it at half its booked time, and says why', () => {
        // 60 minutes, 29 in: still abandonable; exactly 30 in, and 45 in: not, with the reason.
        assert.deepEqual([gates(session('IN_SESSION', 31)).canAbandon, gates(session('IN_SESSION', 31)).abandonClosedAtHalfway], [true, false])
        for (const end of [30, 15]) {
            const g = gates(session('IN_SESSION', end))
            assert.deepEqual([g.canAbandon, g.abandonClosedAtHalfway], [false, true])
        }
        // One not yet running stays open to abandon until its end (nothing has happened to bill).
        assert.deepEqual([gates(session('IN_SESSION_CONFIRMATION', 15, { updatedById: 9 })).canAbandon, gates(session('IN_SESSION_CONFIRMATION', 15, { updatedById: 9 })).abandonClosedAtHalfway], [true, false])
        assert.deepEqual([gates(session('PENDING', 15)).canAbandon, gates(session('PENDING', 15)).abandonClosedAtHalfway], [true, false])
        // No reason once abandoning is out for another reason (past its end), nor for an administrator, who still can.
        assert.equal(gates(session('IN_SESSION', -1)).abandonClosedAtHalfway, false)
        const admin = gates(session('IN_SESSION', 15, { viewerActsAsAdmin: true }))
        assert.deepEqual([admin.canAbandon, admin.abandonClosedAtHalfway], [true, false])
    })

    // SCRUM-605: a paid session the viewer can't see (contentGated) offers them no status change at all.
    it('offers no start, abandon or end on a session the viewer cannot see', () => {
        const gated = { contentGated: true }
        for (const [status, end, extra] of [['PENDING', 50, {}], ['IN_SESSION', 50, {}], ['IN_SESSION', -5, {}], ['HELD_CONFIRMATION', -5, { updatedById: 9 }], ['IN_SESSION_CONFIRMATION', 50, { updatedById: 9 }]]) {
            const open = gates(session(status, end, extra))
            const closed = gates({ ...session(status, end, extra), ...gated })
            assert.equal(open.canStart || open.canAbandon || open.canEnd, true, status)
            assert.deepEqual([closed.canStart, closed.canAbandon, closed.canEnd, closed.abandonClosedAtHalfway], [false, false, false, false], status)
        }
    })

    // SCRUM-556: the server lets only an administrator abandon a session past its end, or one waiting for its end to be
    // confirmed (how one closes a session whose 1:1 counsellor was suspended mid-way). Never a finished one.
    // SCRUM-587: "an administrator" is the server's viewerActsAsAdmin on the session -- false for one who is its client.
    it('lets an administrator abandon it after its end, or while its end waits to be confirmed', () => {
        const admin = { viewerActsAsAdmin: true }
        assert.equal(gates(session('IN_SESSION', -30, admin)).canAbandon, true)
        assert.equal(gates(session('HELD_CONFIRMATION', -30, { updatedById: 9, ...admin })).canAbandon, true)
        assert.equal(gates(session('HELD_CONFIRMATION', 30, { updatedById: 9, ...admin })).canAbandon, true)
        assert.equal(gates(session('IN_SESSION', 30, admin)).canAbandon, true)
        assert.equal(gates(session('HELD', -30, admin)).canAbandon, false)
        assert.equal(gates(session('PENDING', 70, { start: 10, ...admin })).canAbandon, false)
        assert.equal(gates(session('HELD_CONFIRMATION', -30, { updatedById: 9 })).canAbandon, false)
    })

    // SCRUM-558 (M5): "Something's wrong with this session" -- only by the server's word, only while its end waits.
    it('offers a concern about the end only when the server says so, while it waits for its end', () => {
        const waiting = { ...session('HELD_CONFIRMATION', -30, { updatedById: 9 }), viewerMayDispute: true }
        assert.equal(gates(waiting).canDispute, true)
        assert.equal(gates({ ...waiting, viewerMayDispute: false }).canDispute, false)
        assert.equal(gates({ ...session('IN_SESSION', -30), viewerMayDispute: true }).canDispute, false)
        const layout = sessionBarLayout(gates(waiting), { labels: { end: 'End', dispute: 'Something is wrong' } })
        assert.ok(layout.menu.some((item) => item.key === 'dispute'))
    })

    it('treats an administrator the server says is involved (viewerActsAsAdmin false) like any participant', () => {
        const involved = { viewerActsAsAdmin: false }
        assert.equal(gates(session('IN_SESSION', -30, involved)).canAbandon, false)
        assert.equal(gates(session('HELD_CONFIRMATION', -30, { updatedById: 9, ...involved })).canAbandon, false)
        assert.equal(gates(session('IN_SESSION', 50, involved)).canAbandon, true)
        assert.equal(gates(session('IN_SESSION', -30), { isAdmin: true }).canAbandon, false)
    })

    it('lets them end it after its end -- running, or confirming someone else ended it', () => {
        assert.equal(gates(session('IN_SESSION', -2)).canEnd, true)
        assert.equal(gates(session('HELD_CONFIRMATION', -2, { updatedById: 9 })).canEnd, true)
        assert.equal(gates(session('HELD_CONFIRMATION', -2, { updatedById: 7 })).canEnd, false)
        assert.equal(gates(session('IN_SESSION', 5)).canEnd, false)
        assert.equal(gates(session('PENDING', -2)).canEnd, false)
    })

    // Security LOW-1: ending finalises a session as held, and held is billed -- never one that was only half started.
    it('never lets them end a session nobody confirmed as started', () => {
        assert.equal(gates(session('IN_SESSION_CONFIRMATION', -2, { updatedById: 9 })).canEnd, false)
        assert.equal(gates(session('IN_SESSION_CONFIRMATION', -2, { updatedById: 7 })).canEnd, false)
    })

    it('follows the clock it is given, not a counter', () => {
        // A 90-second session half a minute in: abandonable now; three minutes later past its end, so ended instead.
        const s = session('IN_SESSION', 1, { start: -0.5 })
        assert.deepEqual([gates(s).canAbandon, gates(s).canEnd], [true, false])
        const later = new Date(now.getTime() + 3 * 60000)
        assert.deepEqual([gates(s, { now: later }).canAbandon, gates(s, { now: later }).canEnd], [false, true])
    })

    it('offers video in a started online session, except to a group minor without consent', () => {
        assert.equal(gates(session('IN_SESSION', 30)).canJoinVideo, true)
        assert.equal(gates(session('IN_SESSION', 30, { type: 'IN_PERSON' })).canJoinVideo, false)
        assert.equal(gates(session('PENDING', 30)).canJoinVideo, false)
        assert.equal(gates(session('IN_SESSION', 30), { isParticipant: false }).canJoinVideo, false)
        assert.equal(gates(session('IN_SESSION', 30), { accessPaused: true }).canJoinVideo, false)

        const minor = gates(session('IN_SESSION', 30), { therapyType: 'group', needsGuardianVideoConsent: true })
        assert.deepEqual([minor.canJoinVideo, minor.videoNeedsConsent], [false, true])
        // The consent rule is a group one.
        assert.equal(gates(session('IN_SESSION', 30), { needsGuardianVideoConsent: true }).canJoinVideo, true)
    })

    // Session-join fixes: a member who hasn't paid for a gated session is refused the call (402) -- never offered it.
    it('offers no video in a session whose content is gated', () => {
        const gated = gates({ ...session('IN_SESSION_CONFIRMATION', 30), contentGated: true })
        assert.deepEqual([gated.canJoinVideo, gated.videoNeedsConsent, gated.joinConfirmsStart], [false, false, false])
        assert.equal(gates({ ...session('IN_SESSION', 30), contentGated: true }, { therapyType: 'group', needsGuardianVideoConsent: true }).videoNeedsConsent, false)
    })

    // SCRUM-539: confirming someone's start or end is the server's call per viewer (viewerConfirms) -- in a group never a
    // second member, and a group's creator counsellor (not in the counsellors list) too.
    it('offers confirming a start only when the server says this viewer may', () => {
        // A member asked (masked, or another member): the server says no to another member, yes to the counsellor.
        assert.equal(gates(session('IN_SESSION_CONFIRMATION', 30, { updatedById: null, viewerConfirms: false }), { therapyType: 'group' }).canStart, false)
        assert.equal(gates(session('IN_SESSION_CONFIRMATION', 30, { updatedById: null, viewerConfirms: true }), { therapyType: 'group' }).canStart, true)
        // The flag wins over "not this viewer" both ways.
        assert.equal(gates(session('IN_SESSION_CONFIRMATION', 30, { updatedById: 9, viewerConfirms: false })).canStart, false)
        assert.equal(gates(session('IN_SESSION_CONFIRMATION', 30, { updatedById: 9, viewerConfirms: true })).canStart, true)
        // Starting a pending session is anyone's (the flag is null then).
        assert.equal(gates(session('PENDING', 30, { viewerConfirms: null }), { therapyType: 'group' }).canStart, true)
    })

    it('offers confirming an end only when the server says this viewer may, never while paused', () => {
        assert.equal(gates(session('HELD_CONFIRMATION', -2, { updatedById: null, viewerConfirms: false })).canEnd, false)
        assert.equal(gates(session('HELD_CONFIRMATION', -2, { updatedById: null, viewerConfirms: true })).canEnd, true)
        assert.equal(gates(session('HELD_CONFIRMATION', -2, { updatedById: null, viewerConfirms: true }), { accessPaused: true }).canEnd, false)
        // A running session is ended by either side -- but not while paused (security M1: ending is billed).
        assert.equal(gates(session('IN_SESSION', -2)).canEnd, true)
        assert.equal(gates(session('IN_SESSION', -2), { accessPaused: true }).canEnd, false)
    })

    it('gives nothing without a session', () => {
        assert.deepEqual(gates(null), { canStart: false, canAbandon: false, abandonClosedAtHalfway: false, canEnd: false, canDispute: false, canJoinVideo: false, videoNeedsConsent: false, joinConfirmsStart: false })
    })

    // SCRUM-557: joining a start waiting on this viewer confirms it (the server's JoinVideoSessionAction), so the join says so.
    it('says joining starts the session only for whoever is asked to confirm its start', () => {
        assert.equal(gates(session('IN_SESSION_CONFIRMATION', 30, { updatedById: 9, viewerConfirms: true })).joinConfirmsStart, true)
        // Whoever asked just opens the call and waits.
        assert.equal(gates(session('IN_SESSION_CONFIRMATION', 30, { updatedById: 7, viewerConfirms: false })).joinConfirmsStart, false)
        assert.equal(gates(session('IN_SESSION', 30, { viewerConfirms: null })).joinConfirmsStart, false)
        // Not when they can't join at all.
        assert.equal(gates(session('IN_SESSION_CONFIRMATION', 30, { updatedById: 9, viewerConfirms: true }), { isParticipant: false }).joinConfirmsStart, false)
        assert.equal(gates(session('IN_SESSION_CONFIRMATION', 30, { updatedById: 9, viewerConfirms: true }), { therapyType: 'group', needsGuardianVideoConsent: true }).joinConfirmsStart, false)
    })
})

describe('sessionBarLayout', () => {
    const labels = { start: 'Start', end: 'End', abandon: 'Abandon' }
    const chat = { key: 'chat', label: 'Open chat' }
    const details = { key: 'details', label: 'Details' }
    const keys = ({ primary, menu }) => [primary?.key ?? null, menu.map((item) => item.key)]

    it("makes starting the main action when it's due, moving the page's own action into the menu", () => {
        assert.deepEqual(keys(sessionBarLayout({ canStart: true, canAbandon: true }, { fallback: chat, details, labels })), ['start', ['details', 'chat', 'abandon']])
    })

    it('then ending', () => {
        assert.deepEqual(keys(sessionBarLayout({ canEnd: true }, { fallback: chat, details, labels })), ['end', ['details', 'chat']])
    })

    it("otherwise the page's own action, abandoning always in the menu (and marked)", () => {
        const layout = sessionBarLayout({ canAbandon: true }, { fallback: chat, details, labels })
        assert.deepEqual(keys(layout), ['chat', ['details', 'abandon']])
        assert.equal(layout.menu.at(-1).danger, true)
        assert.deepEqual(keys(sessionBarLayout({}, { labels })), [null, []])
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

describe('confirmsOtherSide', () => {
    it("is the server's viewerConfirms when it is sent", () => {
        assert.equal(confirmsOtherSide({ session: { updatedById: null, viewerConfirms: false }, userId: 7 }), false)
        assert.equal(confirmsOtherSide({ session: { updatedById: null, viewerConfirms: true }, userId: 7 }), true)
        assert.equal(confirmsOtherSide({ session: { updatedById: 7, viewerConfirms: false }, userId: 7 }), false)
    })

    it('falls back to "not this viewer" without it', () => {
        assert.equal(confirmsOtherSide({ session: { updatedById: 9 }, userId: 7 }), true)
        assert.equal(confirmsOtherSide({ session: { updatedById: 7, viewerConfirms: null }, userId: 7 }), false)
        assert.equal(confirmsOtherSide({ session: null, userId: 7 }), true)
    })
})

// SCRUM-558: what a participant is told about an end waiting to be confirmed.
describe('sessionEndNotice', () => {
    it('says an administrator is deciding it, before any deadline', () => {
        assert.deepEqual(sessionEndNotice({ status: 'HELD_CONFIRMATION', endInReview: true, endDeadline: '2027-01-03T10:00:00+00:00' }), { kind: 'review' })
    })

    it('gives the deadline while nobody has confirmed it', () => {
        const before = Date.parse('2027-01-02T10:00:00+00:00')
        assert.deepEqual(sessionEndNotice({ status: 'HELD_CONFIRMATION', endInReview: false, endDeadline: '2027-01-03T10:00:00+00:00' }, before), { kind: 'deadline', at: '2027-01-03T10:00:00+00:00' })
    })

    it('says it is due once the deadline has passed, instead of naming a past time', () => {
        const after = Date.parse('2027-01-03T10:00:01+00:00')
        assert.deepEqual(sessionEndNotice({ status: 'HELD_CONFIRMATION', endInReview: false, endDeadline: '2027-01-03T10:00:00+00:00' }, after), { kind: 'due' })
        assert.deepEqual(sessionEndNotice({ status: 'HELD_CONFIRMATION', endInReview: true, endDeadline: '2027-01-03T10:00:00+00:00' }, after), { kind: 'review' })
    })

    it('says nothing without a deadline, or for any other status', () => {
        assert.equal(sessionEndNotice({ status: 'HELD_CONFIRMATION', endInReview: false, endDeadline: null }), null)
        assert.equal(sessionEndNotice({ status: 'HELD', endInReview: true, endDeadline: '2027-01-03T10:00:00+00:00' }), null)
        assert.equal(sessionEndNotice({ status: 'IN_SESSION', endDeadline: '2027-01-03T10:00:00+00:00' }), null)
        assert.equal(sessionEndNotice(null), null)
    })
})

describe('scheduleWordKeys (SCRUM-606 re-check)', () => {
    it('a session running over its end "was to end", not "ends"', () => {
        assert.deepEqual(scheduleWordKeys(window(-90, -10, 'IN_SESSION'), now), { start: 'started', end: 'was_to_end' })
    })

    it('future times use the future words', () => {
        assert.deepEqual(scheduleWordKeys(window(10, 70, 'PENDING'), now), { start: 'starts', end: 'ends' })
        assert.deepEqual(scheduleWordKeys(window(-10, 50, 'IN_SESSION'), now), { start: 'started', end: 'ends' })
    })

    it('a pending session whose start has passed "was to start"', () => {
        assert.deepEqual(scheduleWordKeys(window(-10, 50, 'PENDING'), now), { start: 'was_to_start', end: 'ends' })
    })

    it('finished sessions', () => {
        assert.deepEqual(scheduleWordKeys(window(-90, -30, 'HELD'), now), { start: 'started', end: 'ended' })
        assert.deepEqual(scheduleWordKeys(window(-90, -30, 'FAILED'), now), { start: 'was_to_start', end: 'was_to_end' })
        assert.deepEqual(scheduleWordKeys(window(-90, -30, 'ABANDONED'), now), { start: 'started', end: 'was_to_end' })
    })
})

// Session-join fixes: the server's "active" (Session::scopeWhereActive), for a session.updated about a session the page
// isn't showing yet.
describe('isActiveSession', () => {
    it('is active once started, and while pending from five minutes before its start until its end', () => {
        assert.equal(isActiveSession(window(-10, 50, 'IN_SESSION'), now), true)
        assert.equal(isActiveSession(window(-10, 50, 'IN_SESSION_CONFIRMATION'), now), true)
        assert.equal(isActiveSession(window(5, 60), now), true)
        assert.equal(isActiveSession(window(-10, 50), now), true)
        assert.equal(isActiveSession(window(-10, 50, 'HELD_CONFIRMATION'), now), true)
    })

    it('is not active before the five minutes, after its end, once finished, or without times', () => {
        assert.equal(isActiveSession(window(5.5, 60), now), false)
        assert.equal(isActiveSession(window(-70, -10), now), false)
        assert.equal(isActiveSession(window(-70, -10, 'HELD_CONFIRMATION'), now), false)
        for (const status of ['HELD', 'ABANDONED', 'FAILED']) assert.equal(isActiveSession(window(-10, 50, status), now), false)
        assert.equal(isActiveSession({ status: 'PENDING' }, now), false)
        assert.equal(isActiveSession(null, now), false)
    })

    it('counts a started session as active whatever its times (as the server does)', () => {
        assert.equal(isActiveSession(window(-70, -10, 'IN_SESSION'), now), true)
    })
})
