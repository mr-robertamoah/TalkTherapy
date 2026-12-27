<script setup>
import AdminFilterBar from '@/Components/Admin/AdminFilterBar.vue'
import AdminTabs from '@/Components/Admin/AdminTabs.vue'
import AdminTable from '@/Components/Admin/AdminTable.vue'
import AdminRow from '@/Components/Admin/AdminRow.vue'
import AdminCell from '@/Components/Admin/AdminCell.vue'
import AdminStatusPill from '@/Components/Admin/AdminStatusPill.vue'
import Alert from '@/Components/Alert.vue';
import ConfirmDialog from '@/Components/ConfirmDialog.vue';
import SecondaryButton from '@/Components/SecondaryButton.vue';
import FormLoader from '@/Components/FormLoader.vue';
import InputError from '@/Components/InputError.vue';
import InputLabel from '@/Components/InputLabel.vue';
import Pagination from '@/Components/Pagination.vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import TextInput from '@/Components/TextInput.vue';
import useAlert from '@/Composables/useAlert';
import useConfirm, { inertiaAsPromise } from '@/Composables/useConfirm';
import useAdminListFilters, { useAdminTabs } from '@/Composables/useAdminListFilters';
import AdminLayout from '@/Layouts/AdminLayout.vue';
import Card from '@/Components/Card.vue';
import SimulatedBadge from '@/Components/SimulatedBadge.vue';
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import { formatUtc, waiverStatusPill } from '@/Support/commissionFree.js';
import { hasListFilters } from '@/Support/adminListFilters.js';
// SCRUM-525: the shared formatting (Support/format.js), English as before -- administration stays English.
import { formatDate, formatMoneyOrDash as formatMoney } from '@/Support/format.js';
import { computed, ref, watch } from 'vue';
import { default as _ } from 'lodash';

// SCRUM-387: the admin area's shell (sidebar inside AuthenticatedLayout), kept across admin pages.
defineOptions({ layout: AdminLayout });

// TT-7.6e/SCRUM-229: a dedicated page rather than another Admin.vue dispatch-table tab -- that
// pattern is already flagged as ad-hoc debt (documentation/implementation_plan.md), and the
// Organization admin dashboard (TT-6.5a) already set the precedent of a fresh page tree instead.

const { alertData, clearAlertData, setAlertData, setFailedAlertData, setSuccessAlertData } = useAlert()

// SCRUM-554: every list is a page of 20 -- { data, links, meta, filters, options } (AdminListFilters::toProp()) -- paged
// and filtered on its own through the URL (AdminFilterBar / each list's goToPage), reloading only its own prop: history_*,
// waivers_*, accounts_*, payable_*, org_payouts_*. Dates are shown in UTC, the days the filters use.
const props = defineProps({
    // SCRUM-554: the active tab (AdminPayoutController::TABS), and the tabs on offer: [{ key, label, props, count? }].
    // Only the active tab's lists are sent; the others are null.
    tab: { type: String, default: 'counsellors' },
    tabs: { type: Array, default: () => [] },
    payoutHistory: { type: Object, default: null },
    // TT-7.10b/SCRUM-468: platform-wide commission-free periods; only a super admin changes them.
    feeWaivers: { type: Object, default: null },
    canManageFeeWaivers: { type: Boolean, default: false },
    feeWaiverReasonMax: { type: Number, default: 500 },
    // SCRUM-544 (P8-4): organisation payout accounts waiting for review, oldest first; null while the organisation
    // revenue share is switched off (the section is hidden).
    organizationPayoutAccounts: { type: Object, default: null },
    organizationPayoutAccountReasonMax: { type: Number, default: 1000 },
    // SCRUM-545 (P8-5): organisations with revenue share to pay out, and organisation payouts -- each null while the
    // organisation revenue share is switched off (the section is hidden).
    payableOrganizations: { type: Object, default: null },
    organizationPayouts: { type: Object, default: null },
})

// SCRUM-554: the tabs. A click shows the tab at once and asks the server for its lists only (and the tabs, for the
// badge); the other lists' pages and filters stay in the URL.
const selectedTab = ref(props.tab)
watch(() => props.tab, (tab) => { selectedTab.value = tab })
const pageTabs = useAdminTabs('counsellors', Object.fromEntries(props.tabs.map((tab) => [tab.key, tab.props])), { always: ['tab', 'tabs'] })
// Picked, and its lists not back from the server yet.
const tabLoading = computed(() => selectedTab.value !== props.tab)

function selectTab(key) {
    selectedTab.value = key
    pageTabs.select(key)
}

// SCRUM-554: each list's pager -- only the link's page number is used, merged into the current URL, and only that list
// reloads (its links may be older than the URL: the other lists reload on their own).
const pagers = Object.fromEntries([
    ['feeWaivers', 'waivers'],
    ['organizationPayoutAccounts', 'accounts'],
    ['payableOrganizations', 'payable'],
    ['organizationPayouts', 'org_payouts'],
    ['payoutHistory', 'history'],
].map(([prop, prefix]) => [prop, useAdminListFilters(prefix, { only: [prop] })]))

