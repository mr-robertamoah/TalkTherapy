// SCRUM-514: what the session status bar (Components/SessionStatusBar.vue) shows, and which session actions a viewer
// gets -- pure functions, so they run in Node tests (tests/js/sessionStatus.test.mjs) without Vue or Inertia.
//
// Everything here is worked out from the session's own start and end times against one wall clock (`now` -- the
// pages pass Composables/useNow.js's shared one), through countdown.js's minutesUntilWindow, the one copy of that
// maths: the pill and the action gates can never disagree about where the session is.
// (Relative import: this file also runs in Node, which has no `@` alias.)
import { minutesUntilWindow } from '../Composables/countdown.js'

// A session or discussion that is over: no bar.
const FINISHED = ['HELD', 'ABANDONED', 'FAILED']
// Someone has started it (a session's confirmations count: one person has, the others are asked to).
const STARTED = ['IN_SESSION', 'IN_SESSION_CONFIRMATION', 'HELD_CONFIRMATION']

// SCRUM-556: the statuses an administrator can close (abandon) a session from at any time -- after its end time, and while
// its 1:1 counsellor is suspended (SessionService::abandonSession). The server lets an administrator abandon a PENDING
// one too (no end time limit); it isn't offered on a session card, where there is nothing yet to close. The one list for
// the admin abandon gate below and SessionBadge.vue's "Close session".
export const ADMIN_CLOSABLE_STATUSES = ['IN_SESSION', 'IN_SESSION_CONFIRMATION', 'HELD_CONFIRMATION']

// minutesUntilWindow for an item, or null without (valid) times.
function windowOf({ startTime, endTime } = {}, now = Date.now()) {
    if (!startTime || !endTime) return null
    const minutes = minutesUntilWindow(startTime, endTime, new Date(now))

    return Number.isNaN(minutes.beforeStart) || Number.isNaN(minutes.beforeEnd) ? null : minutes
}

// Where a session (or discussion) is in its window, and the minutes the bar counts:
//   upcoming -- before its start (minutes until it starts, rounded up: a minute is never claimed early)
//   ready    -- in its window, nobody has started it yet (minutes left, rounded down)
//   live     -- in its window, started (minutes left, rounded down)
//   over     -- past its end, started but not yet held (minutes past the end)
//   missed   -- past its end and never started (minutes since it ended) -- the scheduler fails it later
//   finished -- held, abandoned or failed, or its times are missing: nothing to show
// minutes is never negative.
export function sessionPhase(item = {}, now = Date.now()) {
    const window = windowOf(item ?? {}, now)
    if (!window || FINISHED.includes(item?.status)) return { phase: 'finished', minutes: 0 }

    const started = STARTED.includes(item.status)
    if (window.beforeStart > 0) return { phase: 'upcoming', minutes: window.beforeStart }
    if (window.beforeEnd >= 0) return { phase: started ? 'live' : 'ready', minutes: window.beforeEnd }

    return { phase: started ? 'over' : 'missed', minutes: -window.beforeEnd }
}

// The server's "active" (Session::scopeWhereActive), for a session a page was told changed: started (IN_SESSION /
// IN_SESSION_CONFIRMATION), or not finished and either starting within 5 minutes or inside its window. A page that was
// showing no session takes such a one as its active session (useTherapyState), so "Start session" appears without a
// reload.
export function isActiveSession(session, now = Date.now()) {
    if (!session) return false
    if (['IN_SESSION', 'IN_SESSION_CONFIRMATION'].includes(session.status)) return true
    if (FINISHED.includes(session.status)) return false

    // Exact milliseconds, not windowOf()'s rounded minutes: the server compares the times in SQL, to the second, and
    // a rounded "5 minutes" would call a session 5m30s away active a little early.
    const start = Date.parse(session.startTime)
    const end = Date.parse(session.endTime)
    const time = new Date(now).getTime()

    return start - time <= 5 * 60000 && end > time
}

// Running now (live or over its time) -- the bar sticks to the top of a phone's screen only then.
export const isRunning = (phase) => phase === 'live' || phase === 'over'

