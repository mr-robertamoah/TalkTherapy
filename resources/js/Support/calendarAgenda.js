// SCRUM-521 (UI-12): the counsellor calendar's pure logic -- filtering, the phone agenda's day groups, and where an
// event opens. Pure (no Vue, no date-fns), so it runs in Node tests (tests/js/calendarAgenda.test.mjs). Display only:
// the server checks everything again. (Relative imports only: this file also runs in Node, which has no `@` alias.)

// The type and time filters ('all' | 'individual' | 'group', 'all' | 'upcoming' | 'past'). Past = ended before now.
export function filterCalendarSessions(sessions = [], { type = 'all', time = 'all', toDate, now = new Date() } = {}) {
    return (sessions ?? []).filter((session) => {
        if (type !== 'all' && session?.forType !== type) return false

        if (time !== 'all') {
            const end = toDate(session?.endTime)
            const isPast = !!end && end < now
            if (time === 'past' && !isPast) return false
            if (time === 'upcoming' && isPast) return false
        }

        return true
    })
}

// A local calendar day's key (yyyy-mm-dd, the viewer's own timezone) -- how events are bucketed into days.
export function localDayKey(date) {
    const pad = (n) => String(n).padStart(2, '0')

    return `${date.getFullYear()}-${pad(date.getMonth() + 1)}-${pad(date.getDate())}`
}

// The agenda: one entry per local day that has events, in date order, each day's events by start time. `toDate` turns
// a server time into a Date (useCalendar's toLocalDate). `start`/`end` (Dates, optional) keep only the days between
// them, inclusive -- the month view passes its own month, so the padding days of the weeks around it don't repeat.
// Events without a readable start time are left out.
export function groupEventsByDay(events = [], { toDate, start = null, end = null } = {}) {
    const from = start ? localDayKey(start) : null
    const to = end ? localDayKey(end) : null
    const days = new Map()

    for (const event of events ?? []) {
        const date = toDate(event?.startTime)
        if (!date || Number.isNaN(date.getTime())) continue

        const key = localDayKey(date)
        if ((from && key < from) || (to && key > to)) continue

        if (!days.has(key)) days.set(key, { key, date: new Date(date.getFullYear(), date.getMonth(), date.getDate()), events: [] })
        days.get(key).events.push({ event, at: date.getTime() })
    }

    return [...days.values()]
        .sort((a, b) => (a.key < b.key ? -1 : a.key > b.key ? 1 : 0))
        .map((day) => ({ ...day, events: day.events.sort((a, b) => a.at - b.at).map(({ event }) => event) }))
}

// Where an event opens: [route name, params] -- the therapy (or group) page with `session` set, which opens that
// session's details there (useLinkedSession). Null without a therapy or session to go to.
export function calendarEventTarget(event = {}) {
    const forId = event?.for?.id
    const sessionId = event?.id
    if (!forId || !sessionId) return null

    return event.forType === 'group'
        ? ['group.therapies.get', { groupTherapyId: forId, session: sessionId }]
        : ['therapies.get', { therapyId: forId, session: sessionId }]
}

// The session id a therapy page was opened with (`?session=12`), or null -- only a plain positive whole number.
export function linkedSessionId(search = '') {
    const value = new URLSearchParams(search ?? '').get('session')

    return value && /^[1-9]\d{0,18}$/.test(value) ? value : null
}

// Whether a fetched session really belongs to the page it was linked from (a mismatched link opens nothing).
export function sessionBelongsTo(session, therapyId, therapyType = 'individual') {
    if (!session?.id || !session?.for?.id || !therapyId) return false

    const type = therapyType === 'group' ? 'group' : 'individual'

    return String(session.for.id) === String(therapyId) && (session.forType ?? type) === type
}
