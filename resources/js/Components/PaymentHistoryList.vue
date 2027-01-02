<script setup>
// SCRUM-530 / SCRUM-534: the one payment list -- a client's own payments (Payments/Index) and a guardian's read-only view
// of a minor ward's (Payments/Ward). Filters (dates, status) and paging are server visits to `url`; rows come from
// PaymentHistoryRowResource. Read-only on purpose: no pay or refund controls here (those stay on the therapy page) --
// with one exception (SCRUM-623, the user's SCRUM-593 decision: only the paying guardian asks for a refund): on the
// person's own page, a payment they made for someone else's place (a guardian for their ward) offers "Request a refund",
// because the therapy page's control is for its participants only. Shown only when the server says asking would pass
// (canRequestRefund); a guardian's view of a ward stays read-only.
// A card per payment at every width (a short grid inside it from sm up), so nothing scrolls sideways at 390px.
import { computed, nextTick, ref, useId, watch } from 'vue'
import { router, usePage } from '@inertiajs/vue3'
import Card from '@/Components/Card.vue'
import InputError from '@/Components/InputError.vue'
import InputLabel from '@/Components/InputLabel.vue'
import Pagination from '@/Components/Pagination.vue'
import PrimaryButton from '@/Components/PrimaryButton.vue'
import SecondaryButton from '@/Components/SecondaryButton.vue'
import SimulatedBadge from '@/Components/SimulatedBadge.vue'
import TextBox from '@/Components/TextBox.vue'
import TextInput from '@/Components/TextInput.vue'
import useFormat from '@/Composables/useFormat'
import usePayment from '@/Composables/usePayment'
import { filtersQuery, hasFilters, paymentRowView, refundReasonProblem } from '@/Support/paymentHistory.js'
import { t } from '@/Support/i18n'

const props = defineProps({
    // A PaymentHistoryRowResource collection: { data, meta, links }.
    payments: { type: Object, required: true },
    // The filters in force ({ from, to, status }, only those given).
    filters: { type: Object, default: () => ({}) },
    // The statuses a payment can have (the status filter's options).
    statuses: { type: Array, default: () => [] },
    // Where filters and pages are visited.
    url: { type: String, required: true },
    // 'own' or 'ward' -- only some wording differs.
    mode: { type: String, default: 'own' },
    // The ward's name, for the guardian's empty state.
    wardName: { type: String, default: '' },
})

// Literal keys (greppable -- tests/js/i18n.test.mjs), by the codes paymentRowView() gives.
const STATUS_TEXT = {
    SUCCESS: () => t('payments.status.SUCCESS'),
    PENDING: () => t('payments.status.PENDING'),
    FAILED: () => t('payments.status.FAILED'),
    ABANDONED: () => t('payments.status.ABANDONED'),
    PRICE_CHANGED: () => t('payments.status.PRICE_CHANGED'),
    ALREADY_PAID: () => t('payments.status.ALREADY_PAID'),
    unknown: () => t('payments.status.unknown'),
}
const REFUND_TEXT = {
    PENDING: () => t('payments.refund.PENDING'),
    PROCESSING: () => t('payments.refund.PROCESSING'),
    SUCCESS: () => t('payments.refund.SUCCESS'),
    FAILED: () => t('payments.refund.FAILED'),
    unknown: () => t('payments.refund.unknown'),
}
const ORGANIZATION_TEXT = {
    your: () => t('payments.list.paid_by_your_organisation'),
    their: () => t('payments.list.paid_by_their_organisation'),
}

// SCRUM-620 (SCRUM-593): who paid, by the codes payerLine() gives.
const PAYER_TEXT = {
    guardian: (name) => (name ? t('payments.list.paid_by_your_guardian', { name }) : t('payments.list.paid_by_your_guardian_unnamed')),
    for_ward: (name) => t('payments.list.paid_for_ward', { name }),
    for_former_ward: () => t('payments.list.paid_for_former_ward'),
    you: () => t('payments.list.paid_by_you'),
    another_guardian: () => t('payments.list.paid_by_another_guardian'),
}

