<template>
    <!-- SCRUM-613: with no session running, one session picker (a native select: one tap, the keyboard's own) in place of
         the old sessions/topics checkboxes and sideways cards. It opens on the latest session with messages. -->
    <div
        class="w-full mb-2"
        v-if="showSessions"
    >
        <label for="chat-session-picker" class="block text-sm font-medium text-gray-700 mb-1">{{ t('therapy.chat.picker.label') }}</label>
        <div class="flex flex-wrap items-stretch gap-2">
            <select
                id="chat-session-picker"
                :value="selectedSession?.id ?? ''"
                :disabled="computedFiltersDisabled || (!sessions.length && loading)"
                class="min-h-[44px] min-w-0 flex-1 basis-56 rounded-md border-gray-300 bg-white text-sm text-gray-900 shadow-sm focus:border-indigo-500 focus:ring-indigo-500 disabled:opacity-60"
                @change="(e) => pickSession(e.target.value)"
            >
                <option value="" disabled>{{ loading && !sessions.length ? t('therapy.chat.picker.loading') : t('therapy.chat.picker.choose') }}</option>
                <optgroup v-if="computedPickerGroups.withMessages.length" :label="t('therapy.chat.picker.with_messages')">
                    <option v-for="s in computedPickerGroups.withMessages" :key="s.id" :value="s.id">{{ sessionOptionLabel(s) }}</option>
                </optgroup>
                <optgroup v-if="computedPickerGroups.withoutMessages.length" :label="t('therapy.chat.picker.without_messages')">
                    <option v-for="s in computedPickerGroups.withoutMessages" :key="s.id" :value="s.id">{{ sessionOptionLabel(s) }}</option>
                </optgroup>
            </select>
            <button
                v-if="pages.session && sessions.length"
                type="button"
                :disabled="loading"
                class="min-h-[44px] shrink-0 rounded-md border border-gray-300 bg-white px-3 text-sm font-medium text-gray-700 shadow-sm hover:bg-gray-50 focus:outline-none focus-visible:ring-2 focus-visible:ring-indigo-500 disabled:opacity-60"
                @click="getSessions"
            >{{ t('therapy.chat.picker.more') }}</button>
        </div>
    </div>
    <div v-else-if="computedGroupVideoNeedsConsent" class="flex my-2 p-2 justify-start items-center overflow-hidden overflow-x-auto space-x-2">
            <!-- SCRUM-514: start / end / abandon and "join video" moved to the page's session status bar
                 (SessionStatusBar); only a group minor's video-consent note stays here, beside the call it is about. -->
            <span
                class="min-w-0 shrink whitespace-normal text-sm text-gray-600">Video calls in a group need a parent or guardian's consent first.</span>
            <PrimaryButton
                :disabled="askingForVideoConsent"
                @click="askForGroupVideoConsent" class="shrink-0">ask a parent or guardian</PrimaryButton>
            <button
                type="button"
                class="shrink-0 text-sm text-gray-700 underline"
                @click="() => router.reload()">check again</button>
    </div>
    <VideoCallPanel
        v-if="computedCanJoinVideo && videoActive"
        :session="activeSession"
        @close="videoActive = false"
    />
    <TherapyPausedBanner v-if="(computedAccessPaused || therapy?.pausedMembers?.length) && isParticipant" :viewer-paused="computedViewerPaused" :therapy="therapy" :therapy-type="therapyType" class="mb-2" />
    <!-- SCRUM-516: chatting (the active session, on the chat page) this fills the height it's given: the messages are the
         one thing that scrolls, the message box (ChatComposer) stays at the bottom. -->
    <div v-bind="$attrs" class="relative flex flex-col items-center" :class="computedChatMode ? 'min-h-0' : 'min-h-[500px] justify-center'">
        <div v-if="therapy.status == 'PENDING' && !isParticipant"
            class="flex absolute top-0 left-0 w-full h-full bg-gray-500 justify-center items-center text-white text-sm bg-opacity-75 rounded z-[1]">
            <div class="bg-white p-4 rounded-lg shadow-lg text-gray-700 text-center">
                <div class="font-semibold mb-2">Therapy Pending</div>
                <div class="text-sm">This therapy is awaiting approval or counsellor assignment</div>
            </div>
        </div>
        <!-- SCRUM-613: a counsellor's topics -- the current one, and one tap to the list (set as current, view its
             messages, new topic). Topics are 1:1-only (SCRUM-380). -->
        <div
            v-if="computedCanManageTopics"
            class="w-full shrink-0 mb-2 flex flex-wrap items-center gap-2 rounded-lg border border-gray-200 bg-white px-3 py-1"
        >
            <div class="min-w-0 flex-1 text-sm text-gray-700 truncate">
                {{ currentTopic ? t('therapy.chat.topics.current', { topic: currentTopic.name }) : (computedChatMode ? t('therapy.chat.topics.none') : '') }}
            </div>
            <button
                type="button"
                aria-haspopup="dialog"
                class="min-h-[44px] shrink-0 rounded-md border border-gray-300 bg-white px-3 text-sm font-medium text-gray-700 hover:bg-gray-50 focus:outline-none focus-visible:ring-2 focus-visible:ring-indigo-500"
                @click="openTopics"
            >{{ t('therapy.chat.topics.open') }}</button>
        </div>
        <!-- SCRUM-613: offered only when a message in view has a topic. -->
        <div v-if="computedTopicOptions.length" class="w-full shrink-0 mb-2 flex items-center gap-2">
            <label for="chat-topic-filter" class="shrink-0 text-sm font-medium text-gray-700">{{ t('therapy.chat.topic_filter.label') }}</label>
            <select
                id="chat-topic-filter"
                :value="topicFilter?.id ?? ''"
                class="min-h-[44px] min-w-0 flex-1 rounded-md border-gray-300 bg-white text-sm text-gray-900 shadow-sm focus:border-indigo-500 focus:ring-indigo-500"
                @change="(e) => pickTopic(e.target.value)"
            >
                <option value="">{{ t('therapy.chat.topic_filter.all') }}</option>
                <option v-for="topic in computedTopicOptions" :key="topic.id" :value="topic.id">{{ topic.name }}</option>
            </select>
        </div>
        <div
            v-if="topicFilter"
            role="status"
            class="w-full shrink-0 mb-2 flex items-center justify-between gap-2 rounded-lg border border-indigo-200 bg-indigo-50 pl-3 pr-1 text-sm text-indigo-900"
        >
            <span class="min-w-0 py-2">{{ t('therapy.chat.topic_filter.showing', { topic: topicFilter.name }) }}</span>
            <button
                type="button"
                class="min-h-[44px] shrink-0 rounded-md px-3 font-medium underline hover:bg-indigo-100 focus:outline-none focus-visible:ring-2 focus-visible:ring-indigo-500"
                @click="clearTopicFilter"
            >{{ t('therapy.chat.topic_filter.clear') }}</button>
        </div>
        <SessionNotesPanel
            v-if="isCounsellor && selectedSession?.id && !topicFilter"
            class="w-full shrink-0 mb-2"
            :session="selectedSession"
        />
        <div
            class="rounded-lg bg-stone-200 w-full mb-2 flex flex-col"
            :class="computedChatMode ? 'flex-1 min-h-[10rem]' : 'min-h-[400px] h-full shrink'"
        >
            <div class="relative p-2 overflow-hidden overflow-y-auto space-y-2 flex items-center flex-col"
                :class="[computedChatMode ? 'flex-1 min-h-0' : 'h-[350px]', {'justify-end': chatMessages?.length <= 3}]"
                id="message_area"
                ref="messageArea"
            >
                <div v-if="setting.show" class="text-sm p-2 text-green-900 bg-green-100 border border-green-200 rounded my-2 w-full text-center sticky top-1">{{ setting.type === 'unsetting' ? t('therapy.chat.topics.unsetting') : t('therapy.chat.topics.setting') }}</div>
                <div v-if="getting" role="status" class="w-full text-center text-sm text-gray-600">{{ t('therapy.chat.loading') }}</div>
                <div v-if="!getting && !computedMessagesPage && chatMessages.length" class="w-full text-center text-xs text-gray-600">{{ t('therapy.chat.no_older') }}</div>
                <div v-if="!getting && computedMessagesPage > 1" class="w-full">
                    <button
                        type="button"
                        :aria-label="t('therapy.chat.load_older')"
                        :title="t('therapy.chat.load_older')"
                        @click="loadOlder"
                        class="block mx-auto min-w-[44px] min-h-[44px] p-2 text-lg text-gray-600 rounded-md hover:bg-stone-300 focus:outline-none focus-visible:ring-2 focus-visible:ring-indigo-500"><span aria-hidden="true">...</span></button>
                </div>
                <template v-if="chatMessages.length">
                    <MessageBadge
                        v-for="(msg, idx) in chatMessages.toReversed()"
                        :key="messageKey(msg, idx)"
                        :idx="idx"
                        :id="`message_${idx}`"
                        :msg="msg"
                        :item="selectedSession"
                        :current-topic="currentTopic"
                        :topic-name="topicLabel(msg)"
                        :is-counsellor="isCounsellor"
                        :allow-actions="computedCanSendMessage"
                        :current-reply="message.replying?.id && message.replying?.id == msg.id"
                        @unset-topic="clickedUnsetTopic"
                        @on-success="(data, i, key) => replaceSentMessage(data, i, key)"
                        @on-update="(data) => replaceOldMessage(data)"
                        @select-as-reply="(data) => selectAsReply(data, idx)"
                        @select-for-update="(data) => selectForUpdate(data, idx)"
                        :is-participant="isParticipant"
                    />
                </template>
                <div
                    v-else-if="!getting"
                    class="text-gray-600 text-sm font-semibold w-full flex justify-center items-center text-center px-4 my-auto"
                    :class="computedChatMode ? 'flex-1 py-8' : 'h-[300px]'"
                >{{ computedEmptyText }}</div>

                <button
                    v-if="receivedMessages"
                    type="button"
                    :aria-label="t('therapy.chat.new_messages')"
                    @click="() => {
                        scrollToBottom()
                        receivedMessages = 0
                    }"
                    class="w-fit sticky ml-auto bottom-0 right-1 flex bg-gray-600 text-gray-300 rounded-full p-2 text-center focus:outline-none focus-visible:ring-2 focus-visible:ring-indigo-500">
                    <span aria-hidden="true" class="text-base text-center text-white w-4 h-4 flex justify-center items-center">▼</span>
                    <span aria-hidden="true" class="absolute -top-2 -right-1 text-xs rounded-full bg-gray-300 text-gray-600 w-4 h-4 flex justify-center items-center">{{ receivedMessages }}</span>
                </button>
            </div>
        </div>

        <ChatComposer
            v-if="computedChatMode"
            v-model="message.content"
            :replying="message.replying"
            :editing="!!message.id"
            :files="files"
            :can-send="computedHasMessage"
            :read-only="!computedCanSendMessage"
            :loading="getting && !chatMessages.length"
            @send="sendComposedMessage"
            @cancel-reply="removeReply"
            @cancel-edit="resetMessage"
            @remove-file="removeUploadFile"
            @attach="clickedIcon"
        >
            <template #status>
                <div
                    v-if="therapyType === 'individual' && otherPartyTyping"
                    class="text-xs text-gray-500 italic mb-1"
                >typing&hellip;</div>
                <!-- SCRUM-68: who else is typing in this session's chat (names from the group's presence list). -->
                <div
                    v-if="therapyType === 'group'"
                    class="text-xs text-gray-500 italic mb-1 min-h-4"
                    role="status"
                    aria-live="polite"
                >{{ groupTypingLabel }}</div>
            </template>
            <!-- SCRUM-361: confidential is only offered when the message has one recipient -- with
                 none, only the sender could ever read it (the server refuses that too). -->
            <template #options>
                <div v-if="computedCanMarkConfidential" class="mb-2">
                    <label class="inline-flex items-center gap-2 text-sm text-gray-700 cursor-pointer select-none">
                        <input
                            v-model="message.confidential"
                            type="checkbox"
                            class="rounded border-gray-300 text-indigo-600 shadow-sm focus:ring-indigo-500"
                        />
                        Confidential
                    </label>
                    <p v-if="message.confidential" class="mt-1 text-xs text-gray-600">
                        Only you and the person you're writing to can read this. If this conversation is reported, an
                        administrator may read it; every read is recorded, and when the review closes the person who reported
                        and the person it's about are told whether confidential messages were read.
                        <a :href="route('privacy') + '#confidential-messages'" target="_blank" class="underline text-gray-700 hover:text-gray-900">Learn more</a>
                    </p>
                </div>
            </template>
        </ChatComposer>

        <input
            type="file"
            name="messageFiles"
            ref="messageFilesInput"
            @change="changeFile"
            class="hidden" id="messageFiles" multiple accept="image/*">

        <!-- SCRUM-613: the counsellor's topics, each action one tap. -->
        <MiniModal
            :show="modalData.show && modalData.type === 'topics'"
            :title="t('therapy.chat.topics.title')"
            @close="closeModal"
        >
            <div class="space-y-3">
                <div class="flex flex-wrap gap-2">
                    <PrimaryButton class="min-h-[44px]" @click="clickedCreateTopic">{{ t('therapy.chat.topics.create') }}</PrimaryButton>
                    <button
                        v-if="currentTopic && computedCanSetTopic"
                        type="button"
                        :disabled="setting.show"
                        class="min-h-[44px] rounded-md border border-gray-300 bg-white px-3 text-sm font-medium text-gray-700 hover:bg-gray-50 focus:outline-none focus-visible:ring-2 focus-visible:ring-indigo-500 disabled:opacity-60"
                        @click="clickedUnsetTopic"
                    >{{ t('therapy.chat.topics.end') }}</button>
                </div>
                <ul v-if="topics.length" class="divide-y divide-gray-200 rounded-lg border border-gray-200">
                    <li v-for="topic in topics" :key="topic.id" class="flex flex-wrap items-center gap-2 p-2">
                        <span class="min-w-0 flex-1 basis-32 break-words text-sm text-gray-900">{{ topic.name }}</span>
                        <span v-if="currentTopic?.id == topic.id" class="shrink-0 rounded bg-green-100 px-2 py-1 text-xs font-medium text-green-900">{{ t('therapy.chat.topics.is_current') }}</span>
                        <button
                            v-else-if="computedCanSetTopic"
                            type="button"
                            :disabled="setting.show"
                            :aria-label="t('therapy.chat.topics.set_current_label', { topic: topic.name })"
                            class="min-h-[44px] shrink-0 rounded-md border border-gray-300 bg-white px-3 text-sm text-gray-700 hover:bg-gray-50 focus:outline-none focus-visible:ring-2 focus-visible:ring-indigo-500 disabled:opacity-60"
                            @click="setCurrentTopic(topic)"
                        >{{ t('therapy.chat.topics.set_current') }}</button>
                        <button
                            type="button"
                            :aria-label="t('therapy.chat.topics.view_label', { topic: topic.name })"
                            class="min-h-[44px] shrink-0 rounded-md border border-gray-300 bg-white px-3 text-sm text-gray-700 hover:bg-gray-50 focus:outline-none focus-visible:ring-2 focus-visible:ring-indigo-500"
                            @click="viewTopicMessages(topic)"
                        >{{ t('therapy.chat.topics.view') }}</button>
                    </li>
                </ul>
                <p v-else-if="topicsLoaded" class="text-sm text-gray-600">{{ t('therapy.chat.topics.empty') }}</p>
                <p v-else role="status" class="text-sm text-gray-600">{{ t('therapy.chat.topics.loading') }}</p>
                <button
                    v-if="pages.topic && topics.length"
                    type="button"
                    :disabled="loadingTopics"
                    class="min-h-[44px] w-full rounded-md border border-gray-300 bg-white px-3 text-sm font-medium text-gray-700 hover:bg-gray-50 focus:outline-none focus-visible:ring-2 focus-visible:ring-indigo-500 disabled:opacity-60"
                    @click="getTopics"
                >{{ t('therapy.chat.topics.more') }}</button>
            </div>
        </MiniModal>

        <TopicFormModal
            mode="create"
            :show="modalData.show && modalData.type == 'topic'"
            :therapy="therapy"
            @close="closeModal"
            @saved="(data) => {
                topics = [data, ...topics]
                emits('created', data)
            }"
        />

        <MediaCapture
            :show="mediaCaptureData.show"
            :type="mediaCaptureData.type"
            @close="closeMediaCapture"
            @send-file="(file) => {
                files = [file, ...files]
            }"
        />

        <Alert
            :show="alertData.show"
            :type="alertData.type"
            :message="alertData.message"
            :time="alertData.time"
            @close="clearAlertData"
        />
    </div>
