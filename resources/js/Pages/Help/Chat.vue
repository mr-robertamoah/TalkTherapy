<script setup>
// SCRUM-33: a quick help chat between the person who asked and the counsellor who answered. Plain
// text; an adult can also start an audio call (audio only -- the server enforces it, and a minor needs
// a guardian's consent). Either side can end it; afterwards it stays here, read-only, for both.
import { computed, nextTick, onBeforeUnmount, onMounted, ref } from 'vue'
import axios from 'axios'
import { Head, Link } from '@inertiajs/vue3'
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue'
import PrimaryButton from '@/Components/PrimaryButton.vue'
import SecondaryButton from '@/Components/SecondaryButton.vue'
import DangerButton from '@/Components/DangerButton.vue'
import ConfirmDialog from '@/Components/ConfirmDialog.vue'
import VideoCallPanel from '@/Components/VideoCallPanel.vue'
import SafetyFlagModal from '@/Components/Safety/SafetyFlagModal.vue'
import ReportHelpRequestModal from '@/Components/HelpNow/ReportHelpRequestModal.vue'
import SafetyFlagStatusList from '@/Components/Safety/SafetyFlagStatusList.vue'
import { acquireChannel } from '@/Composables/sharedChannel'
import useHelpNow, { helpRefusal } from '@/Composables/useHelpNow'
import useConfirm from '@/Composables/useConfirm'
import useFormat from '@/Composables/useFormat'
import { t } from '@/Support/i18n'

const props = defineProps({
    helpRequest: { type: Object, required: true },
    messages: { type: Array, default: () => [] },
})

const { show: showHelp } = useHelpNow()
const { formatDate: formatDateIn, formatTime: formatTimeIn } = useFormat()

const help = ref(props.helpRequest)
const thread = ref([...props.messages])
const draft = ref('')
const sending = ref(false)
const error = ref('')
const inCall = ref(false)
const flagging = ref(false)
// SCRUM-398: the counsellor reports the request (a prank, abuse).
const reporting = ref(false)
const flagStatuses = ref(null)
const list = ref(null)
let channel = null

const connected = computed(() => help.value.status === 'CONNECTED')
const otherName = computed(() => help.value.isPerson ? (help.value.counsellorName ?? t('safety.chat.your_counsellor')) : (help.value.person?.name ?? t('safety.chat.the_person')))

async function scrollDown() {
    await nextTick()
    if (list.value) list.value.scrollTop = list.value.scrollHeight
}

async function loadMessages() {
    await axios.get(route('help.requests.messages', { helpRequest: help.value.id }))
        .then((res) => { thread.value = res.data.messages; scrollDown() })
        .catch(() => {})
}

async function loadRequest() {
    await axios.get(route('help.requests.show', { helpRequest: help.value.id }))
        .then((res) => {
            help.value = res.data.helpRequest
            if (help.value.status !== 'CONNECTED') inCall.value = false
        })
        .catch(() => {})
}

async function send() {
    const content = draft.value.trim()
    if (!content || sending.value) return
    sending.value = true
    error.value = ''
    await axios.post(route('help.requests.messages.store', { helpRequest: help.value.id }), { content })
        .then((res) => {
            thread.value.push(res.data.message)
            draft.value = ''
            scrollDown()
        })
        .catch((err) => {
            error.value = helpRefusal(err, t('safety.chat.send_failed'))
            loadRequest()
        })
        .finally(() => { sending.value = false })
}

// SCRUM-538: ending the chat and inviting them to a therapy are asked on the shared confirmation; a refusal keeps it
// open with the reason.
const { dialog: confirmDialog, ask, confirm, cancel } = useConfirm()

function askEnd() {
    ask({
        title: t('safety.chat.end_confirm.title'),
        message: help.value.isPerson ? t('safety.chat.end_confirm.message_person') : t('safety.chat.end_confirm.message'),
        confirmLabel: t('safety.chat.end_confirm.confirm'),
        cancelLabel: t('safety.chat.end_confirm.cancel'),
    }, async () => {
        try {
            const res = await axios.post(route('help.requests.end', { helpRequest: help.value.id }))
            help.value = res.data.helpRequest
            inCall.value = false
        } catch (err) {
            return helpRefusal(err, t('safety.chat.end_confirm.failed'))
        }
    })
}