const statusText = (status) => (STATUS_TEXT[status] ?? STATUS_TEXT.unknown)()
const refundText = (status) => (REFUND_TEXT[status] ?? REFUND_TEXT.unknown)()

const { formatDate, formatMoney } = useFormat()
const page = usePage()
const errors = computed(() => page.props.errors ?? {})

const ids = { from: useId(), to: useId(), status: useId(), list: useId() }
const form = ref(blankForm(props.filters))
const loading = ref(false)

watch(() => props.filters, (filters) => { form.value = blankForm(filters) })

function blankForm(filters) {
    return { from: filters?.from ?? '', to: filters?.to ?? '', status: filters?.status ?? '' }
}

const rows = computed(() => (props.payments?.data ?? []).map((row) => ({ id: row.id, ...paymentRowView(row, props.mode) })))
const filtered = computed(() => hasFilters(props.filters))
const emptyText = computed(() => {
    if (filtered.value) return t('payments.empty.filtered')

    return props.mode === 'ward' ? t('payments.empty.ward', { name: props.wardName }) : t('payments.empty.own')
})

function visit(url, data = {}) {
    router.get(url, data, {
        preserveState: true,
        preserveScroll: true,
        onStart: () => { loading.value = true },
        onFinish: () => { loading.value = false },
    })
}

function apply() {
    visit(props.url, filtersQuery(form.value))
}

function clear() {
    form.value = blankForm({})
    visit(props.url)
}

function day(value) {
    return formatDate(value, { year: 'numeric', month: 'short', day: 'numeric' })
}

// SCRUM-623: the payer's refund request for a payment made for someone else's place -- one open form at a time.
const REASON_PROBLEM_TEXT = {
    too_short: () => t('payments.list.refund_request.too_short'),
    too_long: () => t('payments.list.refund_request.too_long'),
}
const { requestRefund } = usePayment(ref(null))
const refund = ref({ rowId: null, reason: '', error: '', sending: false })
// Rows asked about on this page, shown as waiting until the list comes back from the server.
const sentRowIds = ref(new Set())
const refundNotice = ref('')
const reasonId = useId()
const reasonHintId = useId()
const reasonNoteId = useId()
const reasonErrorId = useId()
const reasonBox = ref(null)

function refundState(row) {
    return sentRowIds.value.has(row.id) ? 'pending' : row.refundRequest
}

async function openRefund(row) {
    refund.value = { rowId: row.id, reason: '', error: '', sending: false }
    refundNotice.value = ''
    // Into the reason box, once the form has replaced the button (a ref inside the rows' v-for is a list; one form is open).
    await nextTick()
    const box = Array.isArray(reasonBox.value) ? reasonBox.value[0] : reasonBox.value
    box?.focus()
}

function closeRefund() {
    refund.value = { rowId: null, reason: '', error: '', sending: false }
}

async function sendRefund(row) {
    if (refund.value.sending) return
    const problem = refundReasonProblem(refund.value.reason)
    if (problem) {
        refund.value.error = REASON_PROBLEM_TEXT[problem]()
        return
    }

    refund.value.sending = true
    refund.value.error = ''
    try {
        await requestRefund(row.id, refund.value.reason.trim())
        sentRowIds.value = new Set([...sentRowIds.value, row.id])
        closeRefund()
        refundNotice.value = t('payments.list.refund_request.sent')
        router.reload({ only: ['payments'], preserveScroll: true })
    } catch (error) {
        refund.value.error = error?.message || t('payments.list.refund_request.failed')
        refund.value.sending = false
    }
}
</script>

