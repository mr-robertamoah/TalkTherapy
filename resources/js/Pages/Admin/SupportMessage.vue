<script setup>
import { computed, ref } from 'vue'
import { Head, Link, router, useForm } from '@inertiajs/vue3'
import AdminLayout from '@/Layouts/AdminLayout.vue'
import Card from '@/Components/Card.vue'
import Alert from '@/Components/Alert.vue'
import PrimaryButton from '@/Components/PrimaryButton.vue'
import SecondaryButton from '@/Components/SecondaryButton.vue'
import InputLabel from '@/Components/InputLabel.vue'
import InputError from '@/Components/InputError.vue'
import AdminStatusPill from '@/Components/Admin/AdminStatusPill.vue'
import useAlert from '@/Composables/useAlert'
// SCRUM-554: dates in UTC, the days the inbox's date filters use.
import { formatUtc } from '@/Support/commissionFree.js'

// SCRUM-387: the admin area's shell (sidebar inside AuthenticatedLayout), kept across admin pages.
defineOptions({ layout: AdminLayout })

// SCRUM-580 (SCRUM-560 M2): one support message -- what it says (shown as plain text), who sent it, what it is about,
// and its history. Opening this page is recorded in the read log. Marking it handled or reopening it can be undone,
// so neither asks first. SCRUM-582: replies -- emailed to the sender, signed by the team; shown in the history as plain
// text, with a marker when the email could not be delivered.

const props = defineProps({
    message: { type: Object, required: true },
})

const { alertData, clearAlertData, setFailedAlertData, setSuccessAlertData } = useAlert()

const isOpen = computed(() => props.message.status === 'open')
const busy = ref(false)

const eventLabels = {
    handled: 'marked it handled',
    reopened: 'reopened it',
    replied: 'replied',
}

const formatDate = (value) => formatUtc(value) || '--'

// SCRUM-582: the same ceiling as ReplyToContactRequest::BODY_MAX.
const REPLY_MAX = 5000
const replyForm = useForm({ body: '' })
const replyLength = computed(() => replyForm.body.length)
const canSend = computed(() => replyForm.body.trim().length > 0 && replyLength.value <= REPLY_MAX && !replyForm.processing)

function sendReply() {
    replyForm.post(route('administrator.support_messages.reply', { contact: props.message.id }), {
        preserveScroll: true,
        onSuccess: () => {
            replyForm.reset()
            setSuccessAlertData({ message: 'Reply sent. It is being emailed to the sender.' })
        },
        onError: (errors) => {
            if (errors.alert) setFailedAlertData({ message: errors.alert })
        },
    })
}

function changeStatus(status) {
    busy.value = true
    router.post(route('administrator.support_messages.transition', { contact: props.message.id }), { status }, {
        preserveScroll: true,
        onSuccess: () => setSuccessAlertData({ message: status === 'handled' ? 'Marked handled.' : 'Reopened.' }),
        onError: (errors) => setFailedAlertData({ message: errors.alert ?? Object.values(errors)[0] ?? 'Something went wrong.' }),
        onFinish: () => { busy.value = false },
    })
}
</script>

