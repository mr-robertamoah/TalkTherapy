<script setup>
// SCRUM-569 (SCRUM-561 M7): the refund requests page's failed refunds table, shared by the real list and the Simulated
// section's. Listed only: nothing retries a failed refund.
import AdminInvolvedNote from '@/Components/Admin/AdminInvolvedNote.vue'
import AdminTable from '@/Components/Admin/AdminTable.vue'
import AdminRow from '@/Components/Admin/AdminRow.vue'
import AdminCell from '@/Components/Admin/AdminCell.vue'
import SimulatedBadge from '@/Components/SimulatedBadge.vue'
import { formatMoneyOrDash as formatMoney } from '@/Support/format.js'
import { formatUtc } from '@/Support/commissionFree.js'

defineProps({
    rows: { type: Array, required: true },
    caption: { type: String, required: true },
    emptyText: { type: String, required: true },
})

const columns = [
    { label: 'Client' },
    { label: 'Amount' },
    { label: 'Why it failed' },
    { label: 'Failed' },
    { label: 'Reference' },
]

const clientName = (item) => item.from?.fullName ?? item.from?.username ?? '--'
const personName = (person) => person?.fullName ?? person?.username ?? 'someone else'
const formatDate = (value) => formatUtc(value) || '--'
</script>

<template>
    <AdminTable :columns="columns" :caption="caption" :empty="rows.length === 0" :empty-text="emptyText">
        <AdminRow v-for="refund in rows" :key="refund.id">
            <!-- SCRUM-589: a refund involving the viewer's own care (theirs, a ward's, or a payment for care they're in):
                 only that it exists. -->
            <AdminCell v-if="refund.involved" label="Refund">
                <AdminInvolvedNote />
            </AdminCell>
            <template v-else>
                <AdminCell label="Client">
                    <span class="font-medium text-gray-900">{{ clientName(refund) }}</span>
                    <!-- SCRUM-621 (SCRUM-593): a guardian paid for their ward's place; the refund is the guardian's. -->
                    <p v-if="refund.paidFor" class="mt-0.5 text-xs text-gray-600">Paid for {{ personName(refund.paidFor) }}'s place</p>
                </AdminCell>
                <AdminCell label="Amount" half>
                    {{ formatMoney(refund.amount, refund.currency) }}
                    <div v-if="refund.isSimulated" class="mt-1"><SimulatedBadge /></div>
                </AdminCell>
                <AdminCell label="Why it failed"><div class="md:max-w-[280px] text-gray-600">{{ refund.failureReason ?? '--' }}</div></AdminCell>
                <AdminCell label="Failed" half>{{ formatDate(refund.failedAt) }}</AdminCell>
                <AdminCell label="Reference"><span class="text-gray-500 break-all">{{ refund.reference }}</span></AdminCell>
            </template>
        </AdminRow>
    </AdminTable>
</template>
