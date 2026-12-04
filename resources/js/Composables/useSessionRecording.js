import { computed, ref } from 'vue'
import axios from 'axios'
import {
    acceptsBroadcast,
    acceptsSnapshot,
    agreeFailure,
    askFailure,
    consentPromptFor,
    createDismissedRequests,
    indicatorFor,
    normalizeRecordingState,
    withdrawFailure,
} from '@/Video/recordingPolicy'

// SCRUM-492 (TT-3.4e): a call's session-recording state, for VideoCallPanel.vue. Created by useVideoSession.js, which
// feeds it the join payload's `recording` key (applySnapshot), the `video-session.recording-changed` broadcasts on the
// session channel it already holds (onBroadcast), and the provider SDK's own recording events (setProviderRecording).
// The rules are in Video/recordingPolicy.js.
//
// - Versions: the highest version seen is kept; a broadcast that isn't higher is dropped, a snapshot that is older is
//   ignored. Only the last refresh asked for may apply (an earlier one landing late would bring back a prompt already
//   answered).
// - A broadcast changes the status at once (the indicator) and then refreshes from GET sessions.video.recording.state,
//   since it doesn't say whether this person now has a request to answer, or may still ask or withdraw.
// - "Don't record" only remembers the request here (createDismissedRequests) -- it never calls the server.
export default function useSessionRecording(session) {
    const state = ref(normalizeRecordingState(null))
    const providerRecording = ref(false)
    // 'ask' | 'agree' | 'withdraw' while that request is in flight, else null.
    const busy = ref(null)
    // A failure code from recordingPolicy.js (the controls map it to a line), or ''.
    const failure = ref('')
    // Bumped when a request is dismissed, so the prompt recomputes (the dismissed set itself isn't reactive).
    const dismissedChange = ref(0)

    let lastVersion = -1
    let refreshSeq = 0
    let dismissed = null

    function dismissedRequests() {
        if (!dismissed) {
            let storage = null
            try {
                storage = window.sessionStorage
            } catch {
                // Blocked storage: memory only.
            }
            dismissed = createDismissedRequests(storage, session.value?.id)
        }

        return dismissed
    }

    const indicator = computed(() => indicatorFor({ status: state.value.status, providerRecording: providerRecording.value }))
    const consentPrompt = computed(() => {
        dismissedChange.value // dependency only
        return consentPromptFor(state.value, (id) => dismissedRequests().has(id))
    })

    function applySnapshot(raw) {
        if (!raw) return false

        const next = normalizeRecordingState(raw)
        if (!acceptsSnapshot(lastVersion, next)) return false

        lastVersion = next.version
        state.value = next
        dismissedRequests().retainOnly(next.pendingConsent?.recordingId ?? null)

        return true
    }

    // The join payload: also invalidates any refresh still in flight from before it.
    function applyJoin(raw) {
        refreshSeq++
        applySnapshot(raw)
    }

    function onBroadcast(event) {
        if (!acceptsBroadcast(lastVersion, event)) return

        lastVersion = Number(event.version)
        state.value = { ...state.value, status: event.status }
        refresh()
    }

    async function refresh() {
        if (!session.value?.id) return

        const seq = ++refreshSeq
        try {
            const response = await axios.get(route('sessions.video.recording.state', session.value.id))
            if (seq === refreshSeq) applySnapshot(response.data)
        } catch {
            // Best effort: the next broadcast or join refreshes again.
        }
    }

    async function act(kind, request, failed) {
        if (busy.value) return false

        busy.value = kind
        failure.value = ''
        try {
            await request()
            return true
        } catch (error) {
            failure.value = failed(error)
            return false
        } finally {
            busy.value = null
            refresh()
        }
    }

    function ask() {
        return act('ask', () => axios.post(route('sessions.video.recording.ask', session.value.id)), askFailure)
    }

    function agree() {
        const recordingId = consentPrompt.value?.recordingId
        if (!recordingId) return Promise.resolve(false)

        return act('agree', () => axios.post(route('sessions.video.recording.agree', { sessionId: session.value.id, recordingId })), agreeFailure)
    }

    function withdraw() {
        return act('withdraw', () => axios.post(route('sessions.video.recording.withdraw', session.value.id)), withdrawFailure)
    }

    // "Don't record" (or closing the prompt): nothing is sent -- the request ends at its expiry like one nobody answered.
    function dismissConsent() {
        const recordingId = consentPrompt.value?.recordingId
        if (!recordingId) return

        dismissedRequests().add(recordingId)
        dismissedChange.value++
    }

    function setProviderRecording(active) {
        providerRecording.value = !!active
    }

    function clearFailure() {
        failure.value = ''
    }

    return {
        state, providerRecording, busy, failure, indicator, consentPrompt,
        applyJoin, onBroadcast, refresh, ask, agree, withdraw, dismissConsent, setProviderRecording, clearFailure,
    }
}
