<script setup>
// SCRUM-569 (SCRUM-561 M7): the refund requests page's "waiting for a decision" table, shared by the real requests and
// the Simulated section's, so the two can't drift apart. The page owns the rows (it drops one once answered) and the
// confirm dialogs: Approve and Reject emit the request.
import AdminInvolvedNote from '@/Components/Admin/AdminInvolvedNote.vue'
import AdminTable from '@/Components/Admin/AdminTable.vue'
import AdminRow from '@/Components/Admin/AdminRow.vue'
import AdminCell from '@/Components/Admin/AdminCell.vue'
import AdminActionButton from '@/Components/Admin/AdminActionButton.vue'
import SimulatedBadge from '@/Components/SimulatedBadge.vue'
import { usePage } from '@inertiajs/vue3'
import { formatMoneyOrDash as formatMoney } from '@/Support/format.js'
import { formatUtc } from '@/Support/commissionFree.js'

defineProps({
    rows: { type: Array, required: true },
    caption: { type: String, required: true },
    emptyText: { type: String, required: true },
    // The request being answered, if any (its buttons are off meanwhile).
    respondingId: { type: Number, default: null },
})

defineEmits(['approve', 'reject'])

// SCRUM-568 (SCRUM-561 M6): while payments are simulated on this server (the shared prop), a REAL payment's refund
// can't be approved (RespondToRefundRequestAction refuses it) -- its row says so up front.
const page = usePage()
const realOnHold = (request) => !!page.props.paymentsSimulated && request.transaction && !request.transaction.isSimulated

const columns = [
    { label: 'Client' },
    { label: 'Transaction' },
    { label: 'Reason' },
    { label: 'Requested' },
    { label: 'Actions', srOnly: true },
]

const clientName = (item) => item.from?.fullName ?? item.from?.username ?? '--'
const personName = (person) => person?.fullName ?? person?.username ?? 'someone else'
const formatDate = (value) => formatUtc(value) || '--'
</script>

<template>
    <AdminTable :columns="columns" :caption="caption" :empty="rows.length === 0" :empty-text="emptyText">
        <AdminRow v-for="request in rows" :key="request.id">
            <!-- SCRUM-587: a refund involving the viewer's own care (theirs, a ward's, or a payment for care they're in):
                 only that it exists, and no buttons. -->
            <AdminCell v-if="request.involved" label="Request">
                <AdminInvolvedNote />
            </AdminCell>
            <template v-else>
                <AdminCell label="Client">
                    <span class="font-medium text-gray-900">{{ clientName(request) }}</span>
                    <!-- SCRUM-621 (SCRUM-593): a guardian paid for their ward's place; the refund is the guardian's. -->
                    <p v-if="request.transaction?.paidFor" class="mt-0.5 text-xs text-gray-600">Paid for {{ personName(request.transaction?.paidFor) }}'s place</p>
                </AdminCell>
                <AdminCell label="Transaction">
                    <template v-if="request.transaction">
                        {{ formatMoney(request.transaction.amount, request.transaction.currency) }}
                        <span v-if="request.transaction.subjectName" class="text-gray-500">({{ request.transaction.subjectName }})</span>
                        <div v-if="request.transaction.isSimulated" class="mt-1"><SimulatedBadge /></div>
                        <p v-else-if="realOnHold(request)" class="mt-1 text-xs text-amber-800">
                            A real payment. Payments are simulated on this server, so approve this once real payments are back on.
                        </p>
                    </template>
                    <span v-else class="text-gray-400">--</span>
                </AdminCell>
                <AdminCell label="Reason"><div class="md:max-w-[240px] text-gray-600">{{ request.reason ?? '--' }}</div></AdminCell>
                <AdminCell label="Requested" half>
                    <span class="whitespace-nowrap">{{ formatDate(request.requestedAt) }}</span>
                    <div class="text-xs text-gray-500">{{ request.createdAt }}</div>
                </AdminCell>
                <AdminCell actions>
                    <AdminActionButton
                        tone="primary"
                        :disabled="respondingId === request.id"
                        :aria-label="`Approve the refund for ${clientName(request)}`"
                        @click="() => $emit('approve', request)"
                    >Approve</AdminActionButton>
                    <AdminActionButton
                        tone="danger"
                        :disabled="respondingId === request.id"
                        :aria-label="`Reject the refund for ${clientName(request)}`"
                        @click="() => $emit('reject', request)"
                    >Reject</AdminActionButton>
                </AdminCell>
            </template>
        </AdminRow>
    </AdminTable>
</template>
