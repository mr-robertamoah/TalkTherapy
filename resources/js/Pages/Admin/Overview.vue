<script setup>
// SCRUM-387 (+ SCRUM-49): the admin area's overview -- what is waiting on the administrators, each
// linking to where it is resolved, and the platform figures (GetPlatformStatsAction): totals now,
// and this week / this month / all time with the previous period alongside. Totals only.
import { Head, Link, usePage } from '@inertiajs/vue3'
import { computed, ref } from 'vue'
import AdminLayout from '@/Layouts/AdminLayout.vue'
import Card from '@/Components/Card.vue'
import useFormat from '@/Composables/useFormat'
import AdminTable from '@/Components/Admin/AdminTable.vue'
import AdminRow from '@/Components/Admin/AdminRow.vue'
import AdminCell from '@/Components/Admin/AdminCell.vue'
import AdminSimulatedSection from '@/Components/Admin/AdminSimulatedSection.vue'

defineOptions({ layout: AdminLayout })

const props = defineProps({
    administrator: { type: Object, default: null },
    toDo: { type: Array, required: true },
    stats: { type: Object, required: true },
})

const periods = [
    { key: 'week', label: 'This week', previous: 'last week' },
    { key: 'month', label: 'This month', previous: 'last month' },
    { key: 'all', label: 'All time', previous: null },
]
const periodKey = ref('week')
const period = computed(() => periods.find((p) => p.key === periodKey.value))
const current = computed(() => props.stats.periods?.[periodKey.value]?.current ?? {})
const previous = computed(() => props.stats.periods?.[periodKey.value]?.previous ?? null)

const totals = computed(() => props.stats.totals ?? {})

const activity = computed(() => [
    { key: 'newUsers', label: 'New users' },
    { key: 'sessionsHeld', label: 'Sessions held' },
    { key: 'sessionsFailedOrAbandoned', label: 'Sessions failed or abandoned' },
    { key: 'videoMinutesApprox', label: 'Video call minutes (approximate)' },
    { key: 'reportsOpened', label: 'Reports opened' },
])

// SCRUM-600: the organisation figures only while organisations are switched on for this server.
const organizationsOn = computed(() => !!usePage().props.features?.organizations)

const moneyRows = [
    { key: 'revenue', label: 'Revenue (successful payments)' },
    { key: 'platformFees', label: 'Platform fees (not reversed)' },
    // SCRUM-546: organisations' revenue shares are theirs, not the platform's -- their own rows, never in the fees.
    { key: 'organizationShares', label: 'Organisation revenue shares (not reversed)', organizations: true },
    { key: 'payoutsPaid', label: 'Counsellor payouts paid' },
    { key: 'organizationPayoutsPaid', label: 'Organisation payouts paid', organizations: true },
    { key: 'refundsPaid', label: 'Refunds paid' },
    { key: 'invoicesSettled', label: 'Organisation invoices settled', organizations: true },
].filter((row) => !row.organizations || usePage().props.features?.organizations)

const currencies = computed(() => {
    const codes = new Set()
    moneyRows.forEach((row) => {
        Object.keys(current.value.money?.[row.key] ?? {}).forEach((code) => codes.add(code))
        Object.keys(previous.value?.money?.[row.key] ?? {}).forEach((code) => codes.add(code))
    })

    return [...codes].sort()
})

// SCRUM-569 (SCRUM-561 M7): what simulated payments would have moved (stats.periods.*.simulatedMoney) -- the same rows
// plus the commission given up, in their own section after the real figures, never added to them. Shown only when the
// period (or the one before it) has any, so a real server never shows it.
const simulatedMoneyRows = [
    ...moneyRows,
    { key: 'commissionWaived', label: 'Commission given up (fee waivers)' },
]

const simulatedCurrencies = computed(() => {
    const codes = new Set()
    simulatedMoneyRows.forEach((row) => {
        Object.keys(current.value.simulatedMoney?.[row.key] ?? {}).forEach((code) => codes.add(code))
        Object.keys(previous.value?.simulatedMoney?.[row.key] ?? {}).forEach((code) => codes.add(code))
    })

    return [...codes].sort()
})