<template>
    <Head :title="`Support message ${message.reference}`" />

    <div>
        <div class="my-8 w-full max-w-4xl mx-auto space-y-6 px-4">
            <div>
                <Link :href="route('administrator.support_messages')" class="text-sm text-gray-600 hover:underline">&larr; all support messages</Link>
                <div class="mt-2 flex flex-wrap items-center gap-3">
                    <h1 class="text-2xl font-bold text-gray-900 break-all">{{ message.reference }}</h1>
                    <AdminStatusPill :label="message.statusLabel" :tone="isOpen ? 'amber' : 'green'" />
                </div>
                <div class="w-16 h-1 bg-blue-600 mt-2"></div>
                <p class="mt-2 text-sm text-gray-600">Opening this message was recorded in the read log.</p>
            </div>

            <Card as="section">
                <h2 class="font-semibold text-gray-900">{{ message.typeLabel }}</h2>
                <dl class="mt-4 grid grid-cols-1 sm:grid-cols-2 gap-x-6 gap-y-3 text-sm">
                    <div class="min-w-0">
                        <dt class="text-gray-500">From</dt>
                        <dd v-if="message.sender.kind === 'guest'" class="text-gray-900 break-words">
                            {{ message.sender.name }} <span class="text-gray-500">(guest, not signed in)</span>
                        </dd>
                        <dd v-else class="text-gray-900 break-words">
                            {{ message.sender.name }}
                            <span v-if="message.sender.username" class="text-gray-500">@{{ message.sender.username }}</span>
                            <span v-if="message.sender.asCounsellor" class="text-gray-500"> (as their counsellor profile)</span>
                            <span v-if="message.sender.closed" class="text-gray-500"> (account closed)</span>
                        </dd>
                    </div>
                    <div class="min-w-0">
                        <dt class="text-gray-500">Email</dt>
                        <dd class="text-gray-900 break-all">{{ message.sender.email ?? '--' }}</dd>
                    </div>
                    <div v-if="message.organisation" class="min-w-0">
                        <dt class="text-gray-500">Organisation</dt>
                        <dd class="text-gray-900 break-words">{{ message.organisation }}</dd>
                    </div>
                    <div>
                        <dt class="text-gray-500">Sent</dt>
                        <dd class="text-gray-900">{{ formatDate(message.createdAt) }}</dd>
                    </div>
                    <div v-if="message.about" class="min-w-0">
                        <dt class="text-gray-500">About</dt>
                        <dd class="text-gray-900">{{ message.about.label }}</dd>
                    </div>
                </dl>
                <div class="mt-4 border-t border-gray-100 pt-4 text-sm">
                    <div class="text-gray-500">Message</div>
                    <p class="mt-1 text-gray-900 whitespace-pre-line break-words">{{ message.content }}</p>
                </div>
            </Card>

            <Card as="section">
                <h2 class="font-semibold text-gray-900">Status</h2>
                <p v-if="isOpen" class="mt-1 text-sm text-gray-600">Mark it handled once it needs nothing more from the team.</p>
                <p v-else class="mt-1 text-sm text-gray-600">
                    Handled {{ formatDate(message.handledAt) }}<template v-if="message.handledBy"> by {{ message.handledBy }}</template>.
                </p>
                <div class="mt-4">
                    <PrimaryButton v-if="isOpen" type="button" :disabled="busy" @click="() => changeStatus('handled')">Mark handled</PrimaryButton>
                    <SecondaryButton v-else type="button" :disabled="busy" @click="() => changeStatus('open')">Reopen</SecondaryButton>
                </div>

                <div class="mt-6">
                    <h3 class="text-sm font-semibold text-gray-900">History</h3>
                    <p v-if="!message.events.length" class="mt-1 text-sm text-gray-600">Nothing yet.</p>
                    <ul v-else class="mt-2 divide-y divide-gray-100 border border-gray-100 rounded-md text-sm">
                        <li v-for="event in message.events" :key="event.id" class="px-3 py-2">
                            <div class="flex flex-wrap justify-between gap-2">
                                <span class="text-gray-900 break-words">
                                    {{ event.by }} {{ eventLabels[event.event] ?? event.event }}
                                    <span v-if="event.mailFailed" class="ml-1 inline-block rounded bg-red-50 px-1.5 py-0.5 text-xs font-medium text-red-700 border border-red-200">Email not delivered</span>
                                </span>
                                <span class="text-gray-500 whitespace-nowrap">{{ formatDate(event.at) }}</span>
                            </div>
                            <p v-if="event.body" class="mt-1 text-gray-700 whitespace-pre-wrap break-words">{{ event.body }}</p>
                        </li>
                    </ul>
                </div>
            </Card>

            <Card as="section">
                <h2 class="font-semibold text-gray-900">Reply</h2>
                <p v-if="message.canReply" class="mt-1 text-sm text-gray-600">
                    Emailed to the sender with its reference, signed "TalkTherapy support" -- your name is not shown.
                    Replying doesn't change the status.
                </p>
                <p v-else class="mt-1 text-sm text-gray-600">There is no email address left to reply to: the sender's account was closed and erased.</p>
                <p v-if="message.canReply && message.replyAddressNote" class="mt-3 rounded-md border border-amber-200 bg-amber-50 px-3 py-2 text-sm text-amber-800">{{ message.replyAddressNote }}</p>
                <form v-if="message.canReply" class="mt-4" @submit.prevent="sendReply">
                    <InputLabel for="support-reply" value="Your reply" />
                    <textarea
                        id="support-reply"
                        v-model="replyForm.body"
                        rows="6"
                        :maxlength="REPLY_MAX"
                        aria-describedby="support-reply-count"
                        class="mt-1 block w-full border-gray-300 focus:border-indigo-500 focus:ring-indigo-500 rounded-md shadow-sm text-sm"
                    ></textarea>
                    <div class="mt-1 flex flex-wrap justify-between gap-2">
                        <InputError :message="replyForm.errors.body" />
                        <span id="support-reply-count" class="ml-auto text-xs text-gray-500">{{ replyLength }} / {{ REPLY_MAX }}</span>
                    </div>
                    <div class="mt-3">
                        <PrimaryButton type="submit" :disabled="!canSend">{{ replyForm.processing ? 'Sending...' : 'Send reply' }}</PrimaryButton>
                    </div>
                </form>
            </Card>
        </div>
    </div>

    <Alert
        :show="alertData.show"
        :type="alertData.type"
        :message="alertData.message"
        :time="alertData.time"
        @close="clearAlertData"
    />
</template>
