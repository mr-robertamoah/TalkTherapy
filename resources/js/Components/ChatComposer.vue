<script setup>
// SCRUM-516 (UI-7): the one message box, at the bottom of every chat -- 1:1 and group therapy (TherapyComponent) and
// discussions (Pages/Discussion/Chat.vue). It only presents: the message itself, its files and the upload pipeline
// stay in the page's useMessage(), which this reads through props and talks to through events.
//
// - A labelled textarea; Enter sends, Shift+Enter starts a new line, never while an input method is composing
//   (Support/chatComposer.js). Escape cancels an edit or a reply. A person may choose on Preferences that Enter starts a
//   new line instead (users.settings.chat_enter); then Send or Ctrl/Cmd+Enter sends. A short hint under the box says
//   which (from sm up; on phones it stays for screen readers only).
// - Send and Attach are real buttons with names; the attach choices (camera, voice, file) are buttons in a dialog.
// - Focus goes back to the box after sending, and into it when a reply or an edit is chosen.
// - "I need help now" sits at the start of the bar (HelpNowInlineButton), so the floating one never covers the chat.
// - readOnly: the bar with the help button and a short note, no box. loading: the bar alone (messages on their way).
import { computed, nextTick, ref, useId, watch } from 'vue'
import TextBox from '@/Components/TextBox.vue'
import MessageBadge from '@/Components/MessageBadge.vue'
import FilePreview from '@/Components/FilePreview.vue'
import Modal from '@/Components/Modal.vue'
import HelpNowInlineButton from '@/Components/HelpNow/HelpNowInlineButton.vue'
import PaperplaneIcon from '@/Icons/PaperplaneIcon.vue'
import PaperclipIcon from '@/Icons/PaperclipIcon.vue'
import CameraIcon from '@/Icons/CameraIcon.vue'
import MicrophoneIcon from '@/Icons/MicrophoneIcon.vue'
import FileIcon from '@/Icons/FileIcon.vue'
import { usePage } from '@inertiajs/vue3'
import { KEY_ACTION, composerKeyAction, enterSendsFor, sendModifierLabel } from '@/Support/chatComposer'
import { t } from '@/Support/i18n'

const content = defineModel({ type: String, default: '' })

const props = defineProps({
    // The message being replied to, if any.
    replying: { type: Object, default: null },
    // An already sent message is being edited.
    editing: { type: Boolean, default: false },
    files: { type: Array, default: () => [] },
    // Something to send: text, a file, or (editing) a removed file.
    canSend: { default: false },
    readOnly: { type: Boolean, default: false },
    loading: { type: Boolean, default: false },
})

const emit = defineEmits(['send', 'cancelReply', 'cancelEdit', 'removeFile', 'attach'])

const uid = useId()
const inputId = `chat-composer-${uid}`
const hintId = `chat-composer-hint-${uid}`
const box = ref(null)
const choosingAttachment = ref(false)

const page = usePage()
const showBox = computed(() => !props.readOnly && !props.loading)
const enterSends = computed(() => enterSendsFor(page.props.auth?.user?.settings))
const keyboardHint = computed(() => enterSends.value
    ? t('therapy.composer.keyboard_hint')
    : t('therapy.composer.keyboard_hint_newline', { key: sendModifierLabel(globalThis.navigator?.userAgentData?.platform || globalThis.navigator?.platform) }))
const hasMessage = computed(() => !!props.canSend)

function focusBox() {
    box.value?.focus()
}

// A reply or an edit is usually chosen in the message's own dialog; its focus goes back to its opener a tick after it
// closes, so this waits one task more.
watch(() => props.replying, (replying, was) => {
    if (replying && replying !== was) setTimeout(focusBox, 0)
})
watch(() => props.editing, (editing, was) => {
    if (editing && !was) setTimeout(focusBox, 0)
})

function send() {
    if (!hasMessage.value) return
    emit('send')
    nextTick(focusBox)
}

function cancelReply() {
    emit('cancelReply')
    nextTick(focusBox)
}

function cancelEdit() {
    emit('cancelEdit')
    nextTick(focusBox)
}

function onKeydown(event) {
    const action = composerKeyAction(event, {
        hasMessage: hasMessage.value,
        editing: props.editing,
        replying: !!props.replying,
        enterSends: enterSends.value,
    })

    if (action === KEY_ACTION.DEFAULT) return
    event.preventDefault()

    if (action === KEY_ACTION.SEND) send()
    if (action === KEY_ACTION.CANCEL) props.editing ? cancelEdit() : cancelReply()
}

// The page's useMessage().clickedIcon opens the file picker or the camera/recorder -- still inside this click, so the
// browser lets the file picker open.
function choose(type) {
    choosingAttachment.value = false
    emit('attach', type)
}

const attachments = computed(() => [
    { type: 'camera', icon: CameraIcon, label: t('therapy.composer.camera') },
    { type: 'microphone', icon: MicrophoneIcon, label: t('therapy.composer.voice') },
    { type: 'file', icon: FileIcon, label: t('therapy.composer.file') },
])

defineExpose({ focus: focusBox })
</script>