const simulatedMoneyColumns = computed(() => [
    { label: 'Measure', srOnly: true },
    ...simulatedCurrencies.value.map((code) => ({ label: code })),
])

// SCRUM-430: the money table as the shared admin table -- a column per currency.
const moneyColumns = computed(() => [
    { label: 'Measure', srOnly: true },
    ...currencies.value.map((code) => ({ label: code })),
])

// SCRUM-469: the platform fee not taken because a fee waiver was in force -- per currency, with the platform-wide /
// per-counsellor split, and any waived amount stored without its waiver as Unattributed (shown only when there is some).
const waivedCurrencies = computed(() => {
    const codes = new Set([
        ...Object.keys(current.value.commissionWaived?.total ?? {}),
        ...Object.keys(previous.value?.commissionWaived?.total ?? {}),
    ])

    return [...codes].sort()
})

function waived(which, code, stats = current.value) {
    return stats?.commissionWaived?.[which]?.[code] ?? 0
}

function href(item) {
    return route(item.route, item.params ?? {})
}

function waiting(count) {
    return count ? `${count} waiting` : 'nothing waiting'
}

function change(now, before, formatter = (value) => value) {
    if (before === null || before === undefined) return null
    const diff = (now ?? 0) - before
    if (diff === 0) return `same as ${period.value.previous}`

    return `${diff > 0 ? '+' : '-'}${formatter(Math.abs(diff))} vs ${period.value.previous}`
}

// SCRUM-591: the number alone (each column names its currency), grouped like every other amount.
const { formatMoneyAmount } = useFormat()

function money(minorUnits) {
    return formatMoneyAmount(minorUnits ?? 0)
}

function share(value) {
    return value === null || value === undefined ? '--' : `${Math.round(value * 100)}%`
}

const asOf = computed(() => props.stats.asOf ? new Date(props.stats.asOf).toLocaleString() : null)
</script>

