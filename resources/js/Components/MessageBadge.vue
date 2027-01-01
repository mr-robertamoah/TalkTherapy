<template>
    <div
        class="w-full select-none"
        :class="{
            'border-blue-600 border rounded': currentReply, 
            'hidden': !show,
            '': currentTopic && msg.topicId == currentTopic.id
        }"
        v-bind="$attrs"
        @dblclick="replyToMessage"
        ref="item"
    >
        <div 
            class="w-full text-center p-2 bg-gray-600 text-white cursor-pointer"
            v-if="msg.name"
        >
            {{ msg.name }}
        </div>

        <div
            v-else
            class="rounded-md w-[90%] sm:w-[70%] p-2 my-2 mx-1 shadow-sm"
            :class="[
                currentTopic && msg.topicId == currentTopic?.id ? (computedLeft ? 'border-l-4 border-gray-600' : 'border-r-4 border-gray-600') : '',
                reply ? 'mx-auto p-0 text-xs text-center' : (computedLeft ? 'ml-auto' : 'mr-auto'),
                reply 
                    ? '' 
                    : (['deleted for everyone', 'deleted for me'].includes(status) ? 'bg-gray-300' : 'bg-white')
            ]"
        >
            <div>
                <div v-if="computedUppertext && !reply" 
                    class="text-xs font-bold text-teal-600"
                    :class="{'text-end': computedUppertext == 'You'}"
                >{{ computedUppertext }}</div>
                <div v-if="topicName && !reply" class="mb-1" :class="{'text-end': computedLeft}">
                    <span class="inline-block max-w-full truncate rounded border border-gray-200 bg-gray-100 px-1.5 py-0.5 text-xs text-gray-700"><span class="sr-only">{{ t('therapy.chat.message_topic') }} </span>{{ topicName }}</span>
                </div>
                <div class="" v-if="msg.replying  && !reply">
                    <MessageBadge
                        :msg="msg.replying"
                        :allow-actions="false"
                        :allow-details="false"
                        :reply="true"
                    />
                </div>
                <hr class="my-2 text-blue-800" v-if="msg.replying && !reply">
                <div
                    v-if="msg.content"
                    class=""
                    :class="[reply ? 'text-xs text-gray-400' : 'text-sm sm:text-base']"
                >{{ msg.content }}</div>
            </div>
            <div v-if="msg.files?.length" class="w-[90%] mx-auto my-2">
                <div class="flex justify-start items-center overflow-hidden overflow-x-auto p-2 space-x-2">
                    <FilePreview
                        v-for="(file, idx) in msg.files"
                        :key="idx"
                        :file="file"
                        class="h-[90px] w-[90px] cursor-pointer"
                        :show-remove="false"
                        
                        @click="() => {
                            if (!id) return
                            showFileModal = true
                            currentFileIdx = idx
                        }"
                    />
                </div>
            </div>
            <div class="flex justify-end items-center space-x-2" v-if="!reply">
                <!-- SCRUM-516: the keyboard's (and anyone's) way to a message's actions -- double-clicking it still works. -->
                <button
                    v-if="allowActions && msg.id && !status?.includes('deleted for')"
                    type="button"
                    class="me-auto inline-flex h-8 w-8 items-center justify-center rounded-md text-gray-600 hover:bg-gray-100 hover:text-gray-900 focus:outline-none focus-visible:ring-2 focus-visible:ring-indigo-500"
                    :aria-label="t('therapy.composer.message_options')"
                    :title="t('therapy.composer.message_options')"
                    aria-haspopup="dialog"
                    @click="clickedActions"
                ><svg class="h-5 w-5" viewBox="0 0 20 20" fill="currentColor" aria-hidden="true"><path d="M4 10a1.5 1.5 0 1 1-3 0 1.5 1.5 0 0 1 3 0Zm7.5 0a1.5 1.5 0 1 1-3 0 1.5 1.5 0 0 1 3 0ZM19 10a1.5 1.5 0 1 1-3 0 1.5 1.5 0 0 1 3 0Z" /></svg></button>
                <!-- SCRUM-361: only the sender and the recipient ever see a confidential message. -->
                <div
                    v-if="msg.confidential"
                    class="text-xs text-indigo-700 lowercase"
                    title="Only its sender and its recipient can read a confidential message."
                >confidential .</div>
                <div 
                    class="text-gray-600 text-xs"
                    v-if="msg.createdAt && msg.createdAt !== msg.updatedAt">edited .</div>
                <div 
                    class="text-xs text-end my-1 lowercase"
                    :class="[['sending', 'retrying', 'updating'].includes(status) ? 'text-green-700' : (['failed', 'deleting', 'deleting for me'].includes(status) ? 'text-red-700 cursor-pointer' : 'text-gray-600')]"
                    v-else-if="status"
                    @click="() => {
                        if (status == 'failed' && !msg.id) createMessage()
                        if (status == 'failed' && msg.id) updateMessage()
                    }"
                >{{ ['sending', 'retrying'].includes(status) ? `${status}...` : status }}</div>
                <div
                    class="text-xs text-end my-1 lowercase text-gray-600"
                    v-if="msg.updatedAt"
                >{{ computedUpdatedAt }}</div>
            </div>

            <div v-if="isCounsellor && msg.id && !reply" class="mt-1">
                <div
                    class="text-xs text-teal-700 underline cursor-pointer w-fit"
                    :class="[computedLeft ? 'mr-auto' : 'ml-auto']"
                    @click="toggleNote"
                >{{ noteExpanded ? 'hide note' : (note.id ? 'view note' : 'add note') }}</div>

                <div v-if="noteExpanded" class="mt-1 bg-yellow-50 border border-yellow-200 rounded p-2 text-xs">
                    <template v-if="editingNote || !note.id">
                        <TextBox rows="2" class="w-full text-xs" v-model="noteContent" placeholder="private note..." />
                        <div class="flex justify-end space-x-2 mt-1">
                            <button v-if="editingNote" type="button" class="text-gray-500" @click="cancelEditNote">cancel</button>
                            <PrimaryButton class="text-xs" :disabled="noteLoading || !noteContent.trim()" @click="saveNote">save</PrimaryButton>
                        </div>
                    </template>
                    <template v-else>
                        <div class="whitespace-pre-wrap text-gray-800">{{ note.content }}</div>
                        <div class="flex justify-end space-x-2 mt-1">
                            <button type="button" class="text-gray-500 underline" @click="startEditNote">edit</button>
                            <button type="button" class="text-red-600 underline" @click="askDeleteNote">delete</button>
                        </div>
                    </template>
                    <InputError class="mt-1" :message="noteError" />
                </div>
            </div>
        </div>
    </div>

    <Modal
        :show="modalData.show && ['message'].includes(modalData.type)"
        :title="`Message for ${msg.forType}`"
        @close="closeModal"
    >
        <div class="p-4 select-none">

            <div class="p-2 pb-4 w-full">

                <div class="p-2 mt-2 mb-4 flex flex-col justify-center items-start bg-gray-200 mx-auto rounded min-h-[200px] w-[90%]">
                    <div class="text-xs sm:text-sm text-gray-600 mt-1">Message</div>
                    <div>
                        <div v-if="msg.content">{{ msg.content }}</div>
                    </div>
                    <div v-if="msg.files?.length" class="w-[90%] mx-auto my-2">
                        <div class="flex justify-start items-center overflow-hidden overflow-x-auto p-2 space-x-2">
                            <FilePreview
                                v-for="(file, idx) in msg.files"
                                :key="idx"
                                :file="file"
                                class="h-[300px] w-[300px] cursor-pointer"
                                :show-remove="false"
                                
                                @click="() => {
                                    if (!id) return
                                    showFileModal = true
                                    currentFileIdx = idx
                                }"
                            />
                        </div>
                    </div>
                </div>
                <div class="flex justify-start items-start overflow-hidden overflow-x-auto space-x-3 p-2">
                    <div class="p-2 mt-2 mb-4 bg-gray-200 mx-auto rounded min-h-[200px] w-[90%]">
                        <div class="text-xs sm:text-sm text-gray-600 mt-1">Replying:</div>
                        <div v-if="msg.replying">
                            <div v-if="msg.replying.content">
                                {{ msg.replying.content }}
                            </div>
                            <div v-if="msg.replying.files?.length" class="w-[90%] mx-auto my-2">
                                <div class="flex justify-start items-center overflow-hidden overflow-x-auto p-2 space-x-2">
                                    <FilePreview
                                        v-for="(file, idx) in msg.files"
                                        :key="idx"
                                        :file="file"
                                        class="h-[300px] w-[300px] cursor-pointer"
                                        :show-remove="false"
                                        
                                        @click="() => {
                                            if (!id) return
                                            showFileModal = true
                                            currentFileIdx = idx
                                        }"
                                    />
                                </div>
                            </div>
                        </div>
                        <div v-else class="text-xs sm:text-sm text-center text-gray-600 font-bold my-6">this message replies to non</div>
                    </div>
                    <div class="p-2 mt-2 mb-4 bg-gray-200 mx-auto rounded min-h-[200px] w-[90%]">
                        <div class="text-xs sm:text-sm text-gray-600 mt-1">Replies to message:</div>
                        <div class="flex flex-col overflow-hidden overflow-y-auto p-2">
                            <template v-if="replies.data?.length">
                                <MessageBadge 
                                    :item="item"
                                    v-for="(m, idx) in replies.data"
                                    :key="idx"
                                    :allow-details="false"
                                    :allow-actions="false"
                                    :msg="m" 
                                />
                            </template>
                            <div class="font-bold p-2 cursor-pointer w-full flex justify-center items-center" v-if="replies.page && !getting">
                                <div
                                    @click="getMessageReplies" 
                                    class="cursor-pointer">...</div>
                            </div>
                            <div class="w-full text-green-600 text-xs sm:text-sm my-2 text-center tracking-wide" v-if="getting">getting replies...</div>
                            <div class="text-xs sm:text-sm text-center text-gray-600 font-bold my-4" v-if="!replies.data.length">this message has no replies</div>
                        </div>
                    </div>
                </div>
            </div>
        </div>

    </Modal>

    <FileModal
        v-if="msg.files?.length"
        :has-download="!!id"
        :file="msg.files[currentFileIdx]"
        :show="showFileModal"
        :next="currentFileIdx + 1 !== msg.files.length"
        :previous="currentFileIdx - 1 !== -1"
        @closeModal="() => showFileModal = false"

        @clicked-next="() => {
            if (currentFileIdx + 1 == msg.files.length) return
            currentFileIdx += 1
        }"
        @clicked-previous="() => {
            if (currentFileIdx - 1 == -1) return
            currentFileIdx -= 1
        }"
    />

    <MiniModal
        :show="modalData.show && modalData.type == 'actions'"
        title="Message actions"
        @close="closeModal"
    >
        <div v-if="modalData.type == 'actions'">

            <div class="p-4 flex flex-col items-center justify-center mx-auto space-y-3 w-[80%] md:w-[65%]">
                <PrimaryButton v-if="allowDetails" class="w-fit" @click="() => showModal('message')">view replies</PrimaryButton>
                <PrimaryButton class="w-fit" @click="() => {
                    emits('selectAsReply', msg)
                    closeModal()
                }">reply to message</PrimaryButton>
                <template v-if="isOwnId(msg.fromUserId)">
                    <PrimaryButton class="w-fit" @click="() => {
                        emits('selectForUpdate', msg)
                        closeModal()
                    }">update</PrimaryButton>
                    <DangerButton class="w-fit" @click="askDeleteMessage">delete</DangerButton>
                </template>
                <DangerButton class="w-fit" @click="askDeleteForMe">delete for me</DangerButton>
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
import useAlert from "@/Composables/useAlert";
import useAuth from "@/Composables/useAuth"
import useModal from "@/Composables/useModal"
import { usePage } from "@inertiajs/vue3";
import { t } from "@/Support/i18n";
import { sendOnce } from "@/Support/sendOnce";
import { computed, onBeforeUnmount, ref, watchEffect, nextTick } from "vue"
import Modal from "./Modal.vue";
import Alert from "./Alert.vue";
import MiniModal from "./MiniModal.vue";
import PrimaryButton from "./PrimaryButton.vue";
import DangerButton from "./DangerButton.vue";
import { formatDistance } from 'date-fns';
import FilePreview from "./FilePreview.vue";
import FileModal from "./FileModal.vue";
import TextBox from "./TextBox.vue";
import InputError from "./InputError.vue";
import ConfirmDialog from "./ConfirmDialog.vue";
import useConfirm from "@/Composables/useConfirm";
import { createAnnouncementQueue } from "@/Composables/announcements";


