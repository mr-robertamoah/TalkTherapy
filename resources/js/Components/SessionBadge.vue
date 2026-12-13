<template>
    <div v-bind="$attrs" 
        class="rounded shadow-sm p-2 select-none cursor-pointer"
        :class="[isActive ? 'bg-green-300' : 'bg-white', fill ? 'w-full' : 'max-w-sm']"
    >
        <div 
            class="flex justify-start items-center overflow-hidden overflow-x-auto space-x-2"
            :class="{'pb-2': !session.status}"
        >
            <div v-if="session.status" class="text-xs rounded text-white p-1" :class="getStatusColor(session.status)">{{ getReadableStatus(session.status) }}</div>
            <div v-if="session.createdAt" class="text-xs text-nowrap my-2 w-fit ml-auto mr-2 text-gray-600">{{ toDiffForHumans(session.createdAt) }}</div>
        </div>
        <div class="capitalize text-gray-600 text-sm sm:text-base text-center font-bold tracking-wide px-2">
            {{ session.name }}
        </div>
        <div class="text-gray-600 text-xs sm:text-sm my-2 p-2 px-4" v-if="session.about">
            <span>{{ showMore ? session.about : (session.about.length > 100 ? session.about.slice(0, 100) + '...' : session.about) }}</span>
            <button
                @click.stop="toggleShowMore"
                v-if="session.about.length > 100"
                class="ml-2 text-xs bg-blue-100 hover:bg-blue-200 text-blue-700 px-2 py-1 rounded transition-colors duration-200"
            >{{ showMore ? 'Show Less' : 'Show More' }}</button>
        </div>
        <div class="flex justify-end items-center my-2">
            <button
                type="button"
                v-if="computedCanPerformActions"
                @click="() => showModal('actions')"
                class="ml-2 text-xs underline text-gray-600 cursor-pointer hover:text-blue-600 focus:outline-none focus:ring-2 focus:ring-indigo-500 rounded"
            >show actions</button>
            <button
                type="button"
                v-if="showDetails"
                @click="() => showModal('details')"
                class="ml-2 text-xs underline text-gray-600 cursor-pointer hover:text-blue-600 focus:outline-none focus:ring-2 focus:ring-indigo-500 rounded"
            >show details</button>
        </div>
    </div>

    <SessionModal
        :session="session"
        :show="modalData.type == 'details' && modalData.show"
        @close="closeModal"
        @updated="(updated) => { if (updated) emits('onUpdate', updated) }"
        v-if="session"
    />
    <SessionFormModal
        mode="edit"
        :session="session"
        :therapy="therapy"
        :therapy-type="therapyType"
        :show="modalData.type == 'update' && modalData.show"
        @close="closeModal"
        @saved="(data) => {
            if (data) emits('onUpdate', data)
        }"
        v-if="session && hasActions"
    />
    <MiniModal
        :show="modalData.type == 'actions' && modalData.show"
        title="Session actions"
        @close="closeModal"
        v-if="session"
    >
        <div v-if="modalData.type == 'actions'">

            <div class="p-4 flex flex-col items-center justify-center mx-auto w-[90%] md:w-[75%]">
                <template v-if="['FAILED', 'ABANDONED', 'HELD', 'HELD_CONFIRMATION', 'PENDING'].includes(session?.status)">
                    <PrimaryButton 
                        :disabled="session.status !== 'PENDING'"
                        class="mb-2 text-center" @click="() => showModal('update')">update</PrimaryButton>
                    <div 
                        v-if="session.status !== 'PENDING'"
                        class="text-sm text-center w-full my-2 text-gray-600"
                    >you cannot only update a pending session</div>
                    <PrimaryButton class="mb-2 text-center" @click="askDelete">delete</PrimaryButton>
                </template>
                <div v-else class="text-sm text-center w-full my-2 text-gray-600">you cannot perform actions when in session</div>
            </div>
        </div>
    </MiniModal>

    <ConfirmDialog v-bind="confirmDialog" @confirm="confirm" @cancel="cancel" />

    <Alert
        :show="alertData.show"
        :type="alertData.type"
        :message="alertData.message"
        :time="alertData.time"
        @close="clearAlertData"
    />
</template>

<script setup>
import useModal from '@/Composables/useModal';
import { usePage } from '@inertiajs/vue3';
import { computed, getCurrentInstance, onBeforeUnmount, ref, watch, watchEffect } from 'vue';
import SessionModal from './SessionModal.vue';
import MiniModal from './MiniModal.vue';
import ConfirmDialog from './ConfirmDialog.vue';
import useConfirm from '@/Composables/useConfirm';
import PrimaryButton from './PrimaryButton.vue';
import SessionFormModal from './SessionFormModal.vue';
import useAlert from '@/Composables/useAlert';
import useLocalDateTime from '@/Composables/useLocalDateTime';
import Alert from './Alert.vue';
import useShowMore from '@/Composables/useShowMore';
import useUtilities from '@/Composables/useUtilities';
import { createAnnouncementQueue, resolveAnnouncedSession } from '@/Composables/announcements';
import { acquireChannel } from '@/Composables/sharedChannel';

