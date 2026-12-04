// SCRUM-492 (TT-3.4e): the call panel's session-recording rules, pure so tests/js/recordingPolicy.test.mjs can run
// them without a browser. useSessionRecording.js holds the state; VideoRecordingIndicator.vue and
// VideoRecordingControls.vue only display it.
//
// The server is the authority (SCRUM-491): the join payload's `recording` key and GET sessions.video.recording.state
// give { status, version, canAsk, canWithdraw, pendingConsent }, and the `video-session.recording-changed` broadcast
// gives { status, version }. Status is only ever requested | recording | not_recording -- nothing says who asked,
// agreed, declined or withdrew, and nothing here tries to work it out.

export const RECORDING_STATUSES = ['requested', 'recording', 'not_recording']

const IDLE = Object.freeze({ status: 'not_recording', version: 0, canAsk: false, canWithdraw: false, pendingConsent: null })

function versionOf(value) {
    const version = Number(value)

    return Number.isInteger(version) && version >= 0 ? version : null
}

// A server snapshot (join payload or the state endpoint) in a known shape. Anything unexpected reads as "nothing to
// show": an unknown status is not_recording, a malformed pendingConsent is none, flags are strictly true.
export function normalizeRecordingState(raw) {
    if (!raw || typeof raw !== 'object') return { ...IDLE }

    const pending = raw.pendingConsent
    const recordingId = Number(pending?.recordingId)
    const retentionDays = Number(pending?.retentionDays)

    return {
        status: RECORDING_STATUSES.includes(raw.status) ? raw.status : 'not_recording',
        version: versionOf(raw.version) ?? 0,
        canAsk: raw.canAsk === true,
        canWithdraw: raw.canWithdraw === true,
        pendingConsent: Number.isInteger(recordingId) && recordingId > 0
            ? {
                recordingId,
                wordingVersion: typeof pending.wordingVersion === 'string' ? pending.wordingVersion : '',
                retentionDays: Number.isInteger(retentionDays) && retentionDays > 0 ? retentionDays : null,
            }
            : null,
    }
}

// A broadcast counts only with a known status and a version above the highest seen (the SCRUM-491 rule: events can
// arrive late or out of order, and a higher version always carries a status read later).
export function acceptsBroadcast(lastVersion, event) {
    const version = versionOf(event?.version)

    return version !== null && RECORDING_STATUSES.includes(event?.status) && version > lastVersion
}

// A snapshot may carry the same version as the last broadcast (canAsk and pendingConsent change without the status
// changing), but never an older one.
export function acceptsSnapshot(lastVersion, state) {
    return state.version >= lastVersion
}

// What the indicator shows. Recording if either the server or the provider's own SDK says so -- over-showing is the
// safe way round. "Asking to record…" only from the server's requested.
export function indicatorFor({ status, providerRecording = false }) {
    if (status === 'recording' || providerRecording) return 'recording'
    if (status === 'requested') return 'requested'

    return null
}

// The request this person is asked to answer, unless they closed it here ("Don't record") -- or null.
export function consentPromptFor(state, isDismissed) {
    const pending = state?.pendingConsent
    if (!pending || isDismissed(pending.recordingId)) return null

    return pending
}

// "Ask to record": the counsellor (canAsk is only ever true for them), when nothing is asked for or running.
export function showAskControl(state) {
    return state.canAsk === true && state.status === 'not_recording'
}

export function showWithdrawControl(state) {
    return state.canWithdraw === true
}

// Why an ask, agreement or withdrawal failed, as a code -- VideoRecordingControls.vue maps each to its lang line (keys
// stay literal for the i18n test). The server's own messages aren't translated, and a calm, general line is enough:
// the state is refreshed straight after, which hides a button that no longer applies.
export function askFailure(error) {
    const response = error?.response
    if (response?.status === 409 && response.data?.code === 'recording_in_progress') return 'in_progress'
    if (response?.status === 429) return 'too_many'

    return 'ask_failed'
}

export function agreeFailure(error) {
    const response = error?.response
    if (response?.status === 409) return 'no_longer_open'
    if (response?.status === 429) return 'too_many'

    return 'agree_failed'
}

export function withdrawFailure(error) {
    return error?.response?.status === 429 ? 'too_many' : 'withdraw_failed'
}

// "Don't record" only closes the prompt (there is no decline endpoint -- SCRUM-491): the request id is remembered so the
// prompt doesn't come back on the next refresh or rejoin, in sessionStorage (one tab, gone with it) with an in-memory
// copy when storage isn't available. Only the current request's id is kept: retainOnly() forgets the rest as soon as
// the server stops listing it.
export function createDismissedRequests(storage, sessionId) {
    const key = `tt.recording.dismissed.${sessionId}`
    let ids = new Set()

    try {
        const saved = JSON.parse(storage?.getItem(key) ?? '[]')
        if (Array.isArray(saved)) ids = new Set(saved.filter((id) => Number.isInteger(id)))
    } catch {
        // Unreadable or blocked storage: memory only.
    }

    function save() {
        try {
            if (ids.size) storage?.setItem(key, JSON.stringify([...ids]))
            else storage?.removeItem(key)
        } catch {
            // Memory only.
        }
    }

    return {
        has: (recordingId) => ids.has(recordingId),
        add(recordingId) {
            if (!Number.isInteger(recordingId) || ids.has(recordingId)) return
            ids.add(recordingId)
            save()
        },
        retainOnly(recordingId) {
            const next = new Set([...ids].filter((id) => id === recordingId))
            if (next.size === ids.size) return
            ids = next
            save()
        },
    }
}