// SCRUM-527: the platform fee and the minimum payouts are on their own page now (Admin/PlatformSettings.vue).

// SCRUM-513/538: ending or deleting a commission-free period is confirmed first.
const { dialog: confirmDialog, ask, confirm, cancel } = useConfirm()

// ---- Commission-free periods (TT-7.10b/SCRUM-468) ----

// Times are typed and sent as UTC (the labels say so); the server reads a value with no offset as UTC.
const waiverForm = useForm({ starts_at: '', ends_at: '', reason: '' })
const waiverAction = ref(null)

function createWaiver() {
    waiverForm.post(route('admin.settings.platform-fee-waivers.store'), {
        preserveScroll: true,
        onSuccess: () => {
            waiverForm.reset()
            setSuccessAlertData({ message: 'Commission-free period created.' })
        },
        onError: (errors) => {
            const message = errors.waiver ?? errors.alert
            if (message) setFailedAlertData({ message })
        },
    })
}

// SCRUM-538: ending or deleting a period is confirmed on the shared dialog (it was an inline second click); a refusal
// shows in the dialog, which stays open.
const WAIVER_ACTIONS = {
    end: {
        route: 'admin.settings.platform-fee-waivers.end',
        title: 'End this commission-free period now?',
        message: 'From now on, the platform fee is taken again from what counsellors earn; earnings already recorded keep the fee they had.',
        confirmLabel: 'end period now',
        done: 'Commission-free period ended.',
    },
    delete: {
        route: 'admin.settings.platform-fee-waivers.delete',
        title: 'Delete this commission-free period?',
        message: "The period is removed before it starts, so no earnings will be fee-free under it. You can't undo this.",
        confirmLabel: 'delete period',
        done: 'Commission-free period deleted.',
    },
}

function askWaiverAction(waiver, kind) {
    const action = WAIVER_ACTIONS[kind]

    ask({ title: action.title, message: action.message, confirmLabel: action.confirmLabel }, () => {
        waiverAction.value = waiver.id

        return inertiaAsPromise(router, route(action.route, { waiver: waiver.id }), {
            preserveScroll: true,
            errorKeys: ['waiver', 'alert'],
            onSuccess: () => setSuccessAlertData({ message: action.done }),
            onFinish: () => { waiverAction.value = null },
        })
    })
}

const waiverColumns = [
    { label: 'Starts' },
    { label: 'Ends' },
    { label: 'Status' },
    { label: 'Reason' },
    { label: 'Created by' },
    { label: 'Actions' },
]


// ---- Organisation payout accounts (SCRUM-544 / P8-4) ----

// Review only: approve, or reject with a reason. The account name came from Paystack; it should be the legal name the
// platform VERIFIED (security review: the current one can be edited after verification). The hint compares letters and
// digits only, ignoring case -- the administrator still decides.
const normalisedName = (name) => (name ?? '').toLowerCase().replace(/[^a-z0-9]/g, '')
// 'match' | 'differ' | 'unverified' (no verified legal name on record to compare with).
function nameCheck(account) {
    const verified = normalisedName(account.organization.verifiedLegalName)
    if (!verified) return 'unverified'

    return verified === normalisedName(account.accountName) ? 'match' : 'differ'
}
const pendingAccounts = computed(() => props.organizationPayoutAccounts?.data ?? [])
// Why approve is unavailable, if it is (reject stays available unless the admin can't review at all).
function approveBlockedReason(account) {
    if (!account.canReview) return account.reviewBlockedReason
    if (!account.organization.canTakeRevenueShare) return 'No longer a verified provider -- it can only be rejected.'
    if (!account.submitterIsOwner) return 'Submitted by someone who is no longer an owner -- it can only be rejected.'
    if (account.rosterBlocksApproval) return 'An owner or admin was removed or demoted recently or since it was submitted -- it can only be rejected; an owner must submit it again.'

    return null
}
const accountTypeLabel = (type) => (type === 'MOBILE_MONEY' ? 'Mobile money' : 'Bank account')
const reviewingAccount = ref(null)

const accountColumns = [
    { label: 'Organisation' },
    { label: 'Legal name (verified / now)' },
    { label: 'Account name (Paystack)' },
    { label: 'Account' },
    { label: 'Tax number' },
    { label: 'Submitted' },
    { label: 'Checks' },
    { label: 'Actions' },
]

// SCRUM-553: what to weigh before approving -- the same Paystack account given by another organisation or a counsellor
// (counts only), and owners/admins added, removed or re-roled since the account's last approval or the organisation's
// verification (at least the last 90 days).
const plural = (count, one, many) => `${count} ${count === 1 ? one : many}`
const ROLE_LABELS = { OWNER: 'owner', ADMIN: 'admin' }
const roleLabel = (role) => ROLE_LABELS[role] ?? String(role ?? '').toLowerCase()
function rosterLine(change) {
    const person = change.person ?? 'Someone'
    const what = change.action === 'added'
        ? `${person} added as ${roleLabel(change.toRole)}`
        : change.action === 'removed'
            ? `${person} (${roleLabel(change.fromRole)}) removed`
            : `${person} changed from ${roleLabel(change.fromRole)} to ${roleLabel(change.toRole)}`

    return `${what}${change.by ? ` by ${change.by}` : ''}, ${formatDate(change.at)}`
}
const hasChecks = (account) => account.sharedWith?.organizations || account.sharedWith?.counsellors || account.rosterChanges?.length