</template>

<script setup>
import { computed, nextTick, onBeforeUnmount, onMounted, reactive, ref, watch, watchEffect } from 'vue';
import { default as _ } from 'lodash';
import ChatComposer from './ChatComposer.vue';
import useAuth from '@/Composables/useAuth';
import TopicFormModal from '@/Components/TopicFormModal.vue';
import PrimaryButton from './PrimaryButton.vue';
import MessageBadge from './MessageBadge.vue';
import useModal from '@/Composables/useModal';
import useMessage from '@/Composables/useMessage';
import Alert from './Alert.vue';
import useAlert from '@/Composables/useAlert';
import MediaCapture from './MediaCapture.vue';
import { router, usePage } from '@inertiajs/vue3';
import MiniModal from './MiniModal.vue';
import useConnectionStatus from '@/Composables/useConnectionStatus';
import SessionNotesPanel from './SessionNotesPanel.vue';
import VideoCallPanel from './VideoCallPanel.vue';
import TherapyPausedBanner from './TherapyPausedBanner.vue';
import { createAnnouncementQueue } from '@/Composables/announcements';
import { acquireChannel } from '@/Composables/sharedChannel';
import useTypingIndicator from '@/Composables/useTypingIndicator';
import useFormat from '@/Composables/useFormat';
import { confirmsOtherSide, sessionActionGates } from '@/Support/sessionStatus';
import { defaultSession, ensureEntry, mergeSession, nextPage, pickerGroups, prependMessage, replaceMessage, replaceSent, topicNames, topicsInView } from '@/Support/chatFilter';
import { forgetSend, newSendKey } from '@/Support/sendOnce';
import { t } from '@/Support/i18n';

