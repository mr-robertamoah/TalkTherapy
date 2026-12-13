import { onMounted, ref } from 'vue'
import { fetchAnnounced } from '@/Composables/announcements'
import { linkedSessionId, sessionBelongsTo } from '@/Support/calendarAgenda'

// SCRUM-521 (UI-12): a therapy (or group) page opened with `?session=<id>` -- from the counsellor calendar -- opens
// that session's details. The session comes from api.sessions.show, which applies the same access rules as the page
// (EnsureUserCanAccessTherapyContentAction): a session the viewer may not see, or one from another therapy, opens
// nothing and `unavailable` turns true so the page can say so.
export default function useLinkedSession({ therapyId, therapyType, enabled = () => true }) {
    const linkedSession = ref(null)
    const unavailable = ref(false)

    onMounted(async () => {
        const id = linkedSessionId(window.location.search)
        if (!id || !enabled()) return

        const session = await fetchAnnounced(route('api.sessions.show', id))

        if (sessionBelongsTo(session, therapyId(), therapyType())) linkedSession.value = session
        else unavailable.value = true
    })

    function closeLinkedSession() {
        linkedSession.value = null
    }

    return { linkedSession, unavailable, closeLinkedSession }
}