function askReviewAccount(account, approve) {
    const organization = account.organization.name
    const options = approve
        ? {
            title: `Approve ${organization}'s payout account?`,
            message: `Paystack's account name "${account.accountName}" should match the verified legal name "${account.organization.verifiedLegalName ?? 'none on record'}". Once approved, payouts can use it after the waiting period. Every owner and admin is told.`,
            confirmLabel: 'approve',
            variant: 'primary',
        }
        : {
            title: `Reject ${organization}'s payout account?`,
            message: 'The owners and admins see your reason, and an owner can add a corrected account.',
            confirmLabel: 'reject',
            reason: 'required',
            reasonLabel: 'Reason (shown to the organisation)',
            reasonMax: props.organizationPayoutAccountReasonMax,
        }

    ask(options, (reason) => {
        reviewingAccount.value = account.id

        return inertiaAsPromise(router, route('admin.organization_payout_accounts.review', { accountId: account.id }), {
            data: { decision: approve ? 'approve' : 'reject', reason, revision: account.revision },
            preserveScroll: true,
            errorKeys: ['alert', 'reason', 'decision', 'revision'],
            onSuccess: () => setSuccessAlertData({ message: approve ? 'Payout account approved.' : 'Payout account rejected.' }),
            onFinish: () => { reviewingAccount.value = null },
        })
    })
}


// ---- Organisation payouts (SCRUM-545 / P8-5) ----

// A payout on an organisation's behalf: the same holds and minimum as an owner's withdrawal (no bypass); the server
// checks it all again. Confirmed first, with the amount.
const payableRows = computed(() => props.payableOrganizations?.data ?? [])
const organizationPayoutRows = computed(() => props.organizationPayouts?.data ?? [])
const startingOrganizationPayout = ref(null)

function organizationPayoutBlockedReason(organization) {
    if (organization.holdMessage) return organization.holdMessage
    if (!(organization.available > 0)) return 'Nothing in the payout account\'s currency to pay out.'
    if (organization.minimum != null && organization.available < organization.minimum) {
        return `Below the minimum payout of ${formatMoney(organization.minimum, organization.currency)}.`
    }

    return null
}

function askStartOrganizationPayout(organization) {
    const amount = formatMoney(organization.available, organization.currency)

    ask({
        title: `Pay out ${amount} to ${organization.name}?`,
        message: "The organisation's whole available balance is sent to its approved payout account, on its behalf. Every owner and admin is told when it is sent, or if it fails.",
        confirmLabel: `pay out ${amount}`,
        variant: 'primary',
    }, () => {
        startingOrganizationPayout.value = organization.id

        return inertiaAsPromise(router, route('admin.organization_payouts.store', { organizationId: organization.id }), {
            preserveScroll: true,
            errorKeys: ['alert'],
            onSuccess: () => setSuccessAlertData({ message: `Payout requested for ${organization.name}.` }),
            onFinish: () => { startingOrganizationPayout.value = null },
        })
    })
}

const payableOrganizationColumns = [
    { label: 'Organisation' },
    { label: 'Available' },
    { label: 'Other currencies' },
    { label: 'Minimum' },
    { label: 'Actions' },
]

const organizationPayoutColumns = [
    { label: 'Organisation' },
    { label: 'Amount' },
    { label: 'Status' },
    { label: 'Initiated by' },
    { label: 'Reference' },
    { label: 'Failure reason' },
    { label: 'Date' },
]


// ---- Trigger payout on a counsellor's behalf ----

const counsellorSearch = ref('')
const counsellorResults = ref([])
const searchingCounsellors = ref(false)
const selectedCounsellor = ref(null)
const counsellorOverview = ref(null)
const loadingOverview = ref(false)
const triggeringPayout = ref(false)

const debouncedSearchCounsellors = _.debounce(() => searchCounsellors(), 500)

watch(counsellorSearch, () => {
    if (!counsellorSearch.value) {
        counsellorResults.value = []
        return
    }
    debouncedSearchCounsellors()
})

async function searchCounsellors() {
    searchingCounsellors.value = true

    await axios.get(route('admin.counsellors', { filterType: 'name', filterValue: counsellorSearch.value }))
        .then((res) => {
            counsellorResults.value = res.data.data
        })
        .catch(() => {
            setFailedAlertData({ message: 'Could not search counsellors right now.' })
        })
        .finally(() => {
            searchingCounsellors.value = false
        })
}