const { goToLogin } = useAuth()
const {
    message, files, computedHasMessage, messageFilesInput, messageArea, changeFile,
    resetMessage, clickedIcon, mediaCaptureData, closeMediaCapture, removeUploadFile, scrollToBottom,
    selectForUpdate, selectAsReply, removeReply, sendMessage
} = useMessage()
const { alertData, setFailedAlertData, clearAlertData, setSuccessAlertData } = useAlert()
const { modalData, showModal, closeModal } = useModal()
const { bindConnectionStatus, unbindConnectionStatus } = useConnectionStatus({
    onDisconnected: () => setFailedAlertData({
        message: 'Connection lost. Trying to reconnect...',
        time: 6000,
    }),
    onReconnected: () => setSuccessAlertData({
        message: 'Connection restored.',
        time: 3000,
    }),
})

const emits = defineEmits([
    'updateActiveSession', 'created', 'updated', 'deleted',
    'doneUpdating', 'doneDeleting', 'setTopic'
])

const props = defineProps({
    therapy: {
        default: null
    },
    therapyType: {
        type: String,
        default: 'individual'
    },
    newSession: {
        default: null
    },
    updatedSessionOrTopic: {
        default: null
    },
    showSessions: {
        default: true
    },
    deletedSessionOrTopic: {
        default: null
    },
    activeSession: {
        default: null
    },
    isParticipant: {
        default: false,
        type: Boolean
    },
    isUser: {
        default: false,
        type: Boolean
    },
    isCounsellor: {
        default: false,
        type: Boolean
    }
})


