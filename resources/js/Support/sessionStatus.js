// SCRUM-514: what the session status bar (Components/SessionStatusBar.vue) shows, and which session actions a viewer
// gets -- pure functions, so they run in Node tests (tests/js/sessionStatus.test.mjs) without Vue or Inertia.
import { parseISO } from 'date-fns'

// A session or discussion that is over: no bar.
const FINISHED = ['HELD', 'ABANDONED', 'FAILED']
// Someone has started it (a session's confirmations count: one side has, the other is asked to).
const STARTED = ['IN_SESSION', 'IN_SESSION_CONFIRMATION', 'HELD_CONFIRMATION']

const toTime = (value) => (typeof value === 'string' ? parseISO(value) : new Date(value ?? NaN)).getTime()

// Where a session (or discussion) is in its window, and the minutes the bar counts:
//   upcoming -- before its start (minutes until it starts, rounded up: a minute is never claimed early)
//   ready    -- in its window, nobody has started it yet (minutes left, rounded down)
//   live     -- in its window, started (minutes left, rounded down)
//   over     -- past its end, not yet held (minutes past the end, rounded down)
//   finished -- held, abandoned or failed, or its times are missing: nothing to show
// minutes is never negative.
export function sessionPhase({ status, startTime, endTime } = {}, now = Date.now()) {
    const start = toTime(startTime)
    const end = toTime(endTime)
    if (FINISHED.includes(status) || Number.isNaN(start) || Number.isNaN(end)) return { phase: 'finished', minutes: 0 }

    const current = new Date(now).getTime()
    if (current < start) return { phase: 'upcoming', minutes: Math.ceil((start - current) / 60000) }
    if (current <= end) return { phase: STARTED.includes(status) ? 'live' : 'ready', minutes: Math.floor((end - current) / 60000) }

    return { phase: 'over', minutes: Math.floor((current - end) / 60000) }
}

// Running now (live or over its time) -- the bar sticks to the top of a phone's screen only then.
export const isRunning = (phase) => phase === 'live' || phase === 'over'

// Which of the active session's actions this viewer gets -- the one copy of the gates the therapy page's session
// dialog and the chat page each had (the server re-checks every one). minutesToEnd is useTherapyState's
// timer.beforeEnd; isInSession its computedIsInSession.
//   start   -- not yet started by them (pending, or the other side started it), before its end
//   abandon -- not yet held, before its end
//   end     -- after its end: running, or the other side has started or ended it
//   video   -- an online session someone has started (a minor in a group needs a guardian's video consent first:
//              videoNeedsConsent, and no joinVideo)
export function sessionActionGates({
    session = null,
    userId = null,
    minutesToEnd = 0,
    isInSession = false,
    isParticipant = false,
    accessPaused = false,
    therapyType = 'individual',
    needsGuardianVideoConsent = false,
} = {}) {
    const status = session?.status
    const theirs = !(userId != null && userId == session?.updatedById)

    const canStart = !!session && !accessPaused && ['PENDING', 'IN_SESSION_CONFIRMATION'].includes(status) && theirs && minutesToEnd > 0
    const canAbandon = !!session && isInSession && ['PENDING', 'IN_SESSION', 'IN_SESSION_CONFIRMATION'].includes(status) && minutesToEnd > 0
    const canEnd = !!session && isInSession && minutesToEnd < 0 &&
        (status === 'IN_SESSION' || (['IN_SESSION_CONFIRMATION', 'HELD_CONFIRMATION'].includes(status) && theirs))

    const videoLive = !!session && !accessPaused && isParticipant && session.type === 'ONLINE' && ['IN_SESSION', 'IN_SESSION_CONFIRMATION'].includes(status)
    const videoNeedsConsent = videoLive && therapyType === 'group' && !!needsGuardianVideoConsent

    return { canStart, canAbandon, canEnd, canJoinVideo: videoLive && !videoNeedsConsent, videoNeedsConsent }
}

// The people the bar names as online: everyone on the therapy's presence channel but this browser's own user, in the
// order they arrived. Their names are the channel's (routes/channels.php: an anonymous member's is already the
// masked label, never their name), so nothing here unmasks anyone.
export function othersOnline(participants = []) {
    const seen = new Set()

    return (participants ?? []).filter((person) => {
        if (!person || person.isMe || seen.has(person.id)) return false
        seen.add(person.id)

        return true
    })
}
