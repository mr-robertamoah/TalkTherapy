<script setup>
// SCRUM-391: a counsellor's own dashboard (first version) -- what needs them, the next week's
// sessions, their current therapies and groups, their verification, their earnings, and public
// therapies they could help with. Everything comes from GetCounsellorDashboardAction; each block
// shows a few items and links to where the full list lives.
// SCRUM-518: today's sessions first, each with Join (an online one that is due or running) or Open; "Needs your
// action" also lists in-person sessions whose attendance is still to be marked.
import { Head, Link, router, usePage } from '@inertiajs/vue3'
import { computed, onBeforeUnmount, onMounted, ref } from 'vue'
import axios from 'axios'
import PrimaryButton from '@/Components/PrimaryButton.vue'
import SecondaryButton from '@/Components/SecondaryButton.vue'
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue'
import PageSection from '@/Components/PageSection.vue'
import RequestBadge from '@/Components/RequestBadge.vue'
import HelpPushSettings from '@/Components/HelpNow/HelpPushSettings.vue'
import CounsellorVerificationStatusCard from '@/Components/CounsellorVerificationStatusCard.vue'
import CommissionFreeNotice from '@/Components/CommissionFreeNotice.vue'
import SimulatedBadge from '@/Components/SimulatedBadge.vue'
import MiniTherapyComponent from '@/Components/MiniTherapyComponent.vue'
import MiniGroupTherapyComponent from '@/Components/MiniGroupTherapyComponent.vue'
import OpenToOffersSection from '@/Components/OpenToOffers/OpenToOffersSection.vue'
import Alert from '@/Components/Alert.vue'
import useAlert from '@/Composables/useAlert'
import useNow from '@/Composables/useNow'
import { sessionPhase } from '@/Support/sessionStatus'
import { todaySessionAction, todaySessionTarget } from '@/Support/todaySessions'
import useFormat from '@/Composables/useFormat'

const props = defineProps({
    dashboard: { type: Object, required: true },
})

const { alertData, clearAlertData, setAlertData } = useAlert()
const counsellorId = usePage().props.auth.user?.counsellor?.id

// SCRUM-525: the shared formatting (Support/format.js) instead of copies of it.
const { formatDateTime, formatMoneyOrDash: formatMoney, formatTime: formatTimeIn } = useFormat()
const formatWhen = (value) => formatDateTime(value, { weekday: 'short', day: 'numeric', month: 'short', hour: '2-digit', minute: '2-digit' })
const formatTime = (value) => formatTimeIn(value, { hour: '2-digit', minute: '2-digit' })

// SCRUM-518: today's sessions -- Join or Open, from the shared clock (useNow), so the button changes as the time comes.
const clock = useNow()
const todayRows = computed(() => props.dashboard.today.items.map((session) => {
    const action = todaySessionAction(session, clock.value)
    const target = todaySessionTarget(session, action)
    const { phase } = sessionPhase(session, clock.value)

    return { session, action, href: target ? route(...target) : null, phase }
}))
const PHASE_LABELS = { live: 'Live now', ready: 'Ready to start', over: 'Running over', missed: 'Missed' }
// Finished ones say how they ended.
function statusLabel(session, phase) {
    if (PHASE_LABELS[phase]) return PHASE_LABELS[phase]
    return { HELD: 'Held', ABANDONED: 'Abandoned', FAILED: 'Not held' }[session.status] ?? null
}
const joinClass = 'inline-flex min-h-[44px] items-center justify-center rounded-md border border-transparent bg-gray-800 px-4 text-sm font-semibold text-white hover:bg-gray-700 focus:outline-none focus:ring-2 focus:ring-indigo-500 focus:ring-offset-2'
const openClass = 'inline-flex min-h-[44px] items-center justify-center rounded-md border border-gray-300 bg-white px-4 text-sm font-semibold text-gray-700 shadow-sm hover:bg-gray-50 focus:outline-none focus:ring-2 focus:ring-indigo-500 focus:ring-offset-2'

function sessionHref(session) {
    const target = todaySessionTarget(session, 'open')
    return target ? route(...target) : null
}

// An answered request reloads the dashboard (counts change).
function answered() {
    router.reload({ only: ['dashboard'], preserveScroll: true })
}

// SCRUM-33: switching "available for urgent help" on or off.
const availableUntil = ref(props.dashboard.urgentHelp?.availableUntil ?? null)
const savingAvailability = ref(false)
// TT-4.4c: it lapses on its own -- the badge clears when the time passes, not only on a reload.
const now = ref(Date.now())
let availabilityTicker = null
onMounted(() => { availabilityTicker = setInterval(() => { now.value = Date.now() }, 30000) })
onBeforeUnmount(() => clearInterval(availabilityTicker))
const isAvailable = computed(() => !!availableUntil.value && new Date(availableUntil.value).getTime() > now.value)