const userId = usePage().props.auth.user?.id
const { formatDate } = useFormat()
const loading = ref(false)
const getting = ref(false)
const setting = ref({show: false, type: ''})
const listening = ref(false)
// The next page of the session list and the topic list to ask for (0: none left).
const pages = ref({
    session: 1,
    topic: 1,
})
const currentTopic = ref(null)
// SCRUM-613: the session whose messages are shown (the running one while chatting), and the topic they are filtered
// by -- that topic's messages from every session -- or null.
const selectedSession = ref(null)
const topicFilter = ref(null)
const receivedMessages = ref(0)
const otherPartyTyping = ref(false)
let typingIdleTimer = null
// TT-3.1c/SCRUM-276: display state -- VideoCallPanel.vue owns the actual video
// session's own lifecycle (it joins on mount, leaves on unmount); this only decides whether
// that component is mounted at all. SCRUM-514: the page's (v-model:video-active) -- its session status bar's
// "Join video" opens the call.
const videoActive = defineModel('videoActive', { type: Boolean, default: false })
const sessions = ref([])
const sessionsLoaded = ref(false)
const chatMessages = ref([])
// Each session's and each topic's messages, newest first (Support/chatFilter.js ensureEntry).
const messages = reactive({
    sessions: {},
    topics: {},
})
const topics = ref([])
const topicsLoaded = ref(false)
const loadingTopics = ref(false)

// SCRUM-370: declared before the watchers below -- they call listenToMessages() during setup.
let sessionChannel = null

// SCRUM-613: chatting -- the running session, its messages, and (1:1) the therapy's topics for the counsellor's list.
// Not chatting -- the session list, opened on the latest session with messages.
watch(() => [props.showSessions, props.activeSession?.id], () => {
    if (!props.showSessions && props.activeSession?.id) {
        topicFilter.value = null
        selectedSession.value = props.activeSession
        handleSelectedSessionChange()
        listenToMessages()
        return
    }

    if (props.showSessions && !sessionsLoaded.value) getSessions()
}, { immediate: true })
// The running session's own updates (its status, its topics) reach what is shown.
watch(() => props.activeSession, (session) => {
    if (session?.id && selectedSession.value?.id === session.id) selectedSession.value = session
})
watchEffect(() => {
    if (props.activeSession?.currentTopic && currentTopic.value?.id !== props.activeSession?.currentTopic?.id) {
        currentTopic.value = props.activeSession?.currentTopic
        addCurrentTopicToChat()
        return
    }

    if (!props.activeSession?.currentTopic && currentTopic.value?.id && !props.isCounsellor)
        removeCurrentTopicFromChat()
})

watch(() => props.updatedSessionOrTopic?.id, () => {
    if (!props.updatedSessionOrTopic?.id) return

    const updated = props.updatedSessionOrTopic
    const list = updated.isSession ? sessions : topics
    const idx = list.value.findIndex((s) => s.id == updated.id)
    // Review M2: merged, so what only the list knows (hasMessages) stays.
    if (idx !== -1) list.value.splice(idx, 1, mergeSession(list.value[idx], updated))

    if (updated.isSession && selectedSession.value?.id == updated.id)
        selectedSession.value = mergeSession(selectedSession.value, updated)

    emits('doneUpdating')
})
watch(() => props.deletedSessionOrTopic?.id, () => {
    if (!props.deletedSessionOrTopic?.id) return

    const deleted = props.deletedSessionOrTopic
    const list = deleted.isSession ? sessions : topics
    const idx = list.value.findIndex((s) => s.id == deleted.id)
    if (idx !== -1) list.value.splice(idx, 1)

    // Review L5: the session shown is gone -- the latest with messages instead (or nothing).
    if (deleted.isSession && selectedSession.value?.id == deleted.id && props.showSessions) {
        delete messages.sessions[deleted.id]
        topicFilter.value = null
        selectedSession.value = defaultSession(sessions.value)
        showCurrentView()
    }

    emits('doneDeleting')
})
watch(() => props.newSession?.id, () => {
    if (!props.newSession?.id) return

    sessions.value = [{...props.newSession}, ...sessions.value]
})
// SCRUM-539: asked to confirm only when the server says this viewer may (viewerConfirms) -- in a group, never a
// second member.
const computedConfirmsOtherSide = computed(() => confirmsOtherSide({
    session: props.activeSession,
    userId: usePage().props.auth.user?.id,
}))
watchEffect(() => {
    if (
        props.activeSession?.status == 'IN_SESSION_CONFIRMATION' && 
        computedConfirmsOtherSide.value
    ) confirmInSession()
})
watchEffect(() => {
    if (
        props.activeSession?.status == 'HELD_CONFIRMATION' && 
        computedConfirmsOtherSide.value
    ) confirmSessionHeld()
})
watchEffect(() => {
    if (
        props.activeSession?.status == 'ABANDONED' && 
        usePage().props.auth.user.id !== props.activeSession?.updatedById
    ) sessionAbandoned()
})
watch(() => message.value.content, (value) => {
    if (props.therapyType !== 'individual' || !value) return

    emitTypingWhisper()
})

// SCRUM-68: group chat typing, on the group's presence channel (useTypingIndicator) -- a participant's
// own handle on it (useTherapyState holds one too; sharedChannel keeps them apart). Matched to the session
// being looked at: typing in one session's chat never shows in another's.
const groupTyping = useTypingIndicator({
    payload: () => ({ sessionId: props.activeSession?.id }),
    accepts: (data) => !!props.activeSession?.id && data.sessionId === props.activeSession.id,
})
const groupTypingLabel = groupTyping.label
let groupChannel = null

watch(() => [props.therapyType, props.isParticipant, props.therapy?.id], () => {
    groupChannel?.release()
    groupChannel = props.therapyType === 'group' && props.isParticipant && props.therapy?.id
        ? acquireChannel(`groupTherapies.${props.therapy.id}`, { presence: true })
        : null
    groupTyping.attach(groupChannel)
}, { immediate: true })

watch(() => props.activeSession?.id, () => groupTyping.reset())

watch(() => message.value.content, (value, old) => {
    // Not while editing a message already sent: choosing one fills the box without anyone typing.
    if (props.therapyType !== 'group' || !groupChannel || !props.activeSession?.id || message.value.id) return

    // Emptied -- sent, most often: the others stop seeing them typing straight away.
    if (value) groupTyping.typing()
    else if (old) groupTyping.stopped()
})

onMounted(() => {
    bindConnectionStatus()
})

onBeforeUnmount(() => {
    // SCRUM-370: shared with the video call and session badges -- release, never leave.
    sessionChannel?.release()
    groupTyping.dispose()
    groupChannel?.release()
    groupChannel = null

    clearTypingIdleTimer()
    emitTypingWhisper.cancel()
    unbindConnectionStatus()
})


// SCRUM-516: the chat page with its session going -- full height, the message box at the bottom (ChatComposer).
// Otherwise (no session going) it's the sessions-and-topics browser.
const computedChatMode = computed(() => !props.showSessions)