const { modalData, closeModal, showModal } = useModal()
// SCRUM-513: deleting is confirmed in its own dialog, over the actions menu (which closes once it's deleted).
const { dialog: confirmDialog, ask, confirm, cancel } = useConfirm()

function askDelete() {
    ask({
        title: 'Delete this session?',
        message: "The session is removed from this therapy for everyone in it. You can't undo this.",
        confirmLabel: 'delete session',
    }, () => deleteSession())
}
const { toDiffForHumans } = useLocalDateTime()
const { alertData, setAlertData, clearAlertData } = useAlert()
const showMore = ref(false)

function toggleShowMore() {
    showMore.value = !showMore.value
}

function getStatusColor(status) {
    const colors = {
        'PENDING': 'bg-yellow-500',
        'IN_SESSION': 'bg-green-500', 
        'IN_SESSION_CONFIRMATION': 'bg-blue-500',
        'HELD': 'bg-gray-500',
        'HELD_CONFIRMATION': 'bg-purple-500',
        'FAILED': 'bg-red-500',
        'ABANDONED': 'bg-orange-500'
    }
    return colors[status] || 'bg-gray-500'
}
const { getReadableStatus } = useUtilities()

const emits = defineEmits(['onUpdate', 'onDelete', 'onMessageCreated'])

const props = defineProps({
    session: {
        default: null
    },
    therapy: {
        default: null
    },
    // 'individual' | 'group' -- passed on to the edit form (SCRUM-508: a group session has no topics).
    therapyType: {
        type: String,
        default: 'individual'
    },
    isActive: {
        default: false
    },
    showIndicator: {
        default: true
    },
    hasActions: {
        default: true
    },
    showDetails: {
        default: true
    },
    listen: {
        default: true
    },
    // SCRUM-515: fill its column (the therapy page's lists) instead of stopping at max-w-sm.
    fill: {
        type: Boolean,
        default: false,
    },
})

const mainSession = ref(null)
const loading = ref(false)
// SCRUM-366: each live message is now fetched, so only fetch when a parent actually listens for
// it (DiscussionModal's badges don't), and subscribe to a session's channel once.
const hasMessageListener = !!getCurrentInstance()?.vnode.props?.onOnMessageCreated
let subscribedSessionId = null
// SCRUM-370: the session channel is shared with the chat, its video call and other badges, so a
// badge releases its own handle -- never Echo.leave(), which silenced the open chat.
let sessionChannel = null

onBeforeUnmount(() => sessionChannel?.release())

watchEffect(() => {
    const user = usePage().props.auth.user

    if (!user || !props.listen || !props.session?.id) return

    mainSession.value = {...props.session}
    if (subscribedSessionId === props.session.id) return
    subscribedSessionId = props.session.id
    const enqueueMessage = createAnnouncementQueue()
    const enqueueSession = createAnnouncementQueue(resolveAnnouncedSession)

    sessionChannel?.release()
    sessionChannel = acquireChannel(`sessions.${props.session.id}`)
    sessionChannel
        .listen('.message.created', (data) => {
            console.log(data, 'message created');
            if (!hasMessageListener || data.message?.fromUserId == user?.id)
                return

            enqueueMessage(data.message, (message) => emits('onMessageCreated', message))
        })
        // SCRUM-367: only the session's id arrives; it is fetched (null if no longer ours to see).
        .listen('.session.updated', (data) => {
            enqueueSession(data.sessionId, (session) => emits('onUpdate', session))
        })
})


const computedCanPerformActions = computed(() => {
    // !!user: a masked id is null (SCRUM-345), and a guest's undefined == null.
    const user = usePage().props.auth.user
    return props.hasActions && !!user && props.session?.userId == user.id
})

// SCRUM-513: only ever from the delete dialog -- a failure is returned for it to show (it stays open).
async function deleteSession() {
    loading.value = true    

    return await axios.delete(route(`api.sessions.delete`, { sessionId: props.session.id }))
        .then((res) => {
            console.log(res)
            
            setAlertData({
                message: 'Your session has been successfully deleted.',
                type: 'success',
                show: true,
            })
            emits('onDelete', res.data.session)
            closeModal()
        })
        .catch((err) => {
            console.log(err)

            return err.response?.data?.message || err.alert || 'Something unfortunate happened. Please try again later.'
        })
        .finally(() => {
            loading.value = false
        })
}
</script>