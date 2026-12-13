// SCRUM-524: the client's "My sessions" page (Pages/Sessions/Mine.vue) -- its sessions grouped by the day they start (in
// the browser's own timezone), each with the Join/Open choice the counsellor dashboard's Today block makes
// (todaySessions.js), so the two never disagree. Pure, so it runs in Node tests (tests/js/mySessions.test.mjs).
// (Relative imports: this file also runs in Node, which has no `@` alias.)
import { sessionPhase } from './sessionStatus.js'
import { todaySessionAction, todaySessionTarget } from './todaySessions.js'

// A local calendar day as YYYY-MM-DD (never toISOString(): that is the UTC day, a day off near midnight).
export function localDayKey(value) {
    const date = value instanceof Date ? value : new Date(value)
    if (Number.isNaN(date.getTime())) return null

    const pad = (n) => String(n).padStart(2, '0')
    return `${date.getFullYear()}-${pad(date.getMonth() + 1)}-${pad(date.getDate())}`
}

// 'today', 'tomorrow' or 'later' -- which heading a day gets. A session running since yesterday counts as today.
export function dayKind(key, now = Date.now()) {
    const today = new Date(now)
    const tomorrow = new Date(today.getFullYear(), today.getMonth(), today.getDate() + 1)

    if (key <= localDayKey(today)) return 'today'
    if (key === localDayKey(tomorrow)) return 'tomorrow'
    return 'later'
}

// One row per session: its Join/Open action, where that goes ([route name, params], or null), and its phase.
export function sessionRow(session, now = Date.now()) {
    const action = todaySessionAction(session, now)

    return { session, action, target: todaySessionTarget(session, action), phase: sessionPhase(session, now).phase }
}

// The rows grouped by local start day, days in order and each day's sessions earliest first. A session without a
// valid start time is left out (there is no day to put it under).
export function groupSessionsByDay(sessions = [], now = Date.now()) {
    const days = new Map()

    for (const session of sessions ?? []) {
        const key = localDayKey(session?.startTime)
        if (!key) continue
        if (!days.has(key)) days.set(key, [])
        days.get(key).push(session)
    }

    return [...days.keys()].sort().map((key) => ({
        key,
        kind: dayKind(key, now),
        rows: days.get(key)
            .sort((a, b) => new Date(a.startTime) - new Date(b.startTime))
            .map((session) => sessionRow(session, now)),
    }))
}