function sendComposedMessage() {
    const editing = !!message.value.id
    // SCRUM-613: a new message goes into the running session -- back to its messages first, so it shows (and sends:
    // MessageBadge sends a new message once it is on screen).
    if (!editing && topicFilter.value) clearTopicFilter()
    sendMessage({
        item: selectedSession.value, topic: currentTopic.value,
        addNewMessage, to: getMessageTo(), from: getMessageFrom(), action: replaceOldMessage
    })
    // A new message lands at the bottom; an edit stays where it is.
    if (!editing) scrollToBottom()
}
// SCRUM-361
const computedCanMarkConfidential = computed(() => !!getMessageTo().id)
// Never send a confidential flag the person can no longer see.
watch(computedCanMarkConfidential, (can) => {
    if (!can) message.value.confidential = false
})

// SCRUM-288: the therapy is paused because a minor (the viewer, or this 1:1's client) has no active
// guardian. History stays readable; every write control is off. The server refuses them regardless.
const computedViewerPaused = computed(() => !!props.therapy?.viewerAccessPaused)
const computedAccessPaused = computed(() => computedViewerPaused.value || !!props.therapy?.clientAccessPaused)

const computedCanSendMessage = computed(() => {
    if (!props.isParticipant || computedAccessPaused.value) return false

    if (
        props.activeSession?.status == 'HELD_CONFIRMATION' && 
        usePage().props.auth.user.id !== props.activeSession?.updatedById
    ) return true

    if (
        props.activeSession?.status == 'IN_SESSION_CONFIRMATION' && 
        usePage().props.auth.user.id == props.activeSession?.updatedById
    ) return true

    return computedSelectSessionIsActive.value &&
        !['FAILED', 'ABANDONED', 'HELD', 'PENDING'].includes(props.activeSession?.status) &&
        props.activeSession?.type == 'ONLINE'
})
// SCRUM-514: start / end / abandon are the page's session status bar's now (Support/sessionStatus.js
// sessionActionGates, the one copy of those gates).
// TT-3.1c/SCRUM-276: display-only mirror of the backend's own gate
// (EnsureVideoIsAvailableForSessionAction) -- a defense-in-depth nicety, not the real
// authorization, which the backend re-checks on every join/leave/end call regardless.
//
// TT-3.1e-f/SCRUM-285: no longer hard-blocks a minor client here (the interim isAdult-only check
// this ticket replaces did, per SCRUM-278's own now-superseded safeguard) -- the real
// per-scope consent check now lives entirely server-side (HasValidVideoConsentForSessionAction),
// and a minor without consent must still be able to click "join video" so they see the specific
// VideoConsentRequiredBanner explaining why, rather than the button being invisible and video
// looking simply "not available" (product-owner's own explicit requirement). The counsellor/adult
// exemption check moved out of this display gate entirely -- it's purely a backend concern now.
//
// TT-3.2c/SCRUM-310: the `therapyType === 'individual'` restriction here was a TT-3.1-era leftover
// -- GroupTherapy video's own backend allow-list (counsellor, or the group's own creator) has been
// live since SCRUM-308.
// The user's decision (2026-11-05): a minor in a group (creator or member) needs a guardian's
// video consent first. SCRUM-313: while they have none for the live session (the server's
// viewerNeedsGuardianVideoConsent), they see a short note and can ask their guardians instead of a
// button that can only refuse.
// SCRUM-313: group consent exists now -- a guardian answers from their own account; the minor can ask them here.
const askingForVideoConsent = ref(false)
async function askForGroupVideoConsent() {
    if (askingForVideoConsent.value) return
    askingForVideoConsent.value = true
    await axios
        .post(route('group.therapies.video_consent.request', { groupTherapyId: props.therapy.id }))
        .then((res) => setSuccessAlertData({ message: res.data.message }))
        .catch((err) => setFailedAlertData({ message: err.response?.data?.message || 'Could not ask your parent or guardian right now. Please try again.' }))
        .finally(() => { askingForVideoConsent.value = false })
}
// TT-3.2f-j/SCRUM-327: every group participant may join (an ordinary member receive-only, SCRUM-321's backend
// allow-list) -- except a minor without consent, above. SCRUM-514: Support/sessionStatus.js sessionActionGates, the
// same gate the chat page's status bar offers "Join video" by.
const computedVideoGates = computed(() => sessionActionGates({
    session: props.activeSession,
    isParticipant: props.isParticipant,
    accessPaused: computedAccessPaused.value,
    therapyType: props.therapyType,
    needsGuardianVideoConsent: !!props.therapy?.viewerNeedsGuardianVideoConsent,
}))
const computedGroupVideoNeedsConsent = computed(() => computedVideoGates.value.videoNeedsConsent)
const computedCanJoinVideo = computed(() => computedVideoGates.value.canJoinVideo)
// Closes a stale panel if the active session changes out from under it (a different session
// becomes active, or this one leaves the online/in-progress window) -- VideoCallPanel.vue's own
// onBeforeUnmount already handles leaving the call cleanly either way.
watch(() => computedCanJoinVideo.value, (canJoinVideo) => {
    if (!canJoinVideo) videoActive.value = false
})
const computedSelectSessionIsActive = computed(() => {
    return props.activeSession?.id && selectedSession.value?.id && 
        props.activeSession?.id == selectedSession.value?.id
})
// SCRUM-613: the list shown -- a topic's (from every session) while filtered, otherwise the selected session's.
function currentEntry() {
    if (topicFilter.value) return messages.topics[topicFilter.value.id] ?? null

    return selectedSession.value?.id ? messages.sessions[selectedSession.value.id] ?? null : null
}
const computedMessagesPage = computed(() => currentEntry()?.page ?? 0)
const computedFiltersDisabled = computed(() => {
    return props.therapy.status == 'PENDING' && !props.isParticipant
})
const computedPickerGroups = computed(() => pickerGroups(sessions.value))
// Topic names: the sessions' own topics (what the server already lists for each), the therapy's, the current one.
const computedTopicNames = computed(() => topicNames(
    topicFilter.value ? [topicFilter.value] : [],
    currentTopic.value ? [currentTopic.value] : [],
    selectedSession.value?.topics,
    props.activeSession?.topics,
    topics.value,
    ...sessions.value.map((s) => s.topics),
))
// Offered only when a message in the session shown (or the topic view) has a topic.
const computedTopicOptions = computed(() => {
    const sessionMessages = selectedSession.value?.id ? (messages.sessions[selectedSession.value.id]?.data ?? []) : []
    const inView = topicFilter.value ? [...chatMessages.value, ...sessionMessages] : sessionMessages

    return topicsInView(inView, computedTopicNames.value, t('therapy.chat.topic_filter.unnamed'))
})
// SCRUM-380: topics are 1:1-only. SCRUM-288: not while paused.
const computedCanManageTopics = computed(() => props.isCounsellor && props.isParticipant && props.therapyType !== 'group' && !computedAccessPaused.value)
const computedCanSetTopic = computed(() => computedCanManageTopics.value && computedChatMode.value && !!props.activeSession?.id)
const computedEmptyText = computed(() => {
    if (topicFilter.value) return t('therapy.chat.empty.no_messages')
    if (!selectedSession.value?.id) {
        if (!props.showSessions) return t('therapy.chat.empty.no_messages')
        if (loading.value) return t('therapy.chat.picker.loading')

        return sessions.value.length ? t('therapy.chat.empty.nothing_yet') : t('therapy.chat.empty.no_sessions')
    }
    if (selectedSession.value.contentGated) return t('therapy.chat.empty.gated')
    if (selectedSession.value.type === 'IN_PERSON') return t('therapy.chat.empty.in_person')

    return t('therapy.chat.empty.no_messages')
})

