import { ref, computed, watch, watchEffect, onBeforeUnmount } from 'vue'
import { router, usePage } from '@inertiajs/vue3'
import useAlert from '@/Composables/useAlert'
import useEnums from '@/Composables/useEnums'
import { createAnnouncementQueue, resolveAnnouncedSession } from '@/Composables/announcements'
import { acquireChannel, acquireCounsellorChannel, acquireUserChannel } from '@/Composables/sharedChannel'
import { minutesUntilWindow } from '@/Composables/countdown'
import { isTherapyCounsellor, isTherapyCreator } from '@/Support/therapyRoles'
import { isActiveSession } from '@/Support/sessionStatus'

// SCRUM-374 QA: `alerts` is the page's own useAlert() -- the presence alerts ("X is already online",
// "just came online", "just went offline") used to go to a private useAlert() instance nothing
// rendered, so they never showed.
export default function useTherapyState(therapy, therapyType = 'individual', alerts = null) {
    const { SessionStatusEnum, DiscussionStatusEnum } = useEnums()
    const { setSuccessAlertData, setAlertData = null } = alerts ?? useAlert()
    // SCRUM-383 QA: the page's own follow-up when the group's membership changed (e.g. the creator's
    // member links, one of which a join may just have used).
    const onMembershipChanged = alerts?.onMembershipChanged ?? null
    
    // Reactive state
    const activeSession = ref(null)
    const activeDiscussion = ref(null)
    const recentSessions = ref([])
    const recentTopics = ref([])
    const discussions = ref({ page: 1, data: [] })
    const onlineParticipants = ref([])
    const listening = ref(false)
    const interval = ref(null)
    
    // Timer state
    const timer = ref({
        beforeStart: 0,
        beforeEnd: 0,
        set: false,
    })
    
    const userId = computed(() => usePage().props.auth.user?.id)
    
    const computedTherapy = computed(() => {
        return therapy.value?.data ? therapy.value.data : therapy.value
    })
    
    // SCRUM-602 (review): Support/therapyRoles.js -- a guest or a masked id never matches.
    const computedIsUser = computed(() => isTherapyCreator({ therapyType, therapy: computedTherapy.value, userId: userId.value }))

    const computedIsCounsellor = computed(() => isTherapyCounsellor({ therapyType, therapy: computedTherapy.value, userId: userId.value }))

    const computedIsParticipant = computed(() => {
        // For group therapy, also recognise a plain joined member (attached via the
        // group_therapy_user pivot, not just the creator/an assigned counsellor) -- mirrors the
        // GroupTherapy::isParticipant() fix on the backend (SCRUM-69/SCRUM-72).
        if (therapyType === 'group') {
            return computedIsUser.value || computedIsCounsellor.value || !!computedTherapy.value.isParticipant
        }
        return computedIsUser.value || computedIsCounsellor.value
    })
    
    const computedIsInSession = computed(() => {
        let session = activeSession?.value ?? computedTherapy.value?.activeSession
        
        return (
            [
                SessionStatusEnum.inSession,
                SessionStatusEnum.inSessionConfirmation,
                SessionStatusEnum.heldConfirmation,
            ].includes(session?.status) ||
            (session?.status == SessionStatusEnum.pending && timer.value.beforeStart < 5)
        )
    })
    
    // Timer functions
    // The header counts down to the active session, or to the active discussion when there is no
    // session still running.
    function timedItem() {
        const finished = [SessionStatusEnum.failed, SessionStatusEnum.abandoned, SessionStatusEnum.held]
        const session = activeSession.value && !finished.includes(activeSession.value.status) ? activeSession.value : null

        return session ?? activeDiscussion.value
    }

    function setTimers() {
        const value = timedItem()
        if (!value) return

        Object.assign(timer.value, minutesUntilWindow(value.startTime, value.endTime), { set: true })
    }

    // SCRUM-369: now that sessions and discussions change live, recount when the item being timed
    // changes -- e.g. the discussion header kept the session's countdown after the session ended.
    watch(
        () => [timedItem()?.id, timedItem() === activeSession.value],
        (now, before) => {
            if (!timer.value.set || (now[0] == before?.[0] && now[1] == before?.[1])) return
            clearInterval(interval.value)
            timer.value.set = false
            if (timedItem()) startTimer()
        }
    )
    
    function resetTimer() {
        timer.value.beforeEnd = 0
        timer.value.beforeStart = 0
    }
    
    function startTimer() {
        if (timer.value.set) return
        
        resetTimer()
        setTimers()
        
        interval.value = setInterval(() => {
            timer.value.beforeStart -= 1
            timer.value.beforeEnd -= 1
        }, 60000)
    }
    
    // WebSocket listening
    let counsellorChannel = null
    let therapyChannel = null
    // SCRUM-386: this page's own handle on users.{id}, shared with AuthenticatedLayout through
    // sharedChannel.js -- releasing it removes only this page's handlers.
    let userChannel = null

    let leftPage = false

    function releaseUserChannel() {
        userChannel?.release()
        userChannel = null
    }

    // SCRUM-73: drop the group's channel before going elsewhere.
    function releaseTherapyChannel() {
        therapyChannel?.release()
        therapyChannel = null
    }

    // SCRUM-73: this account left the group -- from this page (UnifiedTherapy) or another tab
    // (GroupTherapyLeftEvent). Whichever comes first goes home; the other does nothing.
    function leaveGroupPage() {
        if (leftPage) return
        leftPage = true
        releaseUserChannel()
        releaseTherapyChannel()
        router.visit(route('home'))
    }

    function listenToTherapy(currentTherapy) {
        const channelName = therapyType === 'group' 
            ? `groupTherapies.${currentTherapy.id}`
            : `therapies.${currentTherapy.id}`
            
        // SCRUM-372: only participants may join the therapy's presence channel (routes/channels.php);
        // anyone else browsing a public therapy got a 403 from /broadcasting/auth on every visit.
        therapyChannel?.release()
        therapyChannel = null
        if (computedIsParticipant.value) {
            // SCRUM-357: members are listed by a per-channel key, never a user id -- this browser's own
            // key is the channel's `members.me`, so each entry is marked with whether it's us.
            // SCRUM-374: through sharedChannel.js like the other shared channels -- released, never
            // left, so another holder of the same therapy channel keeps it.
            const channel = acquireChannel(channelName, { presence: true })
            therapyChannel = channel
            const ownPresenceId = () => channel.me()

            channel
                .here((users) => {
                    onlineParticipants.value = users.map((u) => ({ ...u, isMe: u.id === ownPresenceId() }))
                
                    let otherUser = onlineParticipants.value.find((u) => !u.isMe)
                    if (!otherUser) return
                
                    setSuccessAlertData({
                        message: `${otherUser.name} is already online.`,
                        time: 4000,
                    })
                })
                .joining((user) => {
                    let found = onlineParticipants.value.find((u) => u.id == user.id)
                    if (found) return
                
                    onlineParticipants.value.push({ ...user, isMe: false })
                    setSuccessAlertData({
                        message: `${user.name} just came online.`,
                        time: 4000,
                    })
                })
                .leaving((user) => {
                    // SCRUM-514 (review N10): splice(-1, 1) would drop the last person listed instead.
                    const index = onlineParticipants.value.findIndex((u) => u.id == user.id)
                    if (index !== -1) onlineParticipants.value.splice(index, 1)
                    setSuccessAlertData({
                        message: `${user.name} just went offline.`,
                        time: 4000,
                    })
                })
                // SCRUM-367: session broadcasts carry only the session's id ({ sessionId }); it is
                // fetched (and dropped if this viewer may no longer see it), in arrival order.
                .listen(`.session.started`, (data) => {
                    enqueueSession(data.sessionId, (session) => {
                        activeSession.value = session
                        updateSessionOrTopic(session)
                        startTimer()
                    })
                })
                .listen(`.session.updated`, (data) => refreshSession(data.sessionId))
                .listen(`.session.topic.set`, (data) => refreshSession(data.sessionId))
                .listen(`.session.topic.unset`, () => {
                    if (activeSession.value) {
                        activeSession.value.currentTopic = null
                    }
                })
                // SCRUM-288: a 1:1 client was paused or resumed (no payload) -- reload the therapy so
                // the counsellor's banner and controls follow.
                .listen(`.therapy.access-changed`, () => router.reload({ only: ['therapy'], preserveScroll: true }))
                // SCRUM-73: someone joined or left the group (no payload) -- refetch its member count,
                // paused members..., and whatever else the page shows about its membership.
                .listen(`.group-therapy.membership-changed`, () => {
                    router.reload({ only: ['therapy'], preserveScroll: true })
                    onMembershipChanged?.()
                })
        }

        // On this account's own channel, about this group only.
        releaseUserChannel()
        if (therapyType === 'group' && userId.value) {
            const isThisGroup = (data) => data?.groupTherapyId == currentTherapy.id

            userChannel = acquireUserChannel(userId.value)
            userChannel
                // SCRUM-73: this account left the group in another tab or window -- leave its page
                // and channel.
                .listen('.group-therapy.left', (data) => {
                    if (isThisGroup(data)) leaveGroupPage()
                })
                // SCRUM-386: someone asked to join this group (sent to its creator only, ids only).
                // The Membership box reads `pendingMembershipRequest` -- the latest pending membership
                // request from OR to the viewer (GroupTherapy::pendingMembershipRequestFor()), so for
                // the creator it is the incoming one -- refetched through the page's own props, which
                // mask an anonymous requester. A neutral notice: nothing has succeeded or failed.
                .listen('.group-therapy.membership-requested', (data) => {
                    if (!isThisGroup(data)) return
                    router.reload({ only: ['pendingMembershipRequest'], preserveScroll: true })
                    const notice = { message: 'Someone has asked to join this group therapy.', time: 6000 }
                    if (setAlertData) setAlertData({ ...notice, type: 'info' })
                    else setSuccessAlertData(notice)
                })
        }

        // SCRUM-367: discussions are counsellors-only, so they arrive on this counsellor's own
        // channel, never the therapy's -- only those about this therapy are handled here. The
        // channel is shared with AuthenticatedLayout (SCRUM-368: see sharedChannel.js).
        counsellorChannel?.release()
        counsellorChannel = acquireCounsellorChannel(usePage().props.auth.user?.counsellor?.id)
        counsellorChannel
            ?.listen('.discussion.started', onDiscussionStarted)
            .listen('.discussion.updated', onDiscussionUpdated)
    }

    const enqueueSession = createAnnouncementQueue(resolveAnnouncedSession)

    // SCRUM-369: a session shown on this page -- the active one, or a card in "Most Recent
    // Sessions" -- is refetched when it changes, and every place showing it is updated, so the
    // card no longer says "in session" after the session was abandoned.
    //
    // Session-join fixes: a session that is now active (e.g. moved to start now, or started by the other side before the
    // minute's session.started) becomes the page's active session, shown or not -- unless the page already has one that
    // is active or waiting on someone -- so "Start session" appears without a reload.
    function keepsActiveSession() {
        const current = activeSession.value
        return !!current && (isActiveSession(current) || current.status === SessionStatusEnum.heldConfirmation)
    }

    // Cost: while the page has no active session, every session.updated on this therapy is fetched to see whether it is
    // active now -- the broadcast carries only the id, and the fetch (api.sessions.show) applies the payment gate, so the
    // page can't decide from the broadcast alone. One small request per change; a therapy's sessions change rarely.
    function refreshSession(sessionId) {
        if (!sessionId) return
        const shown = activeSession.value?.id == sessionId || recentSessions.value.some((s) => s.id == sessionId)
        if (!shown && keepsActiveSession()) return
        enqueueSession(sessionId, (session) => {
            updateSessionOrTopic(session)
            if (activeSession.value?.id == session.id || keepsActiveSession() || !isActiveSession(session)) return
            activeSession.value = session
            startTimer()
        })
    }

    function isAboutThisTherapy(discussion) {
        const forType = therapyType === 'group' ? 'GroupTherapy' : 'Therapy'
        return discussion?.forType === forType && discussion?.forId == computedTherapy.value?.id
    }

    function onDiscussionStarted(data) {
        if (!isAboutThisTherapy(data.discussion)) return
        activeDiscussion.value = data.discussion
        startTimer()
    }

    function onDiscussionUpdated(data) {
        if (!isAboutThisTherapy(data.discussion)) return
        const index = discussions.value.data.findIndex((d) => d.id == data.discussion.id)
        if (index !== -1) discussions.value.data.splice(index, 1, data.discussion)

        if (activeDiscussion.value?.id == data.discussion.id) {
            activeDiscussion.value.status = data.discussion.status
        }
    }
    
    // Session/Topic management
    function updateSessionOrTopic(item) {
        if (item.isSession) {
            if (activeSession.value?.id == item.id) {
                activeSession.value = item
            }
            
            const sessionIndex = recentSessions.value.findIndex((session) => session.id == item.id)
            if (sessionIndex !== -1) {
                recentSessions.value.splice(sessionIndex, 1, item)
            }
            return
        }
        
        const topicIndex = recentTopics.value.findIndex((topic) => topic.id == item.id)
        if (topicIndex !== -1) {
            recentTopics.value.splice(topicIndex, 1, item)
        }
    }
    
    function deleteSessionOrTopic(item) {
        if (item.isSession) {
            const sessionIndex = recentSessions.value.findIndex((session) => session.id == item.id)
            if (sessionIndex !== -1) {
                recentSessions.value.splice(sessionIndex, 1)
            }
            return
        }
        
        const topicIndex = recentTopics.value.findIndex((topic) => topic.id == item.id)
        if (topicIndex !== -1) {
            recentTopics.value.splice(topicIndex, 1)
        }
    }
    
    function addSessionOrTopic(item) {
        if (item.isSession) {
            recentSessions.value = [item, ...recentSessions.value]
            return
        }
        
        recentTopics.value = [item, ...recentTopics.value]
    }
    
    // Cleanup
    onBeforeUnmount(() => {
        timer.value.set = false
        
        if (interval.value) {
            clearInterval(interval.value)
        }
        
        // Each handle knows its own channel; released whatever the page state.
        therapyChannel?.release()
        therapyChannel = null

        counsellorChannel?.release()
        counsellorChannel = null

        releaseUserChannel()
    })
    
    return {
        // State
        activeSession,
        activeDiscussion,
        recentSessions,
        recentTopics,
        discussions,
        onlineParticipants,
        listening,
        timer,
        
        // Computed
        computedTherapy,
        computedIsUser,
        computedIsCounsellor,
        computedIsParticipant,
        computedIsInSession,
        userId,
        
        // Methods
        startTimer,
        resetTimer,
        listenToTherapy,
        releaseTherapyChannel,
        leaveGroupPage,
        updateSessionOrTopic,
        deleteSessionOrTopic,
        addSessionOrTopic,
    }
}