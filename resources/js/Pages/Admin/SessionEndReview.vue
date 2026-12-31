<script setup>
import { computed } from 'vue'
import { Head, Link, useForm } from '@inertiajs/vue3'
import AdminLayout from '@/Layouts/AdminLayout.vue'
import Card from '@/Components/Card.vue'
import Alert from '@/Components/Alert.vue'
import PrimaryButton from '@/Components/PrimaryButton.vue'
import InputLabel from '@/Components/InputLabel.vue'
import InputError from '@/Components/InputError.vue'
import AdminStatusPill from '@/Components/Admin/AdminStatusPill.vue'
import useAlert from '@/Composables/useAlert'
// SCRUM-554: dates in UTC, the days the list's date filters use.
import { formatUtc } from '@/Support/commissionFree.js'

// SCRUM-387: the admin area's shell (sidebar inside AuthenticatedLayout), kept across admin pages.
defineOptions({ layout: AdminLayout })

// SCRUM-558 (M5): one session whose end waits for an administrator -- the session and its therapy (an anonymous client
// or member by their alias only), why it is here, a raised concern's words (shown as plain text; opening the page is
// recorded), its timeline, and the decision: held (billed, as a confirmation would be) or abandoned (not billed; the
// client is pointed to a refund). A reason is required either way, kept with the review; the people in the session
// are told the outcome, never who decided or why.

const props = defineProps({
    review: { type: Object, required: true },
})

const { alertData, clearAlertData, setFailedAlertData, setSuccessAlertData } = useAlert()

const isOpen = computed(() => props.review.status === 'open')
// Closed undecided: the session stopped waiting for its end some other way, or was deleted.
const isSuperseded = computed(() => props.review.status === 'superseded')
const form = useForm({ decision: '', reason: '' })
const reasonLength = computed(() => form.reason.trim().length)
const canDecide = computed(() => !!form.decision && reasonLength.value >= props.review.decisionReasonMin && form.reason.length <= props.review.decisionReasonMax && !form.processing)

const formatDate = (value) => formatUtc(value) || '--'

const timeline = computed(() => [
    { label: 'Session ended (scheduled)', at: props.review.session.endTime },
    { label: 'End asked for', at: props.review.session.endRequestedAt },
    { label: 'Reminder sent', at: props.review.session.endRemindedAt },
    { label: 'Sent for review', at: props.review.createdAt },
    { label: isSuperseded.value ? 'Closed undecided' : 'Decided', at: props.review.decidedAt },
].filter((step) => step.at))

function decide() {
    form.post(route('administrator.session_end_reviews.decide', { review: props.review.id }), {
        preserveScroll: true,
        onSuccess: () => setSuccessAlertData({ message: form.decision === 'held' ? 'Decided: held. The people in the session are told.' : 'Decided: abandoned. The people in the session are told.' }),
        onError: (errors) => { if (errors.alert) setFailedAlertData({ message: errors.alert }) },
    })
}
</script>