// A session's status as its card says it (SessionBadge.vue's words).
const SESSION_STATUS_LABELS = {
    PENDING: () => t('sessions.status.pending'),
    IN_SESSION: () => t('sessions.status.in_session'),
    IN_SESSION_CONFIRMATION: () => t('sessions.status.in_session_confirmation'),
    HELD: () => t('sessions.status.held'),
    HELD_CONFIRMATION: () => t('sessions.status.held_confirmation'),
    FAILED: () => t('sessions.status.failed'),
    ABANDONED: () => t('sessions.status.abandoned'),
}

function sessionOptionLabel(session) {
    return t('therapy.chat.picker.option', {
        date: session.startTime ? formatDate(session.startTime, { dateStyle: 'medium' }) : t('therapy.chat.picker.no_date'),
        status: SESSION_STATUS_LABELS[session.status]?.() ?? (session.status ?? ''),
        name: session.name ?? '',
    })
}

function topicLabel(msg) {
    if (msg?.name || msg?.topicId == null || msg.topicId === '') return ''

    return computedTopicNames.value[msg.topicId] ?? t('therapy.chat.topic_filter.unnamed')
}

function setSetting(type) {
    setting.value.type = type
    setting.value.show = true
}

function clearSetting() {
    setting.value.type = ''
    setting.value.show = false
}

function listenToMessages() {
    if (listening.value) return

    listening.value = true
    const enqueueMessage = createAnnouncementQueue()
    sessionChannel = acquireChannel(`sessions.${props.activeSession.id}`)
    const channel = sessionChannel
        .listen('.message.created', (data) => {
            if (data.message?.fromUserId == userId)
                return

            enqueueMessage(data.message, onMessageCreated)

            // The other party just sent a message, so they're no longer "typing".
            if (props.therapyType === 'individual') clearTypingIndicator()
        })
    // .session.updated is intentionally not handled here: this component is only ever
    // rendered inside UnifiedTherapy.vue, which already listens for it on the presence
    // channel via useTherapyState's listenToTherapy() -- listening again here duplicated
    // every session-updated reaction (e.g. confirmInSession/confirmSessionHeld firing twice).

    // This is individual therapy's typing indicator (SCRUM-20 M4). Group chat's is useTypingIndicator,
    // on the group's presence channel (SCRUM-68).
    if (props.therapyType === 'individual') {
        channel.listenForWhisper('typing', (data) => {
            // Echo does not exclude the sender's own client from whisper events (unlike
            // server-broadcast events), so this self-exclusion check is required.
            if (data?.token === typingToken) return

            otherPartyTyping.value = true
            resetTypingIdleTimer()
        })
    }
}

// Throttled so a whisper is sent roughly once every 2s while the user keeps typing,
// rather than on every keystroke. Guarded internally (not just at the call site) so it's
// a no-op for group therapy even if ever invoked outside the individual-only watcher.
const typingToken = (window.crypto?.randomUUID?.() ?? `${Date.now()}-${Math.random()}`)
const emitTypingWhisper = _.throttle(() => {
    if (props.therapyType !== 'individual' || !props.activeSession?.id) return

    // SCRUM-366 (security review): a random per-page token, not the user id -- in an anonymous
    // therapy the other party must never receive the client's real id (SCRUM-357).
    sessionChannel?.whisper('typing', { token: typingToken })
}, 2000, { leading: true, trailing: true })

function resetTypingIdleTimer() {
    clearTypingIdleTimer()
    // If no further "typing" whisper arrives within 5s, assume the other party stopped
    // (e.g. closed the tab mid-type) and hide the indicator.
    typingIdleTimer = setTimeout(() => {
        otherPartyTyping.value = false
        typingIdleTimer = null
    }, 5000)
}

function clearTypingIdleTimer() {
    if (!typingIdleTimer) return

    clearTimeout(typingIdleTimer)
    typingIdleTimer = null
}

function clearTypingIndicator() {
    otherPartyTyping.value = false
    clearTypingIdleTimer()
}

function getMessageTo() {
    let to = {
        type: '',
        id: 0,
        userId: 0,
    }

    if (props.therapyType === 'group') {
        // GroupTherapyResource has no single therapy.user/therapy.counsellor field -- it
        // returns addedby (User or Counsellor) and a counsellors array instead.
        if (props.isCounsellor && props.therapy.addedby?.isUser) {
            to.type = 'User'
            to.id = props.therapy.addedby.id ?? 0
            to.userId = props.therapy.addedby.id ?? 0
        }

        if (!props.isCounsellor && props.therapy.counsellors?.length === 1) {
            // With more than one assigned counsellor there's no single unambiguous recipient
            // to target, so `to` is left blank. EnsureCanSendMessageToRecepientAction (backend)
            // skips its participant check when `to` is null rather than crashing -- the message
            // still sends, just without a specific displayed recipient.
            to.type = 'Counsellor'
            to.id = props.therapy.counsellors[0].id ?? 0
            to.userId = props.therapy.counsellors[0].userId ?? 0
        }

        return to
    }

    if (props.isCounsellor) {
        to.type = 'User'
        to.id = props.therapy.user.id
        to.userId = props.therapy.user.id
    }

    if (props.isUser) {
        to.type = 'Counsellor'
        to.id = props.therapy.counsellor.id
        to.userId = props.therapy.counsellor.userId
    }

    return to
}

function getMessageFrom() {
    let from = {
        type: '',
        id: 0,
        userId: 0,
        isCounsellor: false,
        avatar: null,
    }

    if (props.therapyType === 'group') {
        if (props.isCounsellor) {
            // Use the viewer's own counsellor identity directly rather than searching
            // therapy.addedby/counsellors for a match -- avoids any ambiguity about which
            // assigned counsellor "is" the current viewer.
            const viewerCounsellor = usePage().props.auth.user?.counsellor
            from.type = 'Counsellor'
            from.isCounsellor = true
            from.id = viewerCounsellor?.id ?? 0
            from.userId = viewerCounsellor?.userId ?? 0
            from.avatar = viewerCounsellor?.avatar ?? null
        }

        if (!props.isCounsellor) {
            // The viewer themselves, for any member -- not only the creator (isUser), and not the
            // creator's id, which made every other member's messages fail (QA finding, SCRUM-366 PR).
            const viewer = usePage().props.auth.user
            from.type = 'User'
            from.id = viewer?.id ?? 0
            from.userId = viewer?.id ?? 0
        }

        return from
    }

    if (props.isCounsellor) {
        from.type = 'Counsellor'
        from.id = props.therapy.counsellor.id
        from.userId = props.therapy.counsellor.userId
        from.isCounsellor = true
        from.avatar = props.therapy.counsellor.avatar
    }

    if (props.isUser) {
        from.type = 'User'
        from.id = props.therapy.user.id
        from.userId = props.therapy.user.id
    }

    return from
}