<template>
    <Head title="Administration" />

    <div class="my-8 w-full max-w-7xl mx-auto space-y-8 px-4">
        <div>
            <h1 class="text-2xl font-bold text-gray-900">Overview</h1>
            <div class="w-16 h-1 bg-blue-600 mt-2"></div>
            <p class="mt-2 text-sm text-gray-600">
                Welcome {{ $page.props.auth.user?.fullName }}. You are
                {{ administrator?.type === 'SUPER' ? 'a super administrator' : 'an administrator' }}.
            </p>
        </div>

        <section aria-labelledby="todo-heading" class="space-y-3">
            <h2 id="todo-heading" class="text-lg font-medium text-gray-900">Waiting on an administrator</h2>
            <ul class="grid gap-3 sm:grid-cols-2 xl:grid-cols-3">
                <li v-for="item in toDo" :key="item.key">
                    <component
                        :is="item.route ? Link : 'div'"
                        :href="item.route ? href(item) : undefined"
                        class="flex h-full flex-col justify-between gap-2 min-h-[44px] rounded-lg border bg-white p-4 shadow-sm"
                        :class="[
                            item.count ? 'border-amber-200' : 'border-gray-200',
                            item.route ? 'hover:border-gray-400 focus:outline-none focus:ring-2 focus:ring-gray-500' : '',
                        ]"
                    >
                        <span class="text-sm text-gray-700">{{ item.label }}</span>
                        <span
                            class="text-base font-semibold"
                            :class="item.count ? 'text-amber-800' : 'text-gray-500'"
                        >{{ waiting(item.count) }}</span>
                    </component>
                </li>
            </ul>
        </section>

        <section aria-labelledby="stats-heading" class="space-y-4">
            <div class="flex flex-wrap items-end justify-between gap-3">
                <div>
                    <h2 id="stats-heading" class="text-lg font-medium text-gray-900">Platform</h2>
                    <p v-if="asOf" class="text-xs text-gray-500">As of {{ asOf }} (refreshed every 15 minutes)</p>
                </div>
                <div class="flex flex-wrap gap-2" role="group" aria-label="Period">
                    <button
                        v-for="p in periods"
                        :key="p.key"
                        type="button"
                        class="min-h-[44px] px-3 text-sm rounded-md border transition duration-75"
                        :class="periodKey === p.key
                            ? 'bg-gray-800 text-white border-gray-800'
                            : 'bg-white text-gray-700 border-gray-300 hover:bg-gray-50'"
                        :aria-pressed="periodKey === p.key ? 'true' : 'false'"
                        @click="() => periodKey = p.key"
                    >{{ p.label }}</button>
                </div>
            </div>

            <div class="grid gap-4 lg:grid-cols-2">
                <Card>
                    <h3 class="text-sm font-semibold text-gray-900">Right now</h3>
                    <dl class="mt-3 grid grid-cols-2 gap-x-4 gap-y-3 text-sm">
                        <div><dt class="text-gray-500">Users</dt><dd class="font-semibold text-gray-900">{{ totals.users }}</dd></div>
                        <div>
                            <dt class="text-gray-500">Counsellors</dt>
                            <dd class="font-semibold text-gray-900">{{ totals.counsellors }}</dd>
                            <dd class="text-xs text-gray-600">{{ totals.counsellorsVerified }} verified, {{ totals.counsellorsAwaiting }} awaiting</dd>
                        </div>
                        <div v-if="organizationsOn">
                            <dt class="text-gray-500">Organisations</dt>
                            <dd class="font-semibold text-gray-900">{{ totals.organizations }}</dd>
                            <dd class="text-xs text-gray-600">{{ totals.organizationsVerified }} verified</dd>
                        </div>
                        <div>
                            <dt class="text-gray-500">Therapies in session</dt>
                            <dd class="font-semibold text-gray-900">{{ totals.activeTherapies }}</dd>
                            <dd class="text-xs text-gray-600">{{ totals.pendingTherapies }} pending</dd>
                        </div>
                        <div>
                            <dt class="text-gray-500">Group therapies in session</dt>
                            <dd class="font-semibold text-gray-900">{{ totals.activeGroupTherapies }}</dd>
                            <dd class="text-xs text-gray-600">{{ totals.pendingGroupTherapies }} pending</dd>
                        </div>
                        <div><dt class="text-gray-500">Upcoming sessions</dt><dd class="font-semibold text-gray-900">{{ totals.upcomingSessions }}</dd></div>
                        <div><dt class="text-gray-500">Suspensions in force</dt><dd class="font-semibold text-gray-900">{{ totals.activeSuspensions }}</dd></div>
                    </dl>
                </Card>

                <Card>
                    <h3 class="text-sm font-semibold text-gray-900">{{ period.label }}</h3>
                    <dl class="mt-3 grid grid-cols-2 gap-x-4 gap-y-3 text-sm">
                        <div v-for="row in activity" :key="row.key">
                            <dt class="text-gray-500">{{ row.label }}</dt>
                            <dd class="font-semibold text-gray-900">{{ current[row.key] ?? 0 }}</dd>
                            <dd v-if="previous" class="text-xs text-gray-600">{{ change(current[row.key], previous[row.key]) }}</dd>
                        </div>
                        <div>
                            <dt class="text-gray-500">Share of sessions failed or abandoned</dt>
                            <dd class="font-semibold text-gray-900">{{ share(current.failedOrAbandonedShare) }}</dd>
                            <dd v-if="previous" class="text-xs text-gray-600">{{ share(previous.failedOrAbandonedShare) }} {{ period.previous }}</dd>
                        </div>
                    </dl>
                </Card>
            </div>

            <div class="space-y-3">
                <div>
                    <h3 class="text-sm font-semibold text-gray-900">Money, {{ period.label.toLowerCase() }}</h3>
                    <p class="text-xs text-gray-500">Per currency, never added across currencies. Successful, non-reversed amounts only. Real money only: simulated records are counted apart, below.</p>
                </div>

                <AdminTable
                    :columns="moneyColumns"
                    :caption="`Money, ${period.label.toLowerCase()}, per currency`"
                    :empty="currencies.length === 0"
                    empty-text="No money moved in this period."
                >
                    <AdminRow v-for="row in moneyRows" :key="row.key">
                        <!-- The row's name stays a row header (AdminCell is a plain td). -->
                        <th scope="row" class="block col-span-2 md:table-cell py-1.5 md:px-4 md:py-3 align-top font-medium md:font-normal text-gray-900 md:text-gray-700">{{ row.label }}</th>
                        <AdminCell v-for="code in currencies" :key="code" :label="code">
                            <div class="font-semibold text-gray-900">{{ money(current.money?.[row.key]?.[code]) }}</div>
                            <div v-if="previous" class="text-xs text-gray-600">
                                {{ change(current.money?.[row.key]?.[code] ?? 0, previous.money?.[row.key]?.[code] ?? 0, money) }}
                            </div>
                        </AdminCell>
                    </AdminRow>
                </AdminTable>
            </div>

            <Card>
                <h3 class="text-sm font-semibold text-gray-900">Commission given up (fee waivers), {{ period.label.toLowerCase() }}</h3>
                <p class="text-xs text-gray-500">
                    The platform fee not taken during commission-free periods, per currency. Retainer sessions count once
                    billed, before the invoice is paid (unlike the Platform fees row); reversed earnings and failed invoices
                    are left out. Real records only (simulated ones are in the Simulated section).
                </p>
                <p v-if="waivedCurrencies.length === 0" class="mt-3 text-sm text-gray-600">No commission given up in this period.</p>
                <div v-else class="mt-3 grid gap-4 sm:grid-cols-2 xl:grid-cols-3">
                    <div v-for="code in waivedCurrencies" :key="code" class="rounded-md border border-gray-200 p-3">
                        <div class="text-xs font-medium text-gray-500">{{ code }}</div>
                        <div class="text-lg font-medium text-gray-900">{{ money(waived('total', code)) }}</div>
                        <div v-if="previous" class="text-xs text-gray-600">{{ change(waived('total', code), waived('total', code, previous), money) }}</div>
                        <dl class="mt-2 grid grid-cols-2 gap-x-4 gap-y-1 text-sm">
                            <div>
                                <dt class="text-gray-500">Platform-wide</dt>
                                <dd class="font-semibold text-gray-900">{{ money(waived('platformWide', code)) }}</dd>
                            </div>
                            <div>
                                <dt class="text-gray-500">Per-counsellor</dt>
                                <dd class="font-semibold text-gray-900">{{ money(waived('perCounsellor', code)) }}</dd>
                            </div>
                            <div v-if="waived('unattributed', code)">
                                <dt class="text-gray-500">Unattributed</dt>
                                <dd class="font-semibold text-gray-900">{{ money(waived('unattributed', code)) }}</dd>
                            </div>
                        </dl>
                    </div>
                </div>
            </Card>

            <!-- SCRUM-569: simulated records' figures, apart from the real ones. -->
            <AdminSimulatedSection
                v-if="simulatedCurrencies.length"
                id="simulated-money-heading"
                heading="h3"
                :title="`Simulated, ${period.label.toLowerCase()}`"
                intro="What payments made while payments were simulated on this server would have moved. No real money moved: these figures are never part of the real ones above."
            >
                <AdminTable
                    :columns="simulatedMoneyColumns"
                    :caption="`Simulated money, ${period.label.toLowerCase()}, per currency`"
                    :empty="false"
                >
                    <AdminRow v-for="row in simulatedMoneyRows" :key="row.key">
                        <th scope="row" class="block col-span-2 md:table-cell py-1.5 md:px-4 md:py-3 align-top font-medium md:font-normal text-gray-900 md:text-gray-700">{{ row.label }}</th>
                        <AdminCell v-for="code in simulatedCurrencies" :key="code" :label="code">
                            <div class="font-semibold text-gray-900">{{ money(current.simulatedMoney?.[row.key]?.[code]) }}</div>
                            <div v-if="previous" class="text-xs text-gray-600">
                                {{ change(current.simulatedMoney?.[row.key]?.[code] ?? 0, previous.simulatedMoney?.[row.key]?.[code] ?? 0, money) }}
                            </div>
                        </AdminCell>
                    </AdminRow>
                </AdminTable>
            </AdminSimulatedSection>
        </section>
    </div>
</template>