// Which of the active session's actions this viewer gets -- the one copy of the gates the therapy page's session
// dialog and the chat page each had. Display only: the server re-checks every one.
//   start   -- not yet started by this viewer (pending, or the other side started it and they are asked to confirm),
//              before its end, not while paused
//   abandon -- due (started, or starting within 5 minutes), not yet held, before its end -- and while running, before
//              half its booked time has passed (SCRUM-559; abandonClosedAtHalfway says so once it has). SCRUM-556: an administrator
//              also after its end, and while it waits for its end to be confirmed -- how one closes a session nobody
//              can end (its 1:1 counsellor suspended mid-way), without billing it
//   end     -- after its end, not while paused: running, or the other side ended it and this viewer is asked to
//              confirm. Never one that was only half started (IN_SESSION_CONFIRMATION): ending finalises it as held,
//              and held is billed.
//   video   -- an online session someone has started, not gated (a minor in a group needs a guardian's video consent first:
//              videoNeedsConsent, and no canJoinVideo). SCRUM-557: joining a start waiting on this viewer confirms it
//              (JoinVideoSessionAction), so the join says so then: joinConfirmsStart
// "The other side": confirmsOtherSide below.
export function sessionActionGates({
    session = null,
    userId = null,
    now = Date.now(),
    isParticipant = false,
    accessPaused = false,
    therapyType = 'individual',
    needsGuardianVideoConsent = false,
} = {}) {
    const status = session?.status
    const window = session ? windowOf(session, now) : null
    const notMine = !(userId != null && userId == session?.updatedById)
    const otherSide = confirmsOtherSide({ session, userId })
    // useTherapyState's computedIsInSession, from the same clock: started, or pending and starting within 5 minutes.
    const isDue = !!window && (STARTED.includes(status) || (status === 'PENDING' && window.beforeStart < 5))
    const beforeEnd = !!window && window.beforeEnd > 0
    const afterEnd = !!window && window.beforeEnd < 0

    // SCRUM-605: a paid session this viewer can't see (SessionResource contentGated) is never theirs to start, abandon or
    // end -- the server refuses it.
    const gated = !!session?.contentGated
    const canStart = !gated && !accessPaused && beforeEnd && ((status === 'PENDING' && notMine) || (status === 'IN_SESSION_CONFIRMATION' && otherSide))
    // SCRUM-587: the server says whether this viewer acts as an administrator on this session (SessionResource
    // viewerActsAsAdmin) -- never an administrator who is its client, a member or a guardian of one.
    // SCRUM-559: a participant can't abandon once half the booked time has passed (the server's rule,
    // SessionService::isPastHalfway) -- abandonClosedAtHalfway says why the action is gone, for the page to show.
    const couldAbandon = !session?.viewerActsAsAdmin && isDue && ['PENDING', 'IN_SESSION', 'IN_SESSION_CONFIRMATION'].includes(status) && beforeEnd
    // Running only (IN_SESSION): one not yet started stays open to abandon (nothing has happened to bill).
    const pastHalfway = status === 'IN_SESSION' && isPastHalfway(session ?? {}, now)
    const canAbandon = !gated && (session?.viewerActsAsAdmin
        ? isDue && (status === 'PENDING' || ADMIN_CLOSABLE_STATUSES.includes(status))
        : couldAbandon && !pastHalfway)
    const canEnd = !gated && !accessPaused && isDue && afterEnd && (status === 'IN_SESSION' || (status === 'HELD_CONFIRMATION' && otherSide))

    // Session-join fixes: nor a gated one's video -- the server refuses the join (402).
    const videoLive = !!session && !gated && !accessPaused && isParticipant && session.type === 'ONLINE' && ['IN_SESSION', 'IN_SESSION_CONFIRMATION'].includes(status)
    const videoNeedsConsent = videoLive && therapyType === 'group' && !!needsGuardianVideoConsent
    const canJoinVideo = videoLive && !videoNeedsConsent

    // SCRUM-558 (M5): "Something's wrong with this session" -- the server's own rule (SessionResource viewerMayDispute),
    // only while it waits for its end to be confirmed.
    const canDispute = status === 'HELD_CONFIRMATION' && !!session?.viewerMayDispute

    return {
        canStart,
        canAbandon,
        abandonClosedAtHalfway: !gated && couldAbandon && pastHalfway,
        canEnd,
        canDispute,
        canJoinVideo,
        videoNeedsConsent,
        joinConfirmsStart: canJoinVideo && status === 'IN_SESSION_CONFIRMATION' && otherSide,
    }
}