function sessionAbandoned() {
    const message = props.isCounsellor
        ? 'User has abandoned the session. You can no more continue.'
        : 'Counsellor has abandoned the session. You can no more continue.'

    setSuccessAlertData({message})
}

function confirmSessionHeld() {
    const message = props.isCounsellor
        ? 'User has ended the session on his/her end. You can no more continue. Please end the session on your end.'
        : 'Counsellor ended the session on his/her end. You can no more continue. Please end the session on your end.'

    setSuccessAlertData({message})
}

function confirmInSession() {
    const message = props.isCounsellor
        ? 'User has started the session on his/her end. Please start the session on your end.'
        : 'Counsellor has started the session on his/her end. Please start the session on your end.'

    setSuccessAlertData({message})
}

function clickedCreateTopic() {
    showModal('topic')
}

// SCRUM-613: the counsellor's topic list -- loaded the first time it is opened.
function openTopics() {
    showModal('topics')
    if (!topicsLoaded.value) getTopics()
}

// One tap in the picker: that session's messages.
function pickSession(id) {
    const session = sessions.value.find((s) => s.id == id)
    if (!session) return

    topicFilter.value = null
    selectedSession.value = session
    handleSelectedSessionChange()
}

// One tap in the topic filter: that topic's messages from every session ('' -- all of the session's again).
function pickTopic(id) {
    if (id === '' || id == null) {
        clearTopicFilter()
        return
    }

    const topic = computedTopicOptions.value.find((tp) => tp.id == id)
    if (topic) viewTopicMessages(topic)
}

function viewTopicMessages(topic) {
    if (modalData.value.show && modalData.value.type === 'topics') closeModal()

    topicFilter.value = { id: topic.id, name: topic.name }
    showCurrentView()
}

function clearTopicFilter() {
    if (!topicFilter.value) return

    topicFilter.value = null
    showCurrentView()
}

function handleSelectedSessionChange() {
    showCurrentView()
}

// Shows the list for what is selected, asking for its first page when it hasn't come yet. A session that can't have
// messages (in person, or kept back by the payment gate) asks for nothing.
function showCurrentView() {
    if (topicFilter.value) {
        const entry = ensureEntry(messages.topics, topicFilter.value.id)
        chatMessages.value = [...entry.data]
        if (!entry.loaded) getTopicMessages()
        return
    }

    const session = selectedSession.value
    if (!session?.id) {
        chatMessages.value = []
        return
    }

    const entry = ensureEntry(messages.sessions, session.id)
    chatMessages.value = [...entry.data]

    if (!entry.loaded && session.type === 'ONLINE' && !session.contentGated) getSessionMessages()
}

function loadOlder() {
    if (topicFilter.value) getTopicMessages()
    else getSessionMessages()
}

async function setCurrentTopicOnBackend(topic) {
    setSetting('setting')

    await axios
        .post(route('api.session.topic.set', {
            sessionId: props.activeSession?.id,
        }), {
            topicId: topic.id
        })
        .then((res) => {
            currentTopic.value = topic
            setSuccessAlertData({
                message: t('therapy.chat.topics.set_done', { topic: topic.name }),
            })

            addCurrentTopicToChat()
            // The page's running session now names this topic as current (the broadcast goes to the others only).
            if (res.data?.session?.id) emits('updateActiveSession', res.data.session)
        })
        .catch((err) => {
            console.error(err)

            setFailedAlertData({
                message: err?.response?.data?.message || t('therapy.chat.topics.set_failed'),
            })

            goToLogin(err)
        })

    clearSetting()
}

async function unsetCurrentTopicOnBackend() {
    if (!currentTopic.value) return
    const topic = currentTopic.value
    setSetting('unsetting')

    await axios
        .post(route('api.session.topic.unset', {
            sessionId: props.activeSession?.id,
        }), {
            topicId: topic.id
        })
        .then((res) => {
            setSuccessAlertData({
                message: t('therapy.chat.topics.unset_done', { topic: topic.name }),
            })

            removeCurrentTopicFromChat()
            if (res.data?.session?.id) emits('updateActiveSession', res.data.session)
        })
        .catch((err) => {
            console.error(err)

            setFailedAlertData({
                message: err?.response?.data?.message || t('therapy.chat.topics.unset_failed'),
            })

            goToLogin(err)
        })

    clearSetting()
}

function clickedUnsetTopic() {
    if (!props.isCounsellor || setting.value.show) return

    unsetCurrentTopicOnBackend()
}

// Review L1: no "removing" flag any more -- it was never cleared for the counsellor (or a client who only saw the topic
// end), so the next topic set showed no line. The page's running session is updated from each answer in the same tick
// (setCurrentTopicOnBackend, unsetCurrentTopicOnBackend), so the watcher above never puts an ended topic back.
function removeCurrentTopicFromChat() {
    if (!currentTopic.value) return
    currentTopic.value = null
    addMarker({name: t('therapy.chat.topics.ended_marker'), scroll: true, end: true})
}

function addCurrentTopicToChat() {
    if (!currentTopic.value || !props.activeSession) return

    // Only once the running session's messages are there -- its first page brings the topic's messages with it.
    if (!messages.sessions[props.activeSession.id]?.loaded) return

    addMarker({...currentTopic.value, scroll: true})
}

// A "current topic" line in the running session's chat (an entry with a name, not a message).
function addMarker(marker) {
    if (!props.activeSession?.id) return

    const entry = ensureEntry(messages.sessions, props.activeSession.id)
    entry.data = [marker, ...entry.data]

    if (!topicFilter.value && selectedSession.value?.id == props.activeSession.id)
        chatMessages.value = [marker, ...chatMessages.value]
}

async function setCurrentTopic(topic) {
    if (!topic?.id || setting.value.show) return

    closeModal()
    await setCurrentTopicOnBackend(topic)
}

// An edited, deleted or updated message: wherever it is listed.
function replaceOldMessage(data) {
    for (const entry of [...Object.values(messages.sessions), ...Object.values(messages.topics)])
        replaceMessage(entry.data, data)

    replaceMessage(chatMessages.value, data)
}

