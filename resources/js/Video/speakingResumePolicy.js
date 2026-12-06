// SCRUM-498 (TT-3.3-follow-up-1c): getting a carried speaking floor back after an automatic rejoin -- kept pure and
// dependency-free like the other Video/*Policy.js modules (tests/js/speakingResumePolicy.test.mjs, plain `node --test`).
//
// An automatic rejoin (SCRUM-497) may carry a member's floor: the join payload says `speakingGrantCarried`, the token
// is receive-only regardless (the user's decision D5), and the browser asks POST sessions.video.speaking.resume once it
// has connected. useVideoSession.js owns the request, the timers and the provider; what it does with each answer is
// decided here.
//
// The server never says why there was nothing to give back -- every refusal is the same 200 with canSendAudio false --
// and this side keeps it that way: a refusal ends exactly like a rejoin that carried nothing (listen-only, raise hand
// offered as the payload would offer it, no notice). Only a provider failure (502) is told, calmly: the person knew
// they had the floor, and silently losing it would be more confusing than the message.

// Give the floor back (muted, camera off), with the server's idle clock.
export const RESUME_APPLY = 'apply'
// The person's own join lock was busy (409): asked once more, a moment later.
export const RESUME_RETRY = 'retry'
// The provider failed (502): listen-only, with a calm notice and raise hand offered.
export const RESUME_FAILED = 'failed'
// Anything else -- the neutral no-op, a second 409, the network, a throttle, any other error: listen-only, no notice.
export const RESUME_LISTEN = 'listen'

export const RESUME_RETRY_DELAY_MS = 1500

// What to do with one answer from the resume endpoint. `httpStatus` is null when there was no response at all.
export function resumeOutcome({ httpStatus = null, data = null, retried = false } = {}) {
    if (httpStatus >= 200 && httpStatus < 300) return data?.canSendAudio === true ? RESUME_APPLY : RESUME_LISTEN
    if (httpStatus === 409) return retried ? RESUME_LISTEN : RESUME_RETRY
    if (httpStatus === 502) return RESUME_FAILED

    return RESUME_LISTEN
}

// Whether an answer may still be acted on. `join` is the composable's join counter (bumped by every join, rejoin, leave,
// drop and cancel) and `revokes` counts the person's own revoke broadcasts. A newer join makes the answer stale; so does
// a revoke seen while it was in flight -- the server runs resume and revoke one after the other under the person's join
// lock, so an answer arriving after a revoke broadcast describes a floor that has already gone.
export function resumeAnswerCurrent({ joinBefore, joinAfter, revokesBefore = 0, revokesAfter = 0 } = {}) {
    return joinBefore === joinAfter && revokesBefore === revokesAfter
}

// Whether a receive-only member may be offered "raise hand" -- the join payload's own rule
// (JoinVideoSessionAction: receive-only and no speakingNote), minus "while the floor is carried", which is over once
// the resume has answered.
export function mayRaiseHand(capabilities) {
    return !!capabilities?.receiveOnly && !capabilities?.speakingNote
}

// The capabilities once the floor is back: audio, video only if the server allows it (an anonymous member gets audio
// only), and raise hand as for any member holding a live grant (shown again if the floor later ends).
export function resumedCapabilities(capabilities, data) {
    return { ...capabilities, canSendAudio: true, canSendVideo: data?.canSendVideo === true, canRaiseHand: mayRaiseHand(capabilities) }
}

// The capabilities after a refusal or a failure: listen-only, raise hand offered as for a rejoin that carried nothing.
export function listenOnlyCapabilities(capabilities) {
    return { ...capabilities, canSendAudio: false, canSendVideo: false, canRaiseHand: mayRaiseHand(capabilities) }
}

// A carried floor always comes back muted with the camera off -- overriding the SCRUM-460 rule that an automatic rejoin
// keeps the person's own mute: nothing goes live after a reconnect until the person chooses (they may have walked away
// while it dropped).
export const CARRIED_FLOOR_MEDIA = Object.freeze({ muted: true, cameraOn: false })

// When the idle countdown's "last activity" was, so it matches the server's: the resume says how many seconds are left
// (`remainingSeconds`) of the idle timeout. Clamped to the timeout; anything unusable starts a full countdown.
export function idleClockStart({ now, timeoutSeconds, remainingSeconds = null } = {}) {
    const timeout = Number(timeoutSeconds)
    const remaining = Number(remainingSeconds)
    if (remainingSeconds === null || !Number.isFinite(remaining) || !Number.isFinite(timeout) || timeout <= 0) return now

    const left = Math.min(timeout, Math.max(0, remaining))

    return now - (timeout - left) * 1000
}