const { goToLogin } = useAuth()
const { alertData, setFailedAlertData, clearAlertData } = useAlert()
const { modalData, showModal, closeModal } = useModal()
// SCRUM-513: deleting a message, or a note on it, is asked first.
const { dialog: confirmDialog, ask, confirm, cancel } = useConfirm()

const emits = defineEmits(['onSuccess', 'onDelete', 'onUpdate', 'selectAsReply', 'selectForUpdate', 'unsetTopic'])

function handleRateLimitError(err) {
    if (err.response?.status !== 429) return false

    setFailedAlertData({
        message: 'You have made too many requests within a short period. Try again shortly.',
    })
    return true
}

const props = defineProps({
    msg: {
        default: null,
    },
    currentTopic: {
        default: null,
    },
    allowDetails: {
        default: true,
    },
    allowActions: {
        default: true,
    },
    isParticipant: {
        default: true,
    },
    reply: {
        default: false,
    },
    currentReply: {
        default: false,
    },
    idx: {
        default: -1,
    },
    item: {
        default: null,
    },
    show: {
        default: true,
    },
    isCounsellor: {
        default: false,
    },
    // SCRUM-613: the name of the topic the message is about, shown as a small label (empty: no label).
    topicName: {
        type: String,
        default: '',
    },
})