// A message just sent, back from the server: it replaces the copy that was sending, wherever that is listed -- found
// by the key addNewMessage gave it (review L3: by its key, not its place). Without one, by MessageBadge's idx.
function replaceSentMessage(data, idx, clientKey) {
    if (clientKey) {
        replaceSent(chatMessages.value, clientKey, data)
        for (const entry of [...Object.values(messages.sessions), ...Object.values(messages.topics)])
            replaceSent(entry.data, clientKey, data)
        // Its answer is used: the request (its files, the response) isn't kept for the rest of the page load.
        forgetSend(clientKey)
        return
    }

    const at = chatMessages.value.length - 1 - idx
    if (chatMessages.value[at] && !chatMessages.value[at].name) chatMessages.value[at] = {...data}
}

// SCRUM-613: each message keeps its own MessageBadge when the list changes (another session, a topic, a new message)
// -- keyed by position, one showed another's state. A current-topic line is keyed by its place (its id is a topic's).
function messageKey(msg, idx) {
    if (msg?.clientKey) return msg.clientKey
    if (msg?.name || msg?.id == null) return `line-${idx}`

    return `message-${msg.id}`
}

function onMessageCreated(data) {
    addNewMessage(data)
    alertOfNewMessage()
}

function alertOfNewMessage() {
    receivedMessages.value += 1

    setTimeout(() => {
        receivedMessages.value = 0
    }, 10000)
}

// SCRUM-613: a new message -- sent here or received -- belongs to the running session. Its list is made if it isn't
// there yet (Support/chatFilter.js prependMessage): a message sent after setting a current topic used to go into a topic
// list that had never been made, throw, and leave the text in the box.
function addNewMessage(newMessage) {
    const session = props.activeSession ?? selectedSession.value
    if (!newMessage || !session?.id) return

    // One being sent has no id yet: a key to find its copies by when the server answers (replaceSentMessage).
    if (!newMessage.id) newMessage = { ...newMessage, clientKey: newSendKey() }

    if (!prependMessage(messages.sessions, session.id, newMessage)) return

    let shown = !topicFilter.value && selectedSession.value?.id == session.id

    // A received message about the topic being viewed joins that view too.
    if (topicFilter.value && newMessage.topicId == topicFilter.value.id && messages.topics[topicFilter.value.id]?.loaded) {
        prependMessage(messages.topics, topicFilter.value.id, newMessage)
        shown = true
    }

    if (shown) chatMessages.value.unshift({...newMessage})
}

// Marks which message to scroll to once a page is shown: the newest on the first page, otherwise the one the reader was at.
function markScroll(firstPage) {
    if (firstPage && chatMessages.value.length) chatMessages.value[0].scroll = true
    else if (chatMessages.value.length > 10) chatMessages.value[11].scroll = true
}

function failedToGet(err) {
    console.error(err)
    if (err?.response?.status == 429) {
        setFailedAlertData({ message: t('therapy.chat.too_many_requests') })
        return
    }

    goToLogin(err)
}

async function getSessionMessages() {
    const session = selectedSession.value
    if (getting.value || session?.type !== 'ONLINE' || session?.contentGated) return

    const entry = ensureEntry(messages.sessions, session.id)
    if (!entry.page) return

    getting.value = true
    const firstPage = entry.page == 1

    await axios
        .get(route('api.session.messages.get', {
            sessionId: session.id,
            page: entry.page,
        }))
        .then(async (res) => {
            // The server answers a session this viewer may not read with nothing (no page).
            const rows = res.data?.data ?? []
            entry.data = firstPage ? [...entry.data.filter((m) => !m.id && !m.name), ...rows] : [...entry.data, ...rows]
            entry.page = nextPage(entry, !!res.data?.links?.next)
            entry.loaded = true

            if (!topicFilter.value && selectedSession.value?.id == session.id) {
                chatMessages.value = [...entry.data]
                markScroll(firstPage)
            }

            await nextTick()

            if (firstPage && props.activeSession?.id == session.id) addCurrentTopicToChat()
        })
        .catch(failedToGet)
        .finally(() => {
            getting.value = false
            fetchCurrentViewIfMissing()
        })
}

async function getTopicMessages() {
    const topic = topicFilter.value
    if (getting.value || !topic?.id) return

    const entry = ensureEntry(messages.topics, topic.id)
    if (!entry.page) return

    getting.value = true
    const firstPage = entry.page == 1

    await axios
        .get(route('api.topic.messages.get', {
            topicId: topic.id,
            page: entry.page,
        }))
        .then((res) => {
            const rows = res.data?.data ?? []
            entry.data = firstPage ? rows : [...entry.data, ...rows]
            entry.page = nextPage(entry, !!res.data?.links?.next)
            entry.loaded = true

            if (topicFilter.value?.id == topic.id) {
                chatMessages.value = [...entry.data]
                markScroll(firstPage)
            }
        })
        .catch(failedToGet)
        .finally(() => {
            getting.value = false
            fetchCurrentViewIfMissing()
        })
}

// What is shown changed while another list was loading (only one loads at a time): load it now.
function fetchCurrentViewIfMissing() {
    const entry = currentEntry()
    if (!entry || entry.loaded || !entry.page) return

    if (topicFilter.value) getTopicMessages()
    else if (selectedSession.value?.type === 'ONLINE' && !selectedSession.value?.contentGated) getSessionMessages()
}

async function getSessions() {
    if (loading.value || !props.therapy?.id || !pages.value.session) return

    loading.value = true

    await axios
        .get(route('api.sessions.get', {
            therapyId: props.therapy.id,
            // SCRUM-613: a group's sessions (this route is named for a 1:1's).
            ...(props.therapyType === 'group' ? { groupTherapyId: props.therapy.id } : {}),
            page: pages.value.session,
            messagesFirst: 1,
        }))
        .then((res) => {
            const rows = res.data?.data ?? []
            sessions.value = pages.value.session == 1 ? rows : [...sessions.value, ...rows]
            pages.value.session = res.data?.links?.next ? pages.value.session + 1 : 0
            sessionsLoaded.value = true

            // SCRUM-613: open on the latest session with messages (the list has them first), unless one is chosen.
            if (!selectedSession.value && props.showSessions) {
                const session = defaultSession(sessions.value)
                if (session) pickSession(session.id)
            }
        })
        .catch((err) => {
            console.error(err)
            goToLogin(err)
        })
        .finally(() => {
            loading.value = false
        })
}

async function getTopics() {
    // SCRUM-379: topics belong to 1:1 therapies only (api.topics.get resolves a Therapy by id).
    if (props.therapyType === 'group' || loadingTopics.value || !pages.value.topic) return

    loadingTopics.value = true

    await axios
        .get(route('api.topics.get', {
            therapyId: props.therapy?.id,
            page: pages.value.topic,
        }))
        .then((res) => {
            const rows = res.data?.data ?? []
            topics.value = pages.value.topic == 1 ? rows : [...topics.value, ...rows]
            pages.value.topic = res.data?.links?.next ? pages.value.topic + 1 : 0
            topicsLoaded.value = true
        })
        .catch((err) => {
            console.error(err)
            goToLogin(err)
        })
        .finally(() => {
            loadingTopics.value = false
        })
}
</script>