async function selectCounsellor(counsellor) {
    selectedCounsellor.value = counsellor
    counsellorResults.value = []
    counsellorSearch.value = ''
    loadingOverview.value = true

    await axios.get(route('admin.payouts.counsellor-overview', { counsellorId: counsellor.id }))
        .then((res) => {
            counsellorOverview.value = res.data
        })
        .catch(() => {
            setFailedAlertData({ message: "Could not load this counsellor's payout overview." })
            selectedCounsellor.value = null
        })
        .finally(() => {
            loadingOverview.value = false
        })
}

const hasPayoutDestination = computed(() => !!counsellorOverview.value?.payoutAccount)
const belowMinimumPayout = computed(() => {
    const { availableAmount, minimumPayoutAmount } = counsellorOverview.value ?? {}

    return minimumPayoutAmount != null && (availableAmount ?? 0) < minimumPayoutAmount
})
const latestPayoutStatus = computed(() => counsellorOverview.value?.payoutHistory?.[0]?.status)
const canTriggerPayout = computed(() => {
    return !!counsellorOverview.value
        && !counsellorOverview.value.onHold
        && hasPayoutDestination.value
        && (counsellorOverview.value.availableAmount ?? 0) > 0
        && !belowMinimumPayout.value
        && !['PENDING', 'PROCESSING'].includes(latestPayoutStatus.value)
})
const payoutDisabledReason = computed(() => {
    if (!counsellorOverview.value) return ''
    // SCRUM-363
    if (counsellorOverview.value.onHold) return 'Payouts are on hold while this counsellor is suspended.'
    if (!hasPayoutDestination.value) return 'This counsellor has not set up a payout destination yet.'
    if (['PENDING', 'PROCESSING'].includes(latestPayoutStatus.value)) return 'A payout is already in progress for this counsellor.'
    if (belowMinimumPayout.value) {
        return `Available balance does not meet the minimum payout threshold for ${counsellorOverview.value.currency}.`
    }
    if (!(counsellorOverview.value.availableAmount ?? 0) > 0) return 'No earnings are available to withdraw for this counsellor.'

    return ''
})

const payoutForm = useForm({})

function triggerPayoutForSelectedCounsellor() {
    triggeringPayout.value = true

    payoutForm.transform((data) => ({ ...data, counsellorId: selectedCounsellor.value.id })).post(route('payout.trigger'), {
        onSuccess: () => {
            setSuccessAlertData({ message: `Payout requested for ${selectedCounsellor.value.name}.` })
            selectedCounsellor.value = null
            counsellorOverview.value = null
        },
        onError: (errors) => {
            if (errors.alert) setFailedAlertData({ message: errors.alert })
        },
        onFinish: () => {
            triggeringPayout.value = false
        },
    })
}

// ---- Payout audit history ----

// SCRUM-554: paged on this page (history_page), filtered by status, the counsellor's name, the day it was made, and
// searched (SCRUM-390: the counsellor's name or username, or the payout's reference). A payout just triggered shows on
// the page the server sends back.

// SCRUM-430: the history as the shared admin table; a payout's status as a pill.
const historyColumns = [
    { label: 'Counsellor' },
    { label: 'Amount' },
    { label: 'Status' },
    { label: 'Initiated by' },
    { label: 'Reference' },
    { label: 'Failure reason' },
    { label: 'Date' },
]

function statusTone(status) {
    if (status === 'SUCCEEDED') return 'green'
    if (status === 'FAILED') return 'red'

    return 'gray'
}
</script>