<template>
    <Head :title="`Session review ${review.reference}`" />

    <div>
        <div class="my-8 w-full max-w-4xl mx-auto space-y-6 px-4">
            <div>
                <Link :href="route('administrator.session_end_reviews')" class="text-sm text-gray-600 hover:underline">&larr; all sessions awaiting a decision</Link>
                <div class="mt-2 flex flex-wrap items-center gap-3">
                    <h1 class="text-2xl font-bold text-gray-900 break-all">{{ review.reference }}</h1>
                    <AdminStatusPill :label="isOpen ? 'waiting for a decision' : (isSuperseded ? 'closed undecided' : `decided: ${review.decision}`)" :tone="isOpen ? 'amber' : (isSuperseded ? 'gray' : 'green')" />
                </div>
                <div class="w-16 h-1 bg-blue-600 mt-2"></div>
                <p v-if="review.note" class="mt-2 text-sm text-gray-600">Opening this review was recorded in the read log.</p>
            </div>

            <Card as="section">
                <h2 class="font-semibold text-gray-900">{{ review.reasonLabel }}</h2>
                <dl class="mt-4 grid grid-cols-1 sm:grid-cols-2 gap-x-6 gap-y-3 text-sm">
                    <div class="min-w-0">
                        <dt class="text-gray-500">Session</dt>
                        <dd class="text-gray-900 break-words">{{ review.session.name }} <span class="text-gray-500">({{ review.session.type === 'IN_PERSON' ? 'in person' : 'online' }})</span></dd>
                    </div>
                    <div v-if="review.therapy" class="min-w-0">
                        <dt class="text-gray-500">{{ review.therapy.kind === 'group' ? 'Group' : 'Therapy' }}</dt>
                        <dd class="text-gray-900 break-words">{{ review.therapy.name }}</dd>
                    </div>
                    <div v-if="review.therapy?.client" class="min-w-0">
                        <dt class="text-gray-500">Client</dt>
                        <dd class="text-gray-900 break-words">{{ review.therapy.client }}</dd>
                    </div>
                    <div v-if="review.therapy?.counsellor" class="min-w-0">
                        <dt class="text-gray-500">Counsellor</dt>
                        <dd class="text-gray-900 break-words">{{ review.therapy.counsellor }}</dd>
                    </div>
                    <div v-if="review.therapy?.members !== null && review.therapy?.members !== undefined">
                        <dt class="text-gray-500">Members</dt>
                        <dd class="text-gray-900">{{ review.therapy.members }}</dd>
                    </div>
                    <div v-if="review.raisedBy" class="min-w-0">
                        <dt class="text-gray-500">Raised by</dt>
                        <dd class="text-gray-900 break-words">{{ review.raisedBy }}</dd>
                    </div>
                </dl>
                <div v-if="review.note" class="mt-4 border-t border-gray-100 pt-4 text-sm">
                    <div class="text-gray-500">What they wrote</div>
                    <p class="mt-1 text-gray-900 whitespace-pre-line break-words">{{ review.note }}</p>
                </div>
            </Card>

            <Card as="section">
                <h2 class="font-semibold text-gray-900">Timeline</h2>
                <ul class="mt-2 divide-y divide-gray-100 border border-gray-100 rounded-md text-sm">
                    <li v-for="step in timeline" :key="step.label" class="px-3 py-2 flex flex-wrap justify-between gap-2">
                        <span class="text-gray-900">{{ step.label }}</span>
                        <span class="text-gray-500 whitespace-nowrap">{{ formatDate(step.at) }}</span>
                    </li>
                </ul>
            </Card>

            <Card as="section">
                <h2 class="font-semibold text-gray-900">Decision</h2>
                <template v-if="isOpen && review.session.stillWaiting">
                    <p class="mt-1 text-sm text-gray-600">
                        Held confirms the session took place: it is billed and its counsellor earns its star, as if the other
                        side had confirmed it. Abandoned closes it without billing; its client is pointed to their payments
                        to ask for a refund. The people in the session are told the outcome, never who decided or why.
                    </p>
                    <p v-if="review.therapy?.cannotProceed" class="mt-3 rounded-md border border-amber-200 bg-amber-50 px-3 py-2 text-sm text-amber-800">
                        This therapy can't go on right now (its counsellor is suspended, or a minor in it is paused for a
                        missing guardian). You can still decide it held, but check that the session really took place.
                    </p>
                    <form class="mt-4 space-y-4" @submit.prevent="decide">
                        <fieldset>
                            <legend class="text-sm font-medium text-gray-700">The session</legend>
                            <div class="mt-2 flex flex-wrap gap-4 text-sm">
                                <label class="inline-flex items-center gap-2 min-h-[44px]"><input v-model="form.decision" type="radio" value="held" class="text-indigo-600 focus:ring-indigo-500" /> was held</label>
                                <label class="inline-flex items-center gap-2 min-h-[44px]"><input v-model="form.decision" type="radio" value="abandoned" class="text-indigo-600 focus:ring-indigo-500" /> is closed as abandoned</label>
                            </div>
                            <InputError :message="form.errors.decision" />
                        </fieldset>
                        <div>
                            <InputLabel for="review-reason" :value="`Why (${review.decisionReasonMin} to ${review.decisionReasonMax} characters, only administrators see it)`" />
                            <textarea
                                id="review-reason"
                                v-model="form.reason"
                                rows="4"
                                :maxlength="review.decisionReasonMax"
                                class="mt-1 block w-full border-gray-300 focus:border-indigo-500 focus:ring-indigo-500 rounded-md shadow-sm text-sm"
                            ></textarea>
                            <InputError :message="form.errors.reason" />
                        </div>
                        <PrimaryButton type="submit" :disabled="!canDecide">{{ form.processing ? 'Saving...' : 'Decide' }}</PrimaryButton>
                    </form>
                </template>
                <p v-else-if="isOpen" class="mt-1 text-sm text-gray-600">This session isn't waiting for its end any more, so there is nothing to decide.</p>
                <p v-else-if="isSuperseded" class="mt-1 text-sm text-gray-600">
                    Closed without a decision {{ formatDate(review.decidedAt) }}: the session stopped waiting for its end some other way, or was deleted.
                </p>
                <template v-else>
                    <p class="mt-1 text-sm text-gray-600">
                        Decided {{ review.decision === 'held' ? 'held' : 'abandoned' }} {{ formatDate(review.decidedAt) }}<template v-if="review.decidedBy"> by {{ review.decidedBy }}</template>.
                    </p>
                    <p v-if="review.decisionReason" class="mt-2 text-sm text-gray-900 whitespace-pre-line break-words">{{ review.decisionReason }}</p>
                </template>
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