const userId = usePage().props.auth.user?.id
// SCRUM-602 (re-check): whether a message (or its id) is the viewer's own -- a guest or a masked (null) id never is
// (`undefined == null` is true in JavaScript).
const isOwnId = (id) => userId != null && id != null && id == userId
const loading = ref(false)
const listening = ref(false)
const showFileModal = ref(false)
const getting = ref(false)
const currentFileIdx = ref(0)
const status = ref('')
const item = ref(null)
const id = ref(null)
const replies = ref({ data: [], page: 1 })

// SCRUM-203/TT-2.3b: a counsellor's own private note on this specific message -- never fetched
// on mount, since MessageService already eager-loads it into msg.note for a counsellor viewer;
// this only ever falls back to axios calls for create/update/delete.
const note = ref({ id: null, content: '' })
const noteExpanded = ref(false)
const editingNote = ref(false)
const noteContent = ref('')
const noteLoading = ref(false)
const noteError = ref('')

watchEffect(() => {
    if (props.msg?.note) {
        note.value = { id: props.msg.note.id, content: props.msg.note.content }
    }
})

onBeforeUnmount(() => {
    Echo.leave(`messages.${id.value}`)
})

watchEffect(() => {
    const user = usePage().props.auth.user

    if (!props.msg?.id || !user?.id || props.msg?.name) return

    if (listening.value) return
    listening.value = true
    const enqueueUpdate = createAnnouncementQueue()

    Echo
        .private(`messages.${props.msg?.id}`)
        .listen('.message.updated', (data) => {
            if (isOwnId(data.message?.fromUserId))
                return
            enqueueUpdate(data.message, (message) => emits('onUpdate', message))
        })
        .listen('.message.deleted', (data) => {
            if (isOwnId(data.message?.fromUserId))
                return
            emits('onUpdate', data.message)
        })
})
watchEffect(() => {
    if (props.msg?.name) return

    if ((props.msg?.files || props.msg?.content) && status.value == 'sending' && !loading.value)
        createMessage()
    
    if ((props.msg?.files || props.msg?.content) && status.value == 'updating' && !loading.value)
        updateMessage()
})
watchEffect(() => {
    if (props.msg?.name) return
    
    if (props.msg?.status)
        status.value = props.msg.status
})
watchEffect(() => {
    if (props.msg?.scroll)
        scrollToItem()
})
watchEffect(() => {
    if (props.msg?.name) return
    
    if (props.msg?.id)
        id.value = props.msg.id
})
watchEffect(() => {
    if (modalData.value.type == 'message' && id.value) {
        getMessageReplies()
    }
})

