<script setup>
// SCRUM-569 (SCRUM-561 M7): the admin payouts page's "Organisations to pay out" -- filter bar, table and pager -- shared
// by the real balances (Organisation payouts tab, prefix `payable`) and the simulated ones (Simulated tab, prefix
// `sim_payable`). Pay out is offered only where the server says the row can be paid now (`canStart`): a row in the list
// that isn't the kind the switch pays carries `payOutMessage` instead (OrganizationPayoutService). The page confirms
// and posts (`pay-out` event, with the row).
import AdminFilterBar from '@/Components/Admin/AdminFilterBar.vue'
import AdminTable from '@/Components/Admin/AdminTable.vue'
import AdminRow from '@/Components/Admin/AdminRow.vue'
import AdminCell from '@/Components/Admin/AdminCell.vue'
import Pagination from '@/Components/Pagination.vue'
import PrimaryButton from '@/Components/PrimaryButton.vue'
import SimulatedBadge from '@/Components/SimulatedBadge.vue'
import useAdminListFilters from '@/Composables/useAdminListFilters'
import { Link } from '@inertiajs/vue3'
import { formatMoneyOrDash as formatMoney } from '@/Support/format.js'
import { organizationPayoutBlockedReason } from '@/Support/adminPayouts.js'

const props = defineProps({
    list: { type: Object, required: true },
    prop: { type: String, required: true },
    prefix: { type: String, required: true },
    caption: { type: String, default: 'Organisations with revenue share to pay out' },
    simulated: { type: Boolean, default: false },
    // The organisation whose payout is being started, if any (its button is off meanwhile).
    starting: { type: Number, default: null },
})

defineEmits(['pay-out'])

const pager = useAdminListFilters(props.prefix, { only: [props.prop] })

const columns = [
    { label: 'Organisation' },
    { label: 'Available' },
    { label: 'Other currencies' },
    { label: 'Minimum' },
    { label: 'Actions' },
]

const blockedReason = (organization) => organizationPayoutBlockedReason(organization, formatMoney)
</script>

<template>
    <div class="space-y-4">
        <AdminFilterBar :prefix="prefix" :prop="prop" :list="list" name-label="Organisation name" :label="`${caption} filters`" />

        <AdminTable :columns="columns" :caption="caption" :empty="!list.data.length" :empty-text="list.filters.name ? 'No organisation with revenue share waiting matches this name.' : (simulated ? 'No organisation has a simulated balance waiting.' : 'No organisation has revenue share waiting.')">
            <AdminRow v-for="organization in list.data" :key="organization.id">
                <AdminCell label="Organisation">
                    <span v-if="organization.isDeleted" class="font-medium text-gray-900">{{ organization.name }} <span class="text-xs font-normal text-red-700">(deleted)</span></span>
                    <Link v-else :href="route('administrator.organizations.show', { organization: organization.id })" class="font-medium text-blue-700 underline underline-offset-2 hover:text-blue-900">{{ organization.name }}</Link>
                </AdminCell>
                <AdminCell label="Available" half>
                    {{ organization.currency ? formatMoney(organization.available, organization.currency) : 'no payout account' }}
                    <div v-if="simulated" class="mt-1"><SimulatedBadge /></div>
                </AdminCell>
                <AdminCell label="Other currencies" half>
                    <span v-if="!organization.otherBalances.length">--</span>
                    <div v-for="balance in organization.otherBalances" :key="balance.currency">{{ formatMoney(balance.amount, balance.currency) }}</div>
                </AdminCell>
                <AdminCell label="Minimum" half>{{ organization.minimum != null ? formatMoney(organization.minimum, organization.currency) : '--' }}</AdminCell>
                <AdminCell actions>
                    <PrimaryButton :disabled="starting === organization.id || !organization.canStart" @click="$emit('pay-out', organization)">{{ simulated ? 'simulated pay out' : 'pay out' }}</PrimaryButton>
                    <p v-if="blockedReason(organization)" class="w-full text-xs text-gray-600 md:max-w-[14rem] md:ml-auto">{{ blockedReason(organization) }}</p>
                </AdminCell>
            </AdminRow>
        </AdminTable>
        <Pagination :meta="list.meta" :label="`${caption} pages`" @navigate="pager.goToPage" />
    </div>
</template>