<template>
    <Head title="Payouts" />

    <div>
        <div class="my-8 w-full max-w-7xl mx-auto space-y-8 px-4">
            <div>
                <h1 class="text-2xl font-bold text-gray-900">Payouts</h1>
                <div class="w-16 h-1 bg-blue-600 mt-2"></div>
                <p class="mt-2 text-sm text-gray-600">
                    Commission-free periods, organisation payout accounts to review, paying an organisation or a counsellor out on their behalf, and every payout made. The platform
                    fee and the minimum payouts are on
                    <Link :href="route('administrator.platform_settings')" class="text-blue-700 underline underline-offset-2 hover:text-blue-900">Platform settings</Link>.
                </p>
            </div>

            <!-- SCRUM-554: the sections as tabs (?tab=); only the active tab's lists are sent -->
            <AdminTabs :tabs="tabs" :active="selectedTab" label="Payout sections" @change="selectTab">
                <p v-if="tabLoading" class="text-sm text-gray-600" role="status">Loading…</p>
                <div v-if="selectedTab === 'counsellors'" class="space-y-8">
                    <!-- Trigger Payout -->
                    <Card>
                        <h2 class="text-lg font-medium text-gray-900">Trigger a payout</h2>
                        <div class="mt-1 text-sm text-gray-600">
                            Select a counsellor to view their available balance and trigger a payout on their behalf.
                        </div>

                        <div class="mt-4 relative">
                            <InputLabel for="payoutCounsellorSearch" value="Counsellor" />
                            <TextInput
                                id="payoutCounsellorSearch"
                                v-model="counsellorSearch"
                                placeholder="search counsellor by name/username"
                                class="mt-1 w-full"
                            />
                            <div v-if="counsellorResults.length" class="border border-gray-200 rounded mt-1 max-h-60 overflow-y-auto bg-white shadow">
                                <div
                                    v-for="counsellor in counsellorResults"
                                    :key="counsellor.id"
                                    class="p-2 text-sm cursor-pointer hover:bg-gray-100"
                                    @click="() => selectCounsellor(counsellor)"
                                >{{ counsellor.name }} (@{{ counsellor.username }})</div>
                            </div>
                            <div v-if="searchingCounsellors" class="text-xs text-gray-500 mt-1">searching...</div>
                        </div>

                        <div class="relative mt-4" v-if="selectedCounsellor">
                            <FormLoader class="mx-auto" :show="loadingOverview" :text="'loading balance'" />

                            <div v-if="counsellorOverview" class="bg-gray-100 rounded p-4">
                                <div class="font-medium text-gray-800">{{ selectedCounsellor.name }} (@{{ selectedCounsellor.username }})</div>

                                <div class="mt-2 text-sm text-gray-600">
                                    Payout destination:
                                    <span v-if="hasPayoutDestination">
                                        {{ counsellorOverview.payoutAccount.type === 'MOBILE_MONEY' ? 'Mobile Money' : 'Bank Account' }}
                                        · {{ counsellorOverview.payoutAccount.maskedAccountNumber }}
                                    </span>
                                    <span v-else class="text-amber-700">none set up</span>
                                </div>

                                <div class="mt-2 text-lg font-semibold text-gray-900">
                                    {{ formatMoney(counsellorOverview.availableAmount, counsellorOverview.currency) }}
                                    <SimulatedBadge v-if="counsellorOverview.simulated" class="ml-1 align-middle" />
                                </div>

                                <div class="flex justify-between items-center mt-4">
                                    <div class="text-xs text-gray-500 max-w-[60%]" v-if="!canTriggerPayout">{{ payoutDisabledReason }}</div>
                                    <div v-else></div>

                                    <div class="relative">
                                        <FormLoader class="mx-auto" :show="triggeringPayout" :text="'requesting payout'" />
                                        <PrimaryButton
                                            :disabled="!canTriggerPayout"
                                            :busy="triggeringPayout"
                                            @click="triggerPayoutForSelectedCounsellor"
                                        >trigger payout</PrimaryButton>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </Card>

                    <!-- Payout Audit History -->
                    <section v-if="payoutHistory" aria-labelledby="payout-history-heading" class="space-y-4">
                        <div>
                            <h2 id="payout-history-heading" class="text-lg font-medium text-gray-900">Payout history</h2>
                            <div class="mt-1 text-sm text-gray-600">All payouts across every counsellor, newest first.</div>
                        </div>

                        <AdminFilterBar
                            prefix="history"
                            prop="payoutHistory"
                            :list="payoutHistory"
                            dates
                            date-label="Made"
                            search-label="Search by the counsellor's name or username, or the reference"
                            label="Payout history filters"
                        />

                        <div class="space-y-4">
                            <AdminTable :columns="historyColumns" caption="Payout history" :empty="!payoutHistory.data.length" :empty-text="hasListFilters(payoutHistory.filters) ? 'No payouts match these filters.' : 'No payouts yet.'">
                                <AdminRow v-for="payout in payoutHistory.data" :key="payout.id">
                                    <AdminCell label="Counsellor"><span class="font-medium text-gray-900">{{ payout.counsellorName }}</span></AdminCell>
                                    <AdminCell label="Amount" half>{{ formatMoney(payout.amount, payout.currency) }}</AdminCell>
                                    <AdminCell label="Status" half><AdminStatusPill :label="payout.status.toLowerCase()" :tone="statusTone(payout.status)" /></AdminCell>
                                    <AdminCell label="Initiated by" half>{{ payout.initiatedBy }}</AdminCell>
                                    <AdminCell label="Reference"><span class="break-all">{{ payout.reference }}</span></AdminCell>
                                    <AdminCell :label="payout.failureMessage ? 'Failure reason' : ''"><span class="text-red-700">{{ payout.failureMessage }}</span></AdminCell>
                                    <AdminCell label="Date" half><span class="whitespace-nowrap">{{ formatUtc(payout.createdAt) }}</span></AdminCell>
                                </AdminRow>
                            </AdminTable>

                            <Pagination :meta="payoutHistory.meta" label="Payout history pages" @navigate="pagers.payoutHistory.goToPage" />
                        </div>
                    </section>
                </div>

                <div v-else-if="selectedTab === 'organisations'" class="space-y-8">
                    <!-- Organisation payouts (SCRUM-545 / P8-5) -->
                    <Card v-if="payableOrganizations && organizationPayouts" as="section" aria-labelledby="org-payouts-heading">
                        <h2 id="org-payouts-heading" class="text-lg font-medium text-gray-900">Organisation payouts</h2>
                        <div class="mt-1 text-sm text-gray-600">
                            Provider organisations with revenue share waiting to be paid. You can pay one out on its behalf -- the same
                            holds and minimum apply as when an owner withdraws. Only the balance in the payout account's currency can be paid.
                        </div>
                        <AdminFilterBar class="mt-6" prefix="payable" prop="payableOrganizations" :list="payableOrganizations" name-label="Organisation name" label="Filters for organisations to pay out" />

                        <div class="mt-4">
                            <AdminTable :columns="payableOrganizationColumns" caption="Organisations with revenue share to pay out" :empty="!payableRows.length" :empty-text="payableOrganizations.filters.name ? 'No organisation with revenue share waiting matches this name.' : 'No organisation has revenue share waiting.'">
                                <AdminRow v-for="organization in payableRows" :key="organization.id">
                                    <AdminCell label="Organisation">
                                        <span v-if="organization.isDeleted" class="font-medium text-gray-900">{{ organization.name }} <span class="text-xs font-normal text-red-700">(deleted)</span></span>
                                        <Link v-else :href="route('administrator.organizations.show', { organization: organization.id })" class="font-medium text-blue-700 underline underline-offset-2 hover:text-blue-900">{{ organization.name }}</Link>
                                    </AdminCell>
                                    <AdminCell label="Available" half>{{ organization.currency ? formatMoney(organization.available, organization.currency) : 'no payout account' }}</AdminCell>
                                    <AdminCell label="Other currencies" half>
                                        <span v-if="!organization.otherBalances.length">--</span>
                                        <div v-for="balance in organization.otherBalances" :key="balance.currency">{{ formatMoney(balance.amount, balance.currency) }}</div>
                                    </AdminCell>
                                    <AdminCell label="Minimum" half>{{ organization.minimum != null ? formatMoney(organization.minimum, organization.currency) : '--' }}</AdminCell>
                                    <AdminCell actions>
                                        <PrimaryButton :disabled="startingOrganizationPayout === organization.id || !organization.canStart" @click="askStartOrganizationPayout(organization)">pay out</PrimaryButton>
                                        <p v-if="organizationPayoutBlockedReason(organization)" class="w-full text-xs text-gray-600 md:max-w-[14rem] md:ml-auto">{{ organizationPayoutBlockedReason(organization) }}</p>
                                    </AdminCell>
                                </AdminRow>
                            </AdminTable>
                            <Pagination :meta="payableOrganizations.meta" label="Organisations to pay out pages" @navigate="pagers.payableOrganizations.goToPage" />
                        </div>

                        <h3 class="mt-8 text-base font-medium text-gray-900">Organisation payout history</h3>
                        <p class="mt-1 text-sm text-gray-600">Every organisation payout, newest first.</p>
                        <AdminFilterBar
                            class="mt-4"
                            prefix="org_payouts"
                            prop="organizationPayouts"
                            :list="organizationPayouts"
                            name-label="Organisation name"
                            dates
                            date-label="Made"
                            label="Organisation payout filters"
                        />
                        <div class="mt-4">
                            <AdminTable :columns="organizationPayoutColumns" caption="Organisation payout history" :empty="!organizationPayoutRows.length" :empty-text="hasListFilters(organizationPayouts.filters) ? 'No organisation payouts match these filters.' : 'No organisation payouts yet.'">
                                <AdminRow v-for="payout in organizationPayoutRows" :key="payout.id">
                                    <AdminCell label="Organisation">
                                        <span class="font-medium text-gray-900">{{ payout.organization.name }}</span>
                                        <span v-if="payout.organization.isDeleted" class="text-xs text-red-700"> (deleted)</span>
                                    </AdminCell>
                                    <AdminCell label="Amount" half>{{ formatMoney(payout.amount, payout.currency) }}</AdminCell>
                                    <AdminCell label="Status" half><AdminStatusPill :label="payout.status.toLowerCase()" :tone="statusTone(payout.status)" /></AdminCell>
                                    <AdminCell label="Initiated by" half>{{ payout.initiatedBy ?? '--' }}</AdminCell>
                                    <AdminCell label="Reference"><span class="break-all">{{ payout.reference }}</span></AdminCell>
                                    <AdminCell :label="payout.failureReason ? 'Failure reason' : ''"><span class="text-red-700">{{ payout.failureReason }}</span></AdminCell>
                                    <AdminCell label="Date" half><span class="whitespace-nowrap">{{ formatUtc(payout.createdAt) }}</span></AdminCell>
                                </AdminRow>
                            </AdminTable>
                            <Pagination :meta="organizationPayouts.meta" label="Organisation payout pages" @navigate="pagers.organizationPayouts.goToPage" />
                        </div>
                    </Card>
                </div>

                <div v-else-if="selectedTab === 'accounts'" class="space-y-8">
                    <!-- Organisation payout accounts waiting for review (SCRUM-544 / P8-4) -->
                    <Card v-if="organizationPayoutAccounts" as="section" aria-labelledby="org-payout-accounts-heading">
                        <h2 id="org-payout-accounts-heading" class="text-lg font-medium text-gray-900">Organisation payout accounts</h2>
                        <div class="mt-1 text-sm text-gray-600">
                            New and changed payout accounts of provider organisations, oldest first. Check that the account name
                            Paystack returned matches the legal name the platform verified, then approve, or reject with a reason. You can't
                            review an organisation you help run, and nobody here can edit an account. Checks flags an account also given by
                            another organisation or a counsellor, and owners or admins added, removed or changed since the account was last approved
                            or the organisation verified (at least the last 90 days).
                        </div>

                        <div class="mt-6">
                            <AdminTable :columns="accountColumns" caption="Organisation payout accounts waiting for review" :empty="!pendingAccounts.length" empty-text="No payout accounts are waiting for review.">
                                <AdminRow v-for="account in pendingAccounts" :key="account.id">
                                    <AdminCell label="Organisation">
                                        <span v-if="account.organization.isDeleted" class="font-medium text-gray-900">{{ account.organization.name }} <span class="text-xs font-normal text-red-700">(deleted)</span></span>
                                        <Link v-else :href="route('administrator.organizations.show', { organization: account.organization.id })" class="font-medium text-blue-700 underline underline-offset-2 hover:text-blue-900">{{ account.organization.name }}</Link>
                                        <div v-if="account.organization.registrationNumber" class="text-xs text-gray-500">{{ account.organization.registrationNumber }}</div>
                                        <div v-if="account.isChange" class="mt-1"><AdminStatusPill label="changed" tone="amber" /></div>
                                    </AdminCell>
                                    <AdminCell label="Legal name (verified / now)">
                                        <span class="break-words font-medium text-gray-900">{{ account.organization.verifiedLegalName ?? 'no verified legal name on record' }}</span>
                                        <div class="break-words text-xs text-gray-500">now: {{ account.organization.legalName ?? 'not set' }}</div>
                                        <div v-if="account.organization.legalNameChangedSinceVerification" class="mt-1"><AdminStatusPill label="changed since verification" tone="red" /></div>
                                    </AdminCell>
                                    <AdminCell label="Account name (Paystack)">
                                        <span class="break-words font-medium text-gray-900">{{ account.accountName }}</span>
                                        <div class="mt-1">
                                            <AdminStatusPill v-if="nameCheck(account) === 'match'" label="matches verified name" tone="green" />
                                            <AdminStatusPill v-else-if="nameCheck(account) === 'differ'" label="differs from verified name" tone="red" />
                                            <AdminStatusPill v-else label="nothing verified to compare" tone="amber" />
                                        </div>
                                    </AdminCell>
                                    <AdminCell label="Account">
                                        {{ accountTypeLabel(account.type) }} · {{ account.maskedAccountNumber }}
                                        <div class="text-xs text-gray-500">{{ account.bankName || '--' }} ({{ account.currency }})</div>
                                    </AdminCell>
                                    <AdminCell label="Tax number" half><span class="break-all">{{ account.maskedTaxIdentificationNumber ?? '--' }}</span></AdminCell>
                                    <AdminCell label="Submitted" half>
                                        <span class="whitespace-nowrap">{{ formatDate(account.submittedAt) }}</span>
                                        <div v-if="account.submittedBy" class="text-xs text-gray-500">by {{ account.submittedBy }}</div>
                                        <div v-if="!account.submitterIsOwner" class="text-xs text-red-700">no longer an owner</div>
                                    </AdminCell>
                                    <AdminCell label="Checks">
                                        <div v-if="hasChecks(account)" class="space-y-1.5 md:max-w-[16rem]">
                                            <div v-if="account.sharedWith?.organizations || account.sharedWith?.counsellors" class="flex flex-wrap gap-1">
                                                <AdminStatusPill v-if="account.sharedWith?.organizations" :label="`also used by ${plural(account.sharedWith.organizations, 'other organisation', 'other organisations')}`" tone="red" />
                                                <AdminStatusPill v-if="account.sharedWith?.counsellors" :label="`also used by ${plural(account.sharedWith.counsellors, 'counsellor', 'counsellors')}`" tone="red" />
                                            </div>
                                            <div v-if="account.rosterChanges?.length">
                                                <div class="text-xs font-medium text-gray-700">Owner and admin changes since {{ formatDate(account.rosterSince) }}</div>
                                                <ul class="mt-0.5 space-y-0.5 text-xs">
                                                    <li v-for="(change, index) in account.rosterChanges" :key="index" class="break-words" :class="change.startsCooldown ? 'text-red-700' : 'text-gray-600'">{{ rosterLine(change) }}</li>
                                                </ul>
                                            </div>
                                        </div>
                                        <span v-else class="text-xs text-gray-500">nothing to flag</span>
                                    </AdminCell>
                                    <AdminCell actions>
                                        <PrimaryButton :disabled="reviewingAccount === account.id || !account.canApprove" @click="askReviewAccount(account, true)">approve</PrimaryButton>
                                        <SecondaryButton :disabled="reviewingAccount === account.id || !account.canReview" @click="askReviewAccount(account, false)">reject</SecondaryButton>
                                        <p v-if="approveBlockedReason(account)" class="w-full text-xs text-gray-600 md:max-w-[14rem] md:ml-auto">{{ approveBlockedReason(account) }}</p>
                                    </AdminCell>
                                </AdminRow>
                            </AdminTable>
                            <Pagination :meta="organizationPayoutAccounts.meta" label="Organisation payout account pages" @navigate="pagers.organizationPayoutAccounts.goToPage" />
                        </div>
                    </Card>
                </div>

                <div v-else-if="selectedTab === 'waivers'" class="space-y-8">
                    <!-- Commission-free periods (TT-7.10b/SCRUM-468) -->
                    <Card v-if="feeWaivers" as="section" aria-labelledby="fee-waivers-heading">
                        <h2 id="fee-waivers-heading" class="text-lg font-medium text-gray-900">Commission-free periods</h2>
                        <div class="mt-1 text-sm text-gray-600">
                            No platform fee is taken on payments made during a period, across the whole platform. Counsellors and
                            organisations see the dates (never the reason) while one is running or starts within 30 days.
                            <template v-if="!canManageFeeWaivers"> Only a super administrator can add, end or delete one.</template>
                        </div>

                        <form v-if="canManageFeeWaivers" class="mt-6 grid gap-4 sm:grid-cols-2" @submit.prevent="createWaiver">
                            <div>
                                <InputLabel for="waiverStartsAt" value="Starts (UTC/GMT)" />
                                <TextInput id="waiverStartsAt" type="datetime-local" class="mt-1 block w-full" v-model="waiverForm.starts_at" required />
                                <InputError class="mt-2" :message="waiverForm.errors.starts_at" />
                            </div>
                            <div>
                                <InputLabel for="waiverEndsAt" value="Ends (UTC/GMT)" />
                                <TextInput id="waiverEndsAt" type="datetime-local" class="mt-1 block w-full" v-model="waiverForm.ends_at" required />
                                <InputError class="mt-2" :message="waiverForm.errors.ends_at" />
                            </div>
                            <div class="sm:col-span-2">
                                <InputLabel for="waiverReason" value="Reason (administrators only)" />
                                <textarea
                                    id="waiverReason"
                                    v-model="waiverForm.reason"
                                    rows="2"
                                    :maxlength="feeWaiverReasonMax"
                                    required
                                    class="mt-1 block w-full border-gray-300 focus:border-indigo-500 focus:ring-indigo-500 rounded-md shadow-sm text-sm"
                                ></textarea>
                                <InputError class="mt-2" :message="waiverForm.errors.reason" />
                            </div>
                            <div class="sm:col-span-2 flex items-center justify-between gap-4">
                                <p class="text-xs text-gray-500">A period runs from its start up to (not including) its end. It can't start in the past or overlap another.</p>
                                <PrimaryButton :busy="waiverForm.processing">add period</PrimaryButton>
                            </div>
                        </form>

                        <AdminFilterBar class="mt-6" prefix="waivers" prop="feeWaivers" :list="feeWaivers" label="Commission-free period filters" />

                        <div class="mt-4">
                            <AdminTable :columns="waiverColumns" caption="Commission-free periods" :empty="!feeWaivers.data.length" :empty-text="feeWaivers.filters.status ? 'No commission-free periods with this status.' : 'No commission-free periods yet.'">
                                <AdminRow v-for="waiver in feeWaivers.data" :key="waiver.id">
                                    <AdminCell label="Starts" half><span class="whitespace-nowrap">{{ formatUtc(waiver.startsAt) }}</span></AdminCell>
                                    <AdminCell label="Ends" half><span class="whitespace-nowrap">{{ waiver.endsAt ? formatUtc(waiver.endsAt) : 'no end set' }}</span></AdminCell>
                                    <AdminCell label="Status" half>
                                        <AdminStatusPill :label="waiverStatusPill(waiver.status).label" :tone="waiverStatusPill(waiver.status).tone" />
                                        <div v-if="waiver.endedBy" class="mt-1 text-xs text-gray-500">ended by {{ waiver.endedBy }}</div>
                                    </AdminCell>
                                    <AdminCell label="Reason"><span class="whitespace-pre-line break-words">{{ waiver.reason }}</span></AdminCell>
                                    <AdminCell label="Created by" half>{{ waiver.createdBy ?? '--' }}</AdminCell>
                                    <AdminCell actions>
                                        <SecondaryButton v-if="waiver.canEnd" :disabled="waiverAction === waiver.id" @click="askWaiverAction(waiver, 'end')">end now</SecondaryButton>
                                        <SecondaryButton v-if="waiver.canDelete" :disabled="waiverAction === waiver.id" @click="askWaiverAction(waiver, 'delete')">delete</SecondaryButton>
                                    </AdminCell>
                                </AdminRow>
                            </AdminTable>
                            <Pagination :meta="feeWaivers.meta" label="Commission-free period pages" @navigate="pagers.feeWaivers.goToPage" />
                        </div>
                    </Card>
                </div>
            </AdminTabs>
        </div>

        <ConfirmDialog v-bind="confirmDialog" @confirm="confirm" @cancel="cancel" />

        <Alert
            :show="alertData.show"
            :type="alertData.type"
            :message="alertData.message"
            :time="alertData.time"
            @close="clearAlertData"
        />
    </div>
</template>