const computedLeft = computed(() => {
    if (props.msg?.name) return false
    
    if (isOwnId(props.msg.fromUserId)) return true
    
    if (status.value == 'deleted for me') return false
    
    if (props.isParticipant && !isOwnId(props.msg.fromUserId)) return false

    if (!props.isParticipant && props.msg.fromCounsellor) return false

    if (!props.isParticipant && !props.msg.fromCounsellor) return true
    
    if (!props.msg.fromCounsellor) return true

    return false
})
const computedUppertext = computed(() => {
    if (props.msg?.name) return ''

    if (
        (props.msg?.fromCounsellor && isOwnId(props.msg?.fromUserId))
    ) return 'You'

    if (props.msg?.forType == 'Discussion' && !isOwnId(props.msg?.fromUserId))
        return props.msg?.counsellorName

    if (props.msg?.forType == 'Discussion' && isOwnId(props.msg?.fromUserId))
        return 'You'
    
    if (
        (props.msg?.fromCounsellor)
    ) return 'Counsellor'

    if (
        (props.isParticipant && isOwnId(props.msg?.fromUserId))
    ) return 'You'

    return ''
})
const computedUpdatedAt = computed(() => {
    if (props.msg?.name) return ''
    
    if (!props.msg.updatedAt) return ''

    return formatDistance(props.msg.updatedAt, new Date, { addSuffix: true })
})

