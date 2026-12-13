// SCRUM-524: resources/js/Support/mySessions.js -- run with `npm run test:js`. Dates are built in local time, like the
// page's, so these pass in any timezone.
import { describe, it } from 'node:test'
import assert from 'node:assert/strict'
import { dayKind, groupSessionsByDay, localDayKey, sessionRow } from '../../resources/js/Support/mySessions.js'

const now = new Date(2026, 11, 13, 12, 0)
const local = (day, hour, minute = 0) => new Date(2026, 11, day, hour, minute).toISOString()
const session = (id, day, hour, extra = {}) => ({
    id, name: `S${id}`, type: 'ONLINE', status: 'PENDING', forType: 'individual', for: { id: 7, name: 'Mine' },
    startTime: local(day, hour), endTime: local(day, hour + 1), ...extra,
})

describe('localDayKey', () => {
    it('is the local calendar day, not the UTC one', () => {
        assert.equal(localDayKey(new Date(2026, 11, 13, 0, 5)), '2026-12-13')
        assert.equal(localDayKey(new Date(2026, 11, 13, 23, 55)), '2026-12-13')
        assert.equal(localDayKey(new Date(2026, 0, 2, 9)), '2026-01-02')
    })

    it('is null without a valid date', () => {
        assert.equal(localDayKey('nope'), null)
        assert.equal(localDayKey(undefined), null)
    })
})

describe('dayKind', () => {
    it('names today (or earlier, for one still running), tomorrow, and anything later', () => {
        assert.equal(dayKind('2026-12-13', now), 'today')
        assert.equal(dayKind('2026-12-12', now), 'today')
        assert.equal(dayKind('2026-12-14', now), 'tomorrow')
        assert.equal(dayKind('2026-12-15', now), 'later')
    })

    it('knows tomorrow across a month and a year end', () => {
        assert.equal(dayKind('2027-01-01', new Date(2026, 11, 31, 20)), 'tomorrow')
        assert.equal(dayKind('2026-12-01', new Date(2026, 10, 30, 20)), 'tomorrow')
    })
})

describe('sessionRow', () => {
    it('joins an online session that is due and opens a later one, like the dashboard', () => {
        const due = sessionRow(session(1, 13, 12, { startTime: local(13, 12, 3) }), now)
        assert.equal(due.action, 'join')
        assert.deepEqual(due.target, ['therapies.chat', { therapyId: 7 }])

        const later = sessionRow(session(2, 14, 10), now)
        assert.equal(later.action, 'open')
        assert.deepEqual(later.target, ['therapies.get', { therapyId: 7 }])
        assert.equal(later.phase, 'upcoming')
    })

    it('opens a group session on the group page', () => {
        const row = sessionRow(session(3, 15, 10, { forType: 'group', for: { id: 9, name: 'G' } }), now)
        assert.deepEqual(row.target, ['group.therapies.get', { groupTherapyId: 9 }])
    })

    it('has no link without a therapy', () => {
        assert.equal(sessionRow(session(4, 15, 10, { for: null }), now).target, null)
    })
})

describe('groupSessionsByDay', () => {
    it('groups by local day, days in order, each day earliest first', () => {
        const days = groupSessionsByDay([session(3, 16, 9), session(2, 14, 15), session(1, 14, 9), session(4, 13, 18)], now)

        assert.deepEqual(days.map((day) => [day.key, day.kind]), [
            ['2026-12-13', 'today'],
            ['2026-12-14', 'tomorrow'],
            ['2026-12-16', 'later'],
        ])
        assert.deepEqual(days[1].rows.map((row) => row.session.id), [1, 2])
    })

    it('skips sessions without a start time and copes with nothing', () => {
        assert.deepEqual(groupSessionsByDay([{ id: 1 }], now), [])
        assert.deepEqual(groupSessionsByDay(null, now), [])
        assert.deepEqual(groupSessionsByDay(undefined, now), [])
    })
})