// SCRUM-559: whether half of a session's booked time has passed (now >= start + (end - start) / 2) -- from then on only
// an administrator can abandon it. False without (valid) times.
export function isPastHalfway({ startTime, endTime } = {}, now = Date.now()) {
    const start = startTime ? Date.parse(startTime) : NaN
    const end = endTime ? Date.parse(endTime) : NaN
    if (Number.isNaN(start) || Number.isNaN(end)) return false

    return new Date(now).getTime() >= start + (end - start) / 2
}

// Whether this viewer is the one to confirm the start or end someone asked for (IN_SESSION_CONFIRMATION /
// HELD_CONFIRMATION): only the other side of whoever asked (SCRUM-539). The server decides it per viewer with its own
// rule and sends it as the session's viewerConfirms -- in a group never a second member, and a group's creator
// counsellor too. Without it (an older payload) it falls back to "not this viewer". Says nothing about the session's
// status: the callers check that.
export function confirmsOtherSide({ session = null, userId = null } = {}) {
    if (typeof session?.viewerConfirms === 'boolean') return session.viewerConfirms

    return !(userId != null && userId == session?.updatedById)
}

// The bar's main button and "⋯" menu from the gates: the main button is what the session needs next -- start it, or
// end it -- and otherwise the page's own (`fallback`: "Open chat", "Join video"), which then moves into the menu.
// `details` (if any) leads the menu; abandoning is always in the menu (it is confirmed, and never the main action).
// labels: { start, end, abandon, dispute }. Returns { primary: { key, label } | null, menu: [{ key, label, danger? }] }.
export function sessionBarLayout(gates, { fallback = null, details = null, labels = {} } = {}) {
    const start = { key: 'start', label: labels.start }
    const end = { key: 'end', label: labels.end }
    const primary = gates?.canStart ? start : gates?.canEnd ? end : fallback

    const menu = [
        details,
        primary !== fallback ? fallback : null,
        gates?.canStart && primary !== start ? start : null,
        gates?.canEnd && primary !== end ? end : null,
        gates?.canDispute && labels.dispute ? { key: 'dispute', label: labels.dispute } : null,
        gates?.canAbandon ? { key: 'abandon', label: labels.abandon, danger: true } : null,
    ].filter(Boolean)

    return { primary: primary ?? null, menu }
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

// SCRUM-558: what a participant is told about an end waiting to be confirmed (HELD_CONFIRMATION) -- an administrator is
// deciding it (SessionResource endInReview), or when the platform confirms it if nobody does first (endDeadline). null
// otherwise: nothing waits, the switch is off, or no deadline is known. Never says the session took place.
// A deadline already passed is 'due': the hourly check confirms it next, so naming a past time would read as stale.
export function sessionEndNotice(session, now = Date.now()) {
    if (session?.status !== 'HELD_CONFIRMATION') return null
    if (session.endInReview) return { kind: 'review' }
    if (session.endDeadline) {
        const at = Date.parse(session.endDeadline)
        if (!Number.isNaN(at) && at <= now) return { kind: 'due' }

        return { kind: 'deadline', at: session.endDeadline }
    }

    return null
}

// SCRUM-606 (re-check): the words over a session's start and end times in its details -- 'starts' | 'was_to_start' |
// 'started', and 'ends' | 'was_to_end' | 'ended' (sessions.details.*). A time that has passed is never "Starts"/"Ends":
// a pending session whose start is past "was to start", and a session still going (or never started) after its end
// "was to end".
export function scheduleWordKeys(session = {}, now = Date.now()) {
    const status = session?.status
    const past = (value) => !!value && new Date(value).getTime() <= new Date(now).getTime()

    let start = 'started'
    if (status === 'FAILED' || (status === 'PENDING' && past(session?.startTime))) start = 'was_to_start'
    else if (status === 'PENDING') start = 'starts'

    let end = 'ended'
    if (['FAILED', 'ABANDONED'].includes(status)) end = 'was_to_end'
    else if (['PENDING', 'IN_SESSION_CONFIRMATION', 'IN_SESSION'].includes(status)) end = past(session?.endTime) ? 'was_to_end' : 'ends'

    return { start, end }
}