function clickedActions() {
    if (!props.msg.id || status.value?.includes('deleted for')) return

    if (isOwnId(props.msg.fromUserId) || props.isParticipant) {
        showModal('actions')

        return
    }
        
    if (props.allowDetails) showModal('message')
}

function replyToMessage() {
    if (props.msg.name && !props.msg.end) return emits('unsetTopic')
    
    if (!props.allowActions) return

    clickedActions()
}

async function updateMessage() {
    loading.value = true
    status.value = 'updating'
    
    await axios
        .post(route('api.messages.update', { messageId: props.msg.id }), {
            content: props.msg.content,
            files: props.msg.files,
            deletedFiles: props.msg.deletedFiles,
        }, {
            headers: {'Content-Type': 'multipart/form-data'},
        })
        .then((res) => {

            status.value = 'sent'
            emits('onUpdate', res.data.message)
        })
        .catch((err) => {
            console.error(err)
            goToLogin(err)
            status.value = 'failed'

            if (handleRateLimitError(err)) return

            setFailedAlertData({
                message: "Message was not sent. Clicked 'failed' to retry."
            })
        })
        .finally(() => {
            loading.value = false
        })
}

// SCRUM-513: confirmed in its own dialog over the actions menu; both close once it's sent.
function askDeleteMessage() {
    ask({
        title: 'Delete this message?',
        message: "The message is deleted for everyone in this chat. You can't undo this.",
        confirmLabel: 'delete message',
    }, async () => {
        const problem = await deleteMessage()
        // A failure stays in the dialog, over the menu; done, both close.
        if (problem) return problem
        closeModal()
    })
}

// Only ever from the delete dialog: a failure is returned for it to show.
async function deleteMessage() {
    loading.value = true
    status.value = 'deleting'
    
    return await axios
        .delete(route('api.messages.delete', { messageId: props.msg.id }))
        .then((res) => {

            status.value = res.data.message.status
            emits('onUpdate', res.data.message)
        })
        .catch((err) => {
            console.error(err)
            goToLogin(err)
            status.value = 'sent'

            if (err.response?.status === 429) return 'You have made too many requests within a short period. Try again shortly.'

            return 'Message was not deleted. Try again in a short while.'
        })
        .finally(() => {
            loading.value = false
        })
}

// SCRUM-538: confirmed like the delete for everyone -- its own dialog over the actions menu; a failure stays in it.
function askDeleteForMe() {
    ask({
        title: t('ui.confirm_actions.delete_message_for_me.title'),
        message: t('ui.confirm_actions.delete_message_for_me.message'),
        confirmLabel: t('ui.confirm_actions.delete_message_for_me.confirm'),
    }, async () => {
        const problem = await deleteForMe()
        if (problem) return problem
        closeModal()
    })
}

// Only ever from its dialog: a failure is returned for it to show.
async function deleteForMe() {
    loading.value = true
    status.value = 'deleting for me'

    return await axios
        .delete(route('api.messages.delete.me', { messageId: props.msg.id }))
        .then((res) => {
            status.value = res.data.message.status
            emits('onUpdate', res.data.message)
        })
        .catch((err) => {
            console.error(err)
            goToLogin(err)
            status.value = 'sent'

            if (err.response?.status === 429) return 'You have made too many requests within a short period. Try again shortly.'

            // A refusal's own reason (e.g. already deleted for you), else the generic one.
            if (err.response?.status === 422 && err.response.data?.message) return err.response.data.message

            return 'Message was not deleted for you. Try again in a short while.'
        })
        .finally(() => {
            loading.value = false
        })
}