<template>
    <div class="w-full shrink-0 border-t border-gray-200 bg-white px-3 pt-2 pb-[max(0.5rem,env(safe-area-inset-bottom))] sm:rounded-lg sm:border">
        <slot name="status" />

        <template v-if="showBox">
            <div v-if="replying" class="mb-2 flex items-start gap-2 rounded-md border-l-4 border-blue-600 bg-stone-50 p-2">
                <div class="min-w-0 flex-1">
                    <p class="text-xs font-semibold text-blue-700">{{ t('therapy.composer.replying') }}</p>
                    <MessageBadge
                        :msg="replying"
                        :allow-actions="false"
                        :allow-details="false"
                        :reply="true"
                    />
                </div>
                <button
                    type="button"
                    class="inline-flex h-11 w-11 shrink-0 items-center justify-center rounded-md text-xl text-gray-600 hover:bg-gray-100 hover:text-gray-900 focus:outline-none focus-visible:ring-2 focus-visible:ring-indigo-500"
                    :aria-label="t('therapy.composer.cancel_reply')"
                    :title="t('therapy.composer.cancel_reply')"
                    @click="cancelReply"
                >
                    <svg class="h-5 w-5" viewBox="0 0 20 20" fill="currentColor" aria-hidden="true"><path d="M6.28 5.22a.75.75 0 0 0-1.06 1.06L8.94 10l-3.72 3.72a.75.75 0 1 0 1.06 1.06L10 11.06l3.72 3.72a.75.75 0 1 0 1.06-1.06L11.06 10l3.72-3.72a.75.75 0 0 0-1.06-1.06L10 8.94 6.28 5.22Z" /></svg>
                </button>
            </div>

            <div v-if="editing" class="mb-2 flex items-center justify-between gap-2 rounded-md border-l-4 border-amber-500 bg-stone-50 ps-2">
                <p class="text-sm text-gray-700">{{ t('therapy.composer.editing') }}</p>
                <button
                    type="button"
                    class="inline-flex min-h-[44px] shrink-0 items-center rounded-md px-3 text-sm font-medium text-gray-700 underline hover:bg-gray-100 focus:outline-none focus-visible:ring-2 focus-visible:ring-indigo-500"
                    @click="cancelEdit"
                >{{ t('therapy.composer.cancel_edit') }}</button>
            </div>

            <slot name="options" />

            <div v-if="files?.length" class="mb-2 flex max-h-[110px] items-center justify-start gap-2 overflow-x-auto p-1">
                <FilePreview
                    v-for="(file, idx) in files"
                    :key="idx"
                    :file="file"
                    class="h-[90px] w-[90px] shrink-0"
                    @remove-file="() => emit('removeFile', file, idx)"
                />
            </div>
        </template>

        <div class="flex items-end gap-2">
            <HelpNowInlineButton />

            <template v-if="showBox">
                <label :for="inputId" class="sr-only">{{ t('therapy.composer.label') }}</label>
                <TextBox
                    :id="inputId"
                    ref="box"
                    v-model="content"
                    rows="1"
                    class="block min-h-[44px] max-h-32 min-w-0 flex-1 resize-none [field-sizing:content]"
                    :placeholder="t('therapy.composer.placeholder')"
                    :aria-describedby="hintId"
                    @keydown="onKeydown"
                />
                <button
                    type="button"
                    class="inline-flex h-11 w-11 shrink-0 items-center justify-center rounded-md hover:bg-gray-100 focus:outline-none focus-visible:ring-2 focus-visible:ring-indigo-500"
                    :aria-label="t('therapy.composer.attach')"
                    :title="t('therapy.composer.attach_title')"
                    aria-haspopup="dialog"
                    @click="choosingAttachment = true"
                ><PaperclipIcon class="h-6 w-6" aria-hidden="true" /></button>
                <button
                    type="button"
                    class="inline-flex h-11 w-11 shrink-0 items-center justify-center rounded-md hover:bg-gray-100 focus:outline-none focus-visible:ring-2 focus-visible:ring-indigo-500 disabled:cursor-not-allowed disabled:opacity-40 disabled:hover:bg-transparent"
                    :aria-label="t('therapy.composer.send')"
                    :title="t('therapy.composer.send')"
                    :disabled="!hasMessage"
                    @click="send"
                ><PaperplaneIcon class="h-6 w-6 rotate-45" aria-hidden="true" /></button>
            </template>
            <p v-else-if="readOnly" class="min-w-0 flex-1 self-center text-sm text-gray-600">{{ t('therapy.composer.read_only') }}</p>
        </div>
        <p v-if="showBox" :id="hintId" class="sr-only sm:not-sr-only sm:mt-1 sm:block sm:text-xs sm:text-gray-500">{{ keyboardHint }}</p>

        <Modal :show="choosingAttachment" size="sm" :title="t('therapy.composer.attach_title')" @close="choosingAttachment = false">
            <div class="grid grid-cols-3 gap-3">
                <button
                    v-for="option in attachments"
                    :key="option.type"
                    type="button"
                    class="flex min-h-[88px] flex-col items-center justify-center gap-2 rounded-lg border border-gray-200 bg-white p-3 text-sm text-gray-700 hover:bg-gray-50 focus:outline-none focus-visible:ring-2 focus-visible:ring-indigo-500"
                    @click="choose(option.type)"
                >
                    <component :is="option.icon" class="h-6 w-6" aria-hidden="true" />
                    <span class="text-center">{{ option.label }}</span>
                </button>
            </div>
        </Modal>
    </div>
</template>
