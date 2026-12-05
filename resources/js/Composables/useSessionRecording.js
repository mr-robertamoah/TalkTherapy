import { computed, ref, watch } from 'vue'
import axios from 'axios'
import {
    acceptsBroadcast,
    acceptsSnapshot,
    agreeFailure,
    askFailure,
    consentPromptFor,
    createDismissedRequests,
    dismissedRequestFor,
    indicatorFor,
    normalizeRecordingState,
    RECORDING_RESYNC_MS,
    stateAfterBroadcast,
    wantsPeriodicResync,
    withdrawFailure,
} from '@/Video/recordingPolicy'

// SCRUM-492 (TT-3.4e): a call's session-recording state, for VideoCallPanel.vue. Created by useVideoSession.js, which
// feeds it the join payload's `recording` key (applyJoin), the `video-session.recording-changed` broadcasts on the
// session channel it already holds (onBroadcast), and the provider SDK's own recording events (setProviderRecording),
// and starts/stops its syncing with the call's listeners (startSync/stopSync). The rules are in Video/recordingPolicy.js.
//
// - Versions: the highest version seen is kept; a broadcast that isn't higher is dropped, a snapshot that is older is
//   ignored. Only the last refresh asked for may apply (an earlier one landing late would bring back a prompt already
//   answered).
// - A broadcast changes the status at once (the indicator; not_recording also drops the prompt and the ask button) and
//   then refreshes from GET sessions.video.recording.state, since it doesn't say whether this person now has a request
//   to answer, or may still ask or withdraw.
// - While syncing (review fixes): a refresh when the websocket reconnects (a broadcast may have been missed), every
//   RECORDING_RESYNC_MS while something is asked for or recording, and once when the counsellor's pause after an
//   unanswered request ends (askAgainInSeconds) -- never a standing poll.
// - "Don't record" only remembers the request here (createDismissedRequests) -- it never calls the server; the panel
//   can reopen it while it's still open. A request just agreed to is hidden here until the refresh drops it.
// - Everything is reset when the session changes.
export default function useSessionRecording(session) {
    const state = ref(normalizeRecordingState(null))
    const providerRecording = ref(false)
    // 'ask' | 'agree' | 'withdraw' while that request is in flight, else null.
    const busy = ref(null)
    // A failure code from recordingPolicy.js (the controls map it to a line), or ''.
    const failure = ref('')
    // Bumped when the dismissed/agreed memory changes (neither set is reactive itself).
    const memoryChange = ref(0)

    let lastVersion = -1
    let refreshSeq = 0
    let dismissed = null
    let agreed = new Set()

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

    const isDismissed = (id) => dismissedRequests().has(id)
    const isAgreed = (id) => agreed.has(id)

    const indicator = computed(() => indicatorFor({ status: state.value.status, providerRecording: providerRecording.value }))
    const consentPrompt = computed(() => {
        memoryChange.value // dependency only
        return consentPromptFor(state.value, isDismissed, isAgreed)
    })
    const dismissedRequest = computed(() => {
        memoryChange.value // dependency only
        return dismissedRequestFor(state.value, isDismissed, isAgreed)
    })

    function applySnapshot(raw) {
        if (!raw) return false

        const next = normalizeRecordingState(raw)
        if (!acceptsSnapshot(lastVersion, next)) return false

        lastVersion = next.version
        state.value = next
        const pendingId = next.pendingConsent?.recordingId ?? null
        dismissedRequests().retainOnly(pendingId)
        agreed = new Set([...agreed].filter((id) => id === pendingId))
        memoryChange.value++
        scheduleAskAgain()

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
        state.value = stateAfterBroadcast(state.value, event.status)
        refresh()
    }

    async function refresh() {
        if (!session.value?.id) return

        const seq = ++refreshSeq
        try {
            const response = await axios.get(route('sessions.video.recording.state', session.value.id))
            if (seq === refreshSeq) applySnapshot(response.data)
        } catch {
            // Best effort: the next broadcast, resync or join refreshes again.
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

    // Names the wording version shown (security review M2): the server refuses any other with 409 wording_changed.
    async function agree() {
        const pending = consentPrompt.value
        if (!pending) return false

        const ok = await act('agree', () => axios.post(
            route('sessions.video.recording.agree', { sessionId: session.value.id, recordingId: pending.recordingId }),
            { wordingVersion: pending.wordingVersion },
        ), agreeFailure)

        if (ok) {
            agreed.add(pending.recordingId)
            memoryChange.value++
        }

        return ok
    }

    function withdraw() {
        return act('withdraw', () => axios.post(route('sessions.video.recording.withdraw', session.value.id)), withdrawFailure)
    }

    // "Don't record" (or closing the prompt): nothing is sent -- the request ends at its expiry like one nobody answered.
    function dismissConsent() {
        const recordingId = consentPrompt.value?.recordingId
        if (!recordingId) return

        dismissedRequests().add(recordingId)
        memoryChange.value++
    }

    // Review 4: back to the dialog for a request closed by mistake (still nothing sent).
    function reopenConsent() {
        const recordingId = dismissedRequest.value?.recordingId
        if (!recordingId) return

        dismissedRequests().remove(recordingId)
        memoryChange.value++
    }

    function setProviderRecording(active) {
        providerRecording.value = !!active
    }

    function clearFailure() {
        failure.value = ''
    }

    // --- syncing while in the call ---------------------------------------------------------------------------------

    let syncing = false
    let resyncTimer = null
    let askAgainTimer = null
    let boundConnection = null
    const onSocketConnected = () => refresh()

    function socketConnection() {
        try {
            return window.Echo?.connector?.pusher?.connection ?? null
        } catch {
            return null
        }
    }

    function scheduleResync() {
        clearInterval(resyncTimer)
        resyncTimer = null
        if (!syncing || !wantsPeriodicResync(state.value)) return

        resyncTimer = setInterval(() => {
            if (!busy.value) refresh()
        }, RECORDING_RESYNC_MS)
    }

    function scheduleAskAgain() {
        clearTimeout(askAgainTimer)
        askAgainTimer = null
        const seconds = state.value.askAgainInSeconds
        if (!syncing || !seconds) return

        askAgainTimer = setTimeout(refresh, (seconds + 1) * 1000)
    }

    // Only a change between "something going on" and not restarts the interval (not every refresh).
    watch(() => wantsPeriodicResync(state.value), scheduleResync)

    function startSync() {
        if (syncing) return
        syncing = true

        // Security review M1: a websocket that dropped and came back may have missed a broadcast.
        boundConnection = socketConnection()
        boundConnection?.bind?.('connected', onSocketConnected)
        scheduleResync()
        scheduleAskAgain()
    }

    function stopSync() {
        syncing = false
        boundConnection?.unbind?.('connected', onSocketConnected)
        boundConnection = null
        clearInterval(resyncTimer)
        clearTimeout(askAgainTimer)
        resyncTimer = null
        askAgainTimer = null
    }

    // Security review L3: nothing carries over to another session.
    watch(() => session.value?.id, (next, previous) => {
        if (next === previous) return

        refreshSeq++
        lastVersion = -1
        state.value = normalizeRecordingState(null)
        providerRecording.value = false
        failure.value = ''
        dismissed = null
        agreed = new Set()
        memoryChange.value++
        scheduleResync()
        scheduleAskAgain()
    })

    return {
        state, providerRecording, busy, failure, indicator, consentPrompt, dismissedRequest,
        applyJoin, onBroadcast, refresh, ask, agree, withdraw, dismissConsent, reopenConsent, setProviderRecording, clearFailure,
        startSync, stopSync,
    }
}
