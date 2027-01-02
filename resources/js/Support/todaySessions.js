// SCRUM-518: what each of today's sessions on the counsellor dashboard offers -- pure, so it runs in Node tests
// (tests/js/todaySessions.test.mjs). Built on sessionStatus.js's sessionPhase, so the dashboard and the session status
// bar never disagree about where a session is. Display only: the server checks everything again.
// (Relative import: this file also runs in Node, which has no `@` alias.)
import { sessionPhase } from './sessionStatus.js'

// "Join" shows this many minutes before an online session starts (the therapy page's own "due" lead).
export const JOIN_LEAD_MINUTES = 5

// 'join' -- an online session that is due, in its window, or running over: straight into the therapy's chat, where
//           the status bar starts it and the video is
// 'open' -- anything else (later today, finished, missed, or in person -- its attendance is on the therapy page), and
//           a session still waiting for this client's payment (ClientSessionResource paymentLocked): the chat would
//           refuse them, and paying is done on the therapy page
export function todaySessionAction(session = {}, now = Date.now()) {
    if (session?.type !== 'ONLINE' || session?.paymentLocked) return 'open'

    const { phase, minutes } = sessionPhase(session, now)
    const joinable = ['ready', 'live', 'over'].includes(phase) || (phase === 'upcoming' && minutes <= JOIN_LEAD_MINUTES)

    return joinable ? 'join' : 'open'
}

// Where each lands: [route name, params] for the therapy (or group) page, or its chat for 'join'. Null without a
// therapy to go to.
export function todaySessionTarget(session = {}, action = 'open') {
    const id = session?.for?.id
    if (!id) return null

    const group = session.forType === 'group'
    if (action === 'join') return group ? ['group.therapies.chat', { groupTherapyId: id }] : ['therapies.chat', { therapyId: id }]

    return group ? ['group.therapies.get', { groupTherapyId: id }] : ['therapies.get', { therapyId: id }]
}