async function scrollToItem() {
    await nextTick()

    // block/inline: 'nearest' keeps the scroll adjustment confined to the chat's own
    // scrollable container -- a bare scrollIntoView() defaults to block: 'start', which
    // scrolls every scrollable ancestor (including the page itself) to align this message
    // with the top of the viewport.
    if (item.value)
        item.value.scrollIntoView({ block: 'nearest', inline: 'nearest' })
}

async function createMessage() {
    
    loading.value = true
    if (status.value == 'failed') status.value = 'retrying'

    let data = {
            ...props.msg,
            confidential: props.msg.confidential ? 1 : 0,
            replyId: props.msg.replying?.id
        }
    delete data.fromCounsellor
    delete data.counsellorAvatar
    delete data.replying
    delete data.status
    delete data.fromUserId
    delete data.toUserId
    delete data.clientKey

    // SCRUM-613 (review M1): one request per message being sent, however often its badge is remounted (sendOnce).
    await sendOnce(props.msg?.clientKey, () => axios
        .post(route('api.messages.create'), data, {
            headers: {'Content-Type': 'multipart/form-data'},
        }))
        .then((res) => {

            status.value = 'sent'
            emits('onSuccess', res.data.message, props.idx, props.msg?.clientKey)
            scrollToItem()
        })
        .catch((err) => {
            console.error(err)
            goToLogin(err)
            status.value = 'failed'

            if (handleRateLimitError(err)) return

            if (err.response?.data?.message) {
                setFailedAlertData({
                    message: err.response.data.message,
                })
                return
            }

            setFailedAlertData({
                message: "Message was not sent. Clicked 'failed' to retry."
            })
        })
        .finally(() => {
            loading.value = false
        })
}

function updatePage(res) {
    if (res.data.links.next) replies.value.page = replies.value.page + 1
    else replies.value.page = 0
}

async function getMessageReplies() {
    if (!id.value) return

    getting.value = true

    await axios
        .get(route('api.message.replies.get', {
            messageId: props.msg?.id,
            page: replies.value.page
        }))
        .then((res) => {
            if (replies.value.page == 1)
                replies.value.data = []
            
            replies.value.data = [
                ...replies.value.data,
                ...res.data.data,
            ]

            updatePage(res)
        })
        .catch((err) => {
            console.error(err)
            goToLogin(err)
        })
        .finally(() => {
            getting.value = false
        })
}

function toggleNote() {
    noteExpanded.value = !noteExpanded.value

    if (noteExpanded.value && !note.value.id) {
        editingNote.value = false
        noteContent.value = ''
    }
}

function startEditNote() {
    editingNote.value = true
    noteContent.value = note.value.content
}

function cancelEditNote() {
    editingNote.value = false
    noteContent.value = ''
}

function saveNote() {
    if (!noteContent.value.trim() || noteLoading.value) return

    noteLoading.value = true
    noteError.value = ''

    const request = note.value.id
        ? axios.patch(route('api.message.notes.update', { noteId: note.value.id }), { content: noteContent.value })
        : axios.post(route('api.message.notes.store', { messageId: props.msg.id }), { content: noteContent.value })

    request
        .then((res) => {
            note.value = { id: res.data.note.id, content: res.data.note.content }
            editingNote.value = false
            noteContent.value = ''
        })
        .catch((err) => {
            noteError.value = err.response?.data?.message || 'Could not save your note.'
        })
        .finally(() => {
            noteLoading.value = false
        })
}

function askDeleteNote() {
    if (noteLoading.value || !note.value.id) return

    ask({
        title: 'Delete this note?',
        message: "Your private note on this message is deleted for good -- you can't get it back.",
        confirmLabel: 'delete note',
    }, async () => {
        noteError.value = ''
        await axios.delete(route('api.message.notes.destroy', { noteId: note.value.id }))
        note.value = { id: null, content: '' }
        noteExpanded.value = false
    })
}
</script>