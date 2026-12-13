// SCRUM-521 (UI-12): resources/js/Support/calendarAgenda.js -- run with `npm run test:js`.
import { describe, it } from 'node:test'
import assert from 'node:assert/strict'
import {
    calendarEventTarget,
    filterCalendarSessions,
    groupEventsByDay,
    linkedSessionId,
    localDayKey,
    sessionBelongsTo,
} from '../../resources/js/Support/calendarAgenda.js'

// Server times are UTC "Y-m-d H:i:s" (useLocalDateTime's toLocalDate); local-time fixtures keep the day keys stable in
// any timezone the tests run in.
const toDate = (value) => (value ? new Date(value) : null)
const local = (y, m, d, h = 9, min = 0) => new Date(y, m - 1, d, h, min).toISOString()
const event = (id, start, extra = {}) => ({ id, name: `s${id}`, startTime: start, endTime: start, forType: 'individual', for: { id: 7 }, ...extra })

describe('groupEventsByDay', () => {
    it('groups by local day, days in date order and each day by start time', () => {
        const days = groupEventsByDay([
            event(1, local(2026, 12, 15, 14)),
            event(2, local(2026, 12, 14, 10)),
            event(3, local(2026, 12, 15, 8, 30)),
        ], { toDate })

        assert.deepEqual(days.map((day) => day.key), ['2026-12-14', '2026-12-15'])
        assert.deepEqual(days[1].events.map((e) => e.id), [3, 1])
        assert.equal(days[0].date.getDate(), 14)
        assert.equal(days[0].date.getHours(), 0)
    })

    it('leaves out days without events, unreadable start times, and days outside start/end', () => {
        const days = groupEventsByDay([
            event(1, local(2026, 11, 30)),
            event(2, local(2026, 12, 1, 0, 0)),
            event(3, local(2026, 12, 31, 23, 59)),
            event(4, local(2027, 1, 1)),
            event(5, null),
            event(6, 'not a date'),
        ], { toDate, start: new Date(2026, 11, 1), end: new Date(2026, 11, 31) })

        assert.deepEqual(days.map((day) => day.key), ['2026-12-01', '2026-12-31'])
        assert.deepEqual(groupEventsByDay([], { toDate }), [])
        assert.deepEqual(groupEventsByDay(null, { toDate }), [])
    })

    it('pads the day key', () => {
        assert.equal(localDayKey(new Date(2027, 0, 5)), '2027-01-05')
    })
})

describe('filterCalendarSessions', () => {
    const now = new Date('2026-12-13T12:00:00Z')
    const past = event(1, '2026-12-12T10:00:00Z', { endTime: '2026-12-12T11:00:00Z' })
    const upcomingGroup = event(2, '2026-12-14T10:00:00Z', { endTime: '2026-12-14T11:00:00Z', forType: 'group' })
    const running = event(3, '2026-12-13T11:30:00Z', { endTime: '2026-12-13T12:30:00Z' })
    const all = [past, upcomingGroup, running]
    const ids = (list) => list.map((s) => s.id)

    it('keeps everything by default', () => {
        assert.deepEqual(ids(filterCalendarSessions(all, { toDate, now })), [1, 2, 3])
        assert.deepEqual(filterCalendarSessions(null, { toDate, now }), [])
    })

    it('filters by kind', () => {
        assert.deepEqual(ids(filterCalendarSessions(all, { type: 'group', toDate, now })), [2])
        assert.deepEqual(ids(filterCalendarSessions(all, { type: 'individual', toDate, now })), [1, 3])
    })

    it('filters by time: past means ended before now, a running session is upcoming', () => {
        assert.deepEqual(ids(filterCalendarSessions(all, { time: 'past', toDate, now })), [1])
        assert.deepEqual(ids(filterCalendarSessions(all, { time: 'upcoming', toDate, now })), [2, 3])
        assert.deepEqual(ids(filterCalendarSessions(all, { type: 'individual', time: 'upcoming', toDate, now })), [3])
    })
})

describe('calendarEventTarget', () => {
    it('opens the session on its therapy or group page', () => {
        assert.deepEqual(calendarEventTarget({ id: 3, forType: 'individual', for: { id: 4 } }), ['therapies.get', { therapyId: 4, session: 3 }])
        assert.deepEqual(calendarEventTarget({ id: 3, forType: 'group', for: { id: 9 } }), ['group.therapies.get', { groupTherapyId: 9, session: 3 }])
    })

    it('goes nowhere without a therapy or a session id', () => {
        assert.equal(calendarEventTarget({ id: 3, forType: 'individual' }), null)
        assert.equal(calendarEventTarget({ forType: 'group', for: { id: 9 } }), null)
        assert.equal(calendarEventTarget(null), null)
    })
})

describe('linkedSessionId', () => {
    it('reads a plain positive whole number from ?session=', () => {
        assert.equal(linkedSessionId('?session=12'), '12')
        assert.equal(linkedSessionId('?invitation=abc&session=5'), '5')
    })

    it('ignores anything else', () => {
        for (const search of ['', '?session=', '?session=0', '?session=-1', '?session=1.5', '?session=12abc', '?session=%2F..', '?other=3', undefined, null]) {
            assert.equal(linkedSessionId(search), null, String(search))
        }
    })
})

describe('sessionBelongsTo', () => {
    it('is true only for a session of this therapy and kind', () => {
        assert.equal(sessionBelongsTo({ id: 1, for: { id: 4 }, forType: 'individual' }, 4, 'individual'), true)
        assert.equal(sessionBelongsTo({ id: 1, for: { id: '4' }, forType: 'group' }, 4, 'group'), true)
        assert.equal(sessionBelongsTo({ id: 1, for: { id: 5 }, forType: 'individual' }, 4, 'individual'), false)
        assert.equal(sessionBelongsTo({ id: 1, for: { id: 4 }, forType: 'group' }, 4, 'individual'), false)
        assert.equal(sessionBelongsTo({ id: 1 }, 4, 'individual'), false)
        assert.equal(sessionBelongsTo(null, 4, 'individual'), false)
        assert.equal(sessionBelongsTo({ id: 1, for: { id: 4 }, forType: 'individual' }, null, 'individual'), false)
    })
})