// TT-4.4c: the counsellor invites the person to continue in a regular therapy with them (nothing is lost: primary).
function askInvite() {
    ask({
        title: t('safety.chat.invite_confirm.title'),
        message: t('safety.chat.invite_confirm.message'),
        confirmLabel: t('safety.chat.invite_confirm.confirm'),
        variant: 'primary',
    }, async () => {
        try {
            const res = await axios.post(route('help.requests.invite', { helpRequest: help.value.id }))
            help.value = res.data.helpRequest
        } catch (err) {
            return helpRefusal(err, t('safety.chat.invite_confirm.failed'))
        }
    })
}

function formatDate(value) {
    return formatDateIn(value, { day: 'numeric', month: 'short', year: 'numeric' })
}

function formatTime(value) {
    return formatTimeIn(value, { hour: '2-digit', minute: '2-digit' })
}

onMounted(() => {
    scrollDown()
    channel = acquireChannel(`help-requests.${help.value.id}`)
    channel?.listen('.help.message', () => loadMessages())
    channel?.listen('.help.updated', () => loadRequest())
})

onBeforeUnmount(() => channel?.release())
</script>

<template>
    <Head :title="t('safety.chat.title')" />

    <AuthenticatedLayout>
        <template #header>
            <h2 class="text-xl font-semibold leading-tight text-gray-800">{{ t('safety.chat.title') }}</h2>
        </template>

        <div class="mx-auto w-full max-w-3xl space-y-4 px-4 py-6">
            <div class="flex flex-wrap items-center justify-between gap-3 rounded-lg border border-gray-200 bg-white p-4 shadow-sm">
                <div class="min-w-0">
                    <p class="font-semibold text-gray-900">{{ otherName }}</p>
                    <p class="text-sm text-gray-600">
                        <template v-if="connected">{{ !help.isPerson && help.person?.isMinor ? t('safety.chat.open_minor') : t('safety.chat.open') }}</template>
                        <template v-else-if="help.transcriptDeleted">{{ t('safety.chat.ended') }}</template>
                        <template v-else>{{ t('safety.chat.ended_readable') }}</template>
                    </p>
                </div>
                <div class="flex flex-wrap gap-2">
                    <SecondaryButton type="button" @click="showHelp">{{ t('safety.chat.emergency_numbers') }}</SecondaryButton>
                    <SecondaryButton v-if="connected && help.audioPossible && !inCall" type="button" @click="inCall = true">{{ t('safety.chat.start_audio') }}</SecondaryButton>
                    <!-- SCRUM-32: the counsellor can raise a safety flag (during the chat, or for a while after). -->
                    <SecondaryButton v-if="help.canRaiseSafetyFlag" type="button" @click="flagging = true">{{ t('safety.chat.raise_flag') }}</SecondaryButton>
                    <!-- SCRUM-398: the counsellor reports the request; nothing changes for the person. -->
                    <SecondaryButton v-if="help.canReport" type="button" @click="reporting = true">{{ t('safety.chat.report') }}</SecondaryButton>
                    <DangerButton v-if="connected" type="button" @click="askEnd">{{ t('safety.chat.end') }}</DangerButton>
                </div>
            </div>

            <!-- TT-4.4c: an invitation to continue in a regular therapy. -->
            <section v-if="help.invite" class="rounded-lg border border-blue-200 bg-blue-50 p-4" aria-labelledby="help-invite-title">
                <h3 id="help-invite-title" class="font-semibold text-blue-900">
                    {{ help.invite.byCounsellor
                        ? t('safety.chat.invite_by_counsellor', { name: help.invite.counsellorName ?? t('safety.chat.your_counsellor') })
                        : t('safety.chat.invite_suggested', { name: help.invite.counsellorName ?? t('safety.chat.your_counsellor_lower') }) }}
                </h3>
                <p class="mt-1 text-sm text-blue-900">{{ help.invite.byCounsellor ? '' : `${t('safety.chat.invite_suggested_note')} ` }}{{ t('safety.chat.invite_body') }}</p>
                <Link :href="route('counsellor.show', { counsellorId: help.invite.counsellorId, start: 'therapy' })" class="mt-3 inline-flex min-h-[44px] items-center rounded-md bg-gray-800 px-4 text-sm font-semibold text-white hover:bg-gray-700">
                    {{ help.invite.counsellorName ? t('safety.chat.invite_start', { name: help.invite.counsellorName }) : t('safety.chat.invite_start_them') }}
                </Link>
            </section>
            <div v-else-if="!help.isPerson && (help.canInvite || help.invitedAt)" class="flex flex-wrap items-center justify-between gap-3 rounded-lg border border-gray-200 bg-white p-4 shadow-sm">
                <p v-if="help.invitedAt" class="text-sm text-gray-700">{{ t('safety.chat.invited_on', { date: formatDate(help.invitedAt) }) }}</p>
                <template v-else>
                    <p class="text-sm text-gray-700">{{ t('safety.chat.invite_prompt') }}</p>
                    <SecondaryButton type="button" @click="askInvite">{{ t('safety.chat.invite') }}</SecondaryButton>
                </template>
            </div>

            <!-- SCRUM-32 (TT-4.3b): the counsellor's safety flags for this person, and where they stand. -->
            <SafetyFlagStatusList v-if="!help.isPerson && $page.props.features?.safetyFlags" ref="flagStatuses" :url="route('help.requests.safety_flags', { helpRequest: help.id })" />

            <p v-if="help.isPerson" class="text-xs text-gray-600">{{ t('safety.chat.not_emergency') }}</p>
            <p v-if="connected && !help.audioPossible" class="text-xs text-gray-600">
                {{ help.audioUnavailable === 'minor' ? t('safety.chat.text_only_minor') : t('safety.chat.text_only') }}
            </p>

            <VideoCallPanel v-if="inCall && help.sessionId" :session="{ id: help.sessionId }" @close="inCall = false" />

            <section class="rounded-lg border border-gray-200 bg-white shadow-sm" :aria-label="t('safety.chat.messages')">
                <ol ref="list" class="max-h-[55vh] min-h-[240px] space-y-3 overflow-y-auto p-4" aria-live="polite">
                    <li v-if="help.transcriptDeleted" class="text-sm text-gray-600">{{ t('safety.chat.deleted') }}</li>
                    <li v-else-if="!thread.length" class="text-sm text-gray-600">{{ t('safety.chat.empty') }}</li>
                    <li v-for="message in thread" :key="message.id" class="flex" :class="message.mine ? 'justify-end' : 'justify-start'">
                        <div class="max-w-[80%] rounded-lg px-3 py-2 text-sm" :class="message.mine ? 'bg-blue-600 text-white' : 'border border-gray-200 bg-gray-50 text-gray-900'">
                            <p class="text-xs font-medium" :class="message.mine ? 'text-blue-100' : 'text-gray-600'">{{ message.sender }} · {{ formatTime(message.createdAt) }}</p>
                            <p class="mt-0.5 whitespace-pre-wrap break-words">{{ message.content }}</p>
                        </div>
                    </li>
                </ol>

                <form v-if="connected" class="flex items-end gap-2 border-t border-gray-100 p-3" @submit.prevent="send">
                    <label for="help-chat-message" class="sr-only">{{ t('safety.chat.message') }}</label>
                    <textarea
                        id="help-chat-message"
                        v-model="draft"
                        rows="2"
                        maxlength="2000"
                        class="block w-full resize-none rounded-md border-gray-300 text-sm shadow-sm focus:border-blue-500 focus:ring-blue-500"
                        :placeholder="t('safety.chat.placeholder')"
                        @keydown.enter.exact.prevent="send"
                    ></textarea>
                    <PrimaryButton :disabled="sending || !draft.trim()">{{ t('safety.chat.send') }}</PrimaryButton>
                </form>
                <p v-if="error" class="px-4 pb-3 text-sm text-red-700" role="alert">{{ error }}</p>
            </section>
        </div>

        <SafetyFlagModal
            v-if="help.canRaiseSafetyFlag"
            @raised="flagStatuses?.load()"
            :show="flagging"
            :url="route('help.requests.safety_flag', { helpRequest: help.id })"
            :person-name="otherName"
            @close="flagging = false"
        />

        <ReportHelpRequestModal
            :show="reporting"
            :help-request-id="help.id"
            @reported="loadRequest"
            @close="reporting = false"
        />

        <ConfirmDialog v-bind="confirmDialog" @confirm="confirm" @cancel="cancel" />
    </AuthenticatedLayout>
</template>