async function setAvailable(available) {
    savingAvailability.value = true
    await axios.post(route('help.availability'), { available })
        .then((res) => {
            availableUntil.value = res.data.availableUntil
            // SCRUM-33: anyone already waiting rings now.
            if (available) window.dispatchEvent(new Event('help:available'))
            setAlertData({ message: available ? 'You are available for urgent help.' : 'You are no longer available for urgent help.', type: 'success', show: true })
        })
        .catch((err) => setAlertData({ message: err.response?.data?.message ?? 'That could not be changed.', type: 'failed', show: true }))
        .finally(() => { savingAvailability.value = false })
}

const more = 'text-sm font-medium text-blue-700 underline'
</script>

<template>
    <Head title="My dashboard" />

    <AuthenticatedLayout>
        <template #header>
            <div class="flex flex-wrap items-center justify-between gap-2">
                <h2 class="text-xl font-semibold leading-tight text-gray-800">My dashboard</h2>
                <!-- SCRUM-522: profile and pricing, verification, payouts and the account live on the settings page. -->
                <Link :href="route('counsellor.settings', { counsellorId })" :class="more">Settings</Link>
            </div>
        </template>

        <div class="mx-auto w-full max-w-6xl space-y-6 px-4 py-8">
            <div class="grid grid-cols-1 gap-6 lg:grid-cols-2">
                <!-- SCRUM-518: today's sessions, first -->
                <PageSection :level="3" title="Today" class="lg:col-span-2">
                    <template #actions>
                        <Link :href="route('counsellor.calendar')" :class="more">Calendar</Link>
                    </template>
                    <p v-if="!dashboard.today.total" class="mt-3 text-sm text-gray-600">No sessions today.</p>
                    <ul v-else class="mt-3 divide-y divide-gray-100">
                        <li v-for="row in todayRows" :key="row.session.id" class="flex flex-wrap items-center justify-between gap-3 py-3">
                            <div class="min-w-0 flex-1">
                                <div class="text-sm font-semibold text-gray-900">
                                    <time :datetime="row.session.startTime">{{ formatTime(row.session.startTime) }}</time>
                                    &ndash;
                                    <time :datetime="row.session.endTime">{{ formatTime(row.session.endTime) }}</time>
                                </div>
                                <div class="truncate text-sm text-gray-900">{{ row.session.name }}</div>
                                <div class="truncate text-xs text-gray-600">{{ row.session.for?.name }}</div>
                                <div class="mt-1 flex flex-wrap gap-1">
                                    <span v-if="row.session.type === 'IN_PERSON'" class="rounded-full border border-gray-200 bg-gray-50 px-2 py-0.5 text-xs text-gray-700">In person</span>
                                    <span v-if="statusLabel(row.session, row.phase)"
                                        class="rounded-full border px-2 py-0.5 text-xs"
                                        :class="['live', 'over'].includes(row.phase) ? 'border-green-200 bg-green-50 text-green-800' : 'border-gray-200 bg-gray-50 text-gray-700'"
                                    >{{ statusLabel(row.session, row.phase) }}</span>
                                </div>
                            </div>
                            <Link v-if="row.href" :href="row.href" :class="row.action === 'join' ? joinClass : openClass" class="shrink-0" :aria-label="`${row.action === 'join' ? 'Join' : 'Open'} ${row.session.name}`">
                                {{ row.action === 'join' ? 'Join' : 'Open' }}
                            </Link>
                        </li>
                    </ul>
                    <p v-if="dashboard.today.total > dashboard.today.items.length" class="mt-2 text-sm text-gray-600">
                        And {{ dashboard.today.total - dashboard.today.items.length }} more in your calendar.
                    </p>
                </PageSection>

                <!-- Needs your action -->
                <PageSection :level="3" title="Needs your action">
                    <template #actions>
                        <span class="text-sm text-gray-600">{{ dashboard.needsAction.total }} waiting</span>
                    </template>
                    <p v-if="!dashboard.needsAction.total" class="mt-3 text-sm text-gray-600">Nothing is waiting on you.</p>
                    <div v-else class="mt-3 space-y-3">
                        <!-- SCRUM-518: in-person sessions whose attendance is still to be marked (on the therapy page). -->
                        <ul v-if="dashboard.needsAction.attendance.total" class="space-y-2" aria-label="Attendance to mark">
                            <li v-for="session in dashboard.needsAction.attendance.items" :key="`attendance-${session.id}`"
                                class="flex flex-wrap items-center justify-between gap-2 rounded-md border border-amber-200 bg-amber-50 p-3">
                                <div class="min-w-0">
                                    <div class="text-sm font-medium text-gray-900">Mark attendance: {{ session.name }}</div>
                                    <div class="truncate text-xs text-gray-700">{{ session.for?.name }} &middot; {{ formatWhen(session.startTime) }}</div>
                                </div>
                                <Link v-if="sessionHref(session)" :href="sessionHref(session)" :class="openClass" class="shrink-0" :aria-label="`Mark attendance for ${session.name}`">Mark</Link>
                            </li>
                            <li v-if="dashboard.needsAction.attendance.total > dashboard.needsAction.attendance.items.length" class="text-sm text-gray-600">
                                And {{ dashboard.needsAction.attendance.total - dashboard.needsAction.attendance.items.length }} more sessions to mark.
                            </li>
                        </ul>
                        <RequestBadge
                            v-for="request in dashboard.needsAction.items"
                            :key="request.id"
                            :request="request"
                            class="!max-w-none"
                            @on-data="answered"
                            @refused="answered"
                            @alert="(data) => setAlertData(data)"
                        />
                        <p v-if="dashboard.needsAction.requestsTotal > dashboard.needsAction.items.length" class="text-sm text-gray-600">
                            And {{ dashboard.needsAction.requestsTotal - dashboard.needsAction.items.length }} more in your requests.
                        </p>
                    </div>
                </PageSection>

                <!-- Upcoming sessions (after today) -->
                <PageSection :level="3" title="Later this week">
                    <template #actions>
                        <Link :href="route('counsellor.calendar')" :class="more">Calendar</Link>
                    </template>
                    <p v-if="!dashboard.upcomingSessions.total" class="mt-3 text-sm text-gray-600">No more sessions in the next 7 days.</p>
                    <ul v-else class="mt-3 divide-y divide-gray-100">
                        <li v-for="session in dashboard.upcomingSessions.items" :key="session.id" class="flex flex-wrap items-baseline justify-between gap-2 py-2">
                            <div class="min-w-0">
                                <component :is="sessionHref(session) ? Link : 'span'" :href="sessionHref(session)" class="block truncate text-sm font-medium text-gray-900">{{ session.name }}</component>
                                <div class="truncate text-xs text-gray-600">{{ session.for?.name }}</div>
                            </div>
                            <span class="shrink-0 text-xs text-gray-700">{{ formatWhen(session.startTime) }}</span>
                        </li>
                    </ul>
                </PageSection>

                <!-- SCRUM-33: available for urgent help -->
                <PageSection :level="3" title="Urgent help">
                    <template #actions>
                        <span v-if="isAvailable" class="rounded-full border border-green-200 bg-green-50 px-2 py-0.5 text-xs font-medium text-green-800">Available</span>
                    </template>
                    <p class="mt-2 text-sm text-gray-600">
                        While you're available, you're rung when someone taps "I need help now", and the first counsellor to accept chats
                        with them straight away. It switches off on its own after {{ dashboard.urgentHelp.hours }} hours. Urgent help chats are free and unpaid.
                    </p>
                    <p v-if="isAvailable" class="mt-2 text-sm text-gray-800">Available until {{ formatWhen(availableUntil) }}. Keep this app open to be rung.</p>
                    <p v-else-if="!dashboard.urgentHelp.canBeAvailable" class="mt-2 text-sm text-amber-800">You can be available while your verification is current.</p>
                    <!-- Only when there is a button: an empty row would still add its top margin above "Alerts on this device". -->
                    <div v-if="dashboard.urgentHelp.canBeAvailable || isAvailable" class="mt-3 flex flex-wrap gap-2">
                        <PrimaryButton v-if="dashboard.urgentHelp.canBeAvailable" type="button" :disabled="savingAvailability" @click="setAvailable(true)">
                            {{ isAvailable ? `Extend ${dashboard.urgentHelp.hours} hours` : 'Be available now' }}
                        </PrimaryButton>
                        <SecondaryButton v-if="isAvailable" type="button" :disabled="savingAvailability" @click="setAvailable(false)">Stop being available</SecondaryButton>
                    </div>
                    <!-- SCRUM-399: web push on this device, while switched on for the platform. -->
                    <HelpPushSettings />
                </PageSection>

                <!-- Verification -->
                <section aria-label="Verification">
                    <CounsellorVerificationStatusCard
                        :verification="dashboard.verification"
                        @verify="() => router.visit(route('counsellor.settings', { counsellorId, verify: 1 }) + '#verification')"
                    />
                </section>

                <!-- Earnings -->
                <PageSection :level="3" title="Earnings">
                    <template #actions>
                        <Link :href="`${route('counsellor.settings', { counsellorId })}#payouts`" :class="more">Payouts</Link>
                    </template>
                    <dl class="mt-3 grid grid-cols-2 gap-3 text-sm">
                        <div>
                            <dt class="text-gray-600">Available to withdraw</dt>
                            <dd class="font-semibold text-gray-900">
                                {{ dashboard.earnings.availableAmount ? formatMoney(dashboard.earnings.availableAmount, dashboard.earnings.currency) : 'Nothing yet' }}
                                <SimulatedBadge v-if="dashboard.earnings.simulated && dashboard.earnings.availableAmount" class="ml-1" />
                            </dd>
                        </div>
                        <div>
                            <dt class="text-gray-600">Last payout</dt>
                            <dd class="text-gray-900">
                                <template v-if="dashboard.earnings.lastPayout">
                                    {{ formatMoney(dashboard.earnings.lastPayout.amount, dashboard.earnings.lastPayout.currency) }}
                                    <span class="text-xs text-gray-600">({{ dashboard.earnings.lastPayout.status.toLowerCase() }})</span>
                                </template>
                                <template v-else>None yet</template>
                            </dd>
                        </div>
                    </dl>
                    <p v-if="dashboard.earnings.onHold" class="mt-3 text-sm text-amber-800">Payouts are on hold while your counsellor role is suspended.</p>
                    <p v-else-if="!dashboard.earnings.hasPayoutDestination" class="mt-3 text-sm text-gray-600">Add a payout destination in your settings to withdraw.</p>
                    <!-- TT-7.10b/SCRUM-468 -->
                    <CommissionFreeNotice class="mt-3" :notice="dashboard.earnings.commissionFreeNotice" />
                </PageSection>
            </div>

            <!-- Current therapies and groups -->
            <PageSection :level="3" title="Your current therapies and groups">
                <div class="mt-3 grid grid-cols-1 gap-6 md:grid-cols-2">
                    <div v-for="kind in [{ key: 'therapies', label: 'Therapies', route: 'therapies.get', param: 'therapyId' }, { key: 'groups', label: 'Groups', route: 'group.therapies.get', param: 'groupTherapyId' }]" :key="kind.key">
                        <div class="flex items-baseline justify-between gap-2">
                            <h4 class="text-sm font-semibold text-gray-800">{{ kind.label }}</h4>
                            <span class="text-xs text-gray-600">{{ dashboard.current[kind.key].total }} in all</span>
                        </div>
                        <p v-if="!dashboard.current[kind.key].total" class="mt-2 text-sm text-gray-600">None at the moment.</p>
                        <ul v-else class="mt-2 divide-y divide-gray-100">
                            <li v-for="item in dashboard.current[kind.key].items" :key="item.id" class="flex items-center justify-between gap-2 py-2">
                                <span class="min-w-0 truncate text-sm text-gray-900">{{ item.name }}</span>
                                <span v-if="item.viewerAccessPaused" class="shrink-0 rounded-full border border-amber-200 bg-amber-50 px-2 py-0.5 text-xs text-amber-800">Paused</span>
                                <Link :href="route(kind.route, { [kind.param]: item.id })" class="shrink-0 text-sm font-medium text-blue-700 underline">Open</Link>
                            </li>
                        </ul>
                        <Link v-if="dashboard.current[kind.key].total > dashboard.current[kind.key].items.length" :href="route('therapies')" class="mt-2 inline-block text-sm text-blue-700 underline">See all</Link>
                    </div>
                </div>
            </PageSection>

            <!-- Therapies you could help -->
            <PageSection v-if="dashboard.couldHelp" :level="3" title="Therapies you could help">
                <template #actions>
                    <Link :href="route('public.therapies')" :class="more">See all</Link>
                </template>
                <p class="mt-1 text-sm text-gray-600">Public therapies and groups looking for a counsellor, closest to your profile first.</p>
                <p v-if="!dashboard.couldHelp.total" class="mt-3 text-sm text-gray-600">None looking for a counsellor right now.</p>
                <div v-else class="mt-4 grid grid-cols-1 gap-4 sm:grid-cols-2 xl:grid-cols-3">
                    <template v-for="item in dashboard.couldHelp.items" :key="`${item.type}-${item.id}`">
                        <MiniGroupTherapyComponent v-if="item.type === 'group'" :group-therapy="item" />
                        <MiniTherapyComponent v-else :therapy="item" />
                    </template>
                </div>
            </PageSection>

            <!-- SCRUM-501: private therapies open to offers (only while they may take on clients). -->
            <OpenToOffersSection v-if="dashboard.openToOffers" :section="dashboard.openToOffers" />
        </div>

        <Alert :show="alertData.show" :type="alertData.type" :message="alertData.message" :time="alertData.time" @close="clearAlertData" />
    </AuthenticatedLayout>
</template>