<template>
    <div class="space-y-4">
        <Card as="form" :aria-label="t('payments.filters.title')" @submit.prevent="apply">
            <div class="grid grid-cols-1 gap-4 sm:grid-cols-3">
                <div>
                    <InputLabel :for="ids.from" :value="t('payments.filters.from')" />
                    <TextInput :id="ids.from" v-model="form.from" type="date" class="mt-1 block w-full" />
                    <InputError class="mt-1" :message="errors.from" />
                </div>
                <div>
                    <InputLabel :for="ids.to" :value="t('payments.filters.to')" />
                    <TextInput :id="ids.to" v-model="form.to" type="date" class="mt-1 block w-full" />
                    <InputError class="mt-1" :message="errors.to" />
                </div>
                <div>
                    <InputLabel :for="ids.status" :value="t('payments.filters.status')" />
                    <select
                        :id="ids.status"
                        v-model="form.status"
                        class="mt-1 block w-full rounded-md border-gray-300 shadow-sm focus:border-indigo-500 focus:ring-indigo-500"
                    >
                        <option value="">{{ t('payments.filters.any_status') }}</option>
                        <option v-for="status in statuses" :key="status" :value="status">{{ statusText(status) }}</option>
                    </select>
                    <InputError class="mt-1" :message="errors.status" />
                </div>
            </div>
            <div class="mt-4 flex flex-wrap gap-3">
                <PrimaryButton type="submit" :busy="loading">{{ t('payments.filters.apply') }}</PrimaryButton>
                <SecondaryButton v-if="filtered" :disabled="loading" @click="clear">{{ t('payments.filters.clear') }}</SecondaryButton>
            </div>
        </Card>

        <p v-if="refundNotice" class="rounded-lg border border-green-200 bg-green-50 p-3 text-sm text-green-900" role="status">{{ refundNotice }}</p>

        <p v-if="!rows.length" class="rounded-lg border border-gray-200 bg-white p-4 text-sm text-gray-700 shadow-sm sm:p-6" role="status">
            {{ emptyText }}
        </p>

        <ul v-else :id="ids.list" role="list" :aria-label="t('payments.list.label')" :aria-busy="loading ? 'true' : 'false'" class="space-y-3">
            <Card v-for="row in rows" :key="row.id" as="li" class="text-sm text-gray-700">
                <div class="flex flex-wrap items-start justify-between gap-2">
                    <div class="min-w-0">
                        <p class="font-medium text-gray-900 [overflow-wrap:anywhere]">{{ row.subjectLabel ?? t('payments.list.unknown_subject') }}</p>
                        <p class="text-xs text-gray-500">
                            <span class="sr-only">{{ t('payments.list.date') }}: </span>
                            <time :datetime="row.createdAt">{{ day(row.createdAt) }}</time>
                        </p>
                        <p v-if="row.payer" class="text-xs text-gray-700 [overflow-wrap:anywhere]">{{ PAYER_TEXT[row.payer](row.payerName) }}</p>
                    </div>
                    <div class="flex shrink-0 flex-wrap items-center gap-1.5">
                        <SimulatedBadge v-if="row.simulated" />
                        <span class="rounded-full px-2.5 py-0.5 text-xs font-semibold" :class="row.tone">
                            <span class="sr-only">{{ t('payments.list.status') }}: </span>{{ statusText(row.status) }}
                        </span>
                    </div>
                </div>

                <dl class="mt-3 grid grid-cols-1 gap-2 sm:grid-cols-3">
                    <div>
                        <dt class="text-xs text-gray-500">{{ t('payments.list.amount') }}</dt>
                        <dd v-if="row.amount" class="font-semibold text-gray-900">{{ formatMoney(row.amount.minor, row.amount.currency) }}</dd>
                        <dd v-else-if="row.organization" class="text-gray-900">{{ ORGANIZATION_TEXT[row.organization]() }}</dd>
                        <dd v-else class="text-gray-500">--</dd>
                    </div>
                    <div v-if="row.refunds.length">
                        <dt class="text-xs text-gray-500">{{ t('payments.list.refund') }}</dt>
                        <dd v-for="refund in row.refunds" :key="refund.id">
                            {{ refund.amount
                                ? t('payments.refund.with_amount', { status: refundText(refund.status), amount: formatMoney(refund.amount.minor, refund.amount.currency) })
                                : refundText(refund.status) }}
                            <span v-if="refund.createdAt" class="text-xs text-gray-500">(<time :datetime="refund.createdAt">{{ day(refund.createdAt) }}</time>)</span>
                            <!-- SCRUM-568 (SCRUM-561 M6): a simulated payment's refund moved no money. -->
                            <span v-if="refund.simulated" class="block text-xs text-violet-900">{{ t('payments.simulated.refund_done') }}</span>
                        </dd>
                    </div>
                    <div v-if="row.reference" class="min-w-0">
                        <dt class="text-xs text-gray-500">{{ t('payments.list.reference') }}</dt>
                        <dd class="font-mono text-xs text-gray-700 break-all">{{ row.reference }}</dd>
                    </div>
                </dl>

                <!-- SCRUM-623: the payer's refund request for a payment made for someone else's place. -->
                <div v-if="refundState(row) === 'pending'" class="mt-3 border-t border-gray-100 pt-3 text-sm font-medium text-amber-900">
                    {{ t('payments.list.refund_request.pending') }}
                </div>
                <div v-else-if="refundState(row) === 'can'" class="mt-3 border-t border-gray-100 pt-3">
                    <p v-if="row.refundRequestDeclined" class="mb-2 text-sm text-gray-700">{{ t('payments.list.refund_request.declined') }}</p>
                    <SecondaryButton
                        v-if="refund.rowId !== row.id"
                        type="button"
                        :aria-label="t('payments.list.refund_request.ask_label', { label: row.subjectLabel ?? t('payments.list.unknown_subject'), date: day(row.createdAt) })"
                        @click="openRefund(row)"
                    >{{ t('payments.list.refund_request.ask') }}</SecondaryButton>
                    <form v-else class="space-y-2" @submit.prevent="sendRefund(row)">
                        <InputLabel :for="reasonId" :value="t('payments.list.refund_request.reason_label')" />
                        <p :id="reasonHintId" class="text-xs text-gray-600">{{ t('payments.list.refund_request.reason_hint') }}</p>
                        <p v-if="row.simulated" :id="reasonNoteId" class="text-xs text-violet-900">{{ t('payments.simulated.refund_note') }}</p>
                        <p v-else :id="reasonNoteId" class="text-xs text-gray-600">{{ t('payments.list.refund_request.money_back') }}</p>
                        <TextBox
                            :id="reasonId"
                            ref="reasonBox"
                            v-model="refund.reason"
                            rows="3"
                            maxlength="1000"
                            class="block w-full text-sm"
                            :aria-describedby="[reasonHintId, reasonNoteId, refund.error ? reasonErrorId : null].filter(Boolean).join(' ')"
                            :aria-invalid="refund.error ? 'true' : 'false'"
                        />
                        <InputError :id="reasonErrorId" :message="refund.error" />
                        <div class="flex flex-wrap gap-2">
                            <PrimaryButton type="submit" :busy="refund.sending">{{ t('payments.list.refund_request.submit') }}</PrimaryButton>
                            <SecondaryButton type="button" :disabled="refund.sending" @click="closeRefund">{{ t('payments.list.refund_request.cancel') }}</SecondaryButton>
                        </div>
                    </form>
                </div>

                <div v-if="row.receipt" class="mt-3 border-t border-gray-100 pt-3">
                    <a
                        :href="route('payments.receipt', row.id)"
                        class="inline-flex items-center rounded-md border border-gray-300 bg-white px-3 py-1.5 text-xs font-semibold text-gray-700 shadow-sm hover:bg-gray-50 focus:outline-none focus:ring-2 focus:ring-indigo-500 focus:ring-offset-2"
                        :aria-label="t('payments.receipt.download_label', { label: row.subjectLabel ?? t('payments.list.unknown_subject'), date: day(row.createdAt) })"
                    >{{ t('payments.receipt.download') }}</a>
                </div>
            </Card>
        </ul>

        <Pagination v-if="payments.meta" :meta="payments.meta" @navigate="(url) => url && visit(url)" />
    </div>
</template>
