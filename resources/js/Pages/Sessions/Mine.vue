<script setup>
// SCRUM-524: "My sessions" -- a client's upcoming sessions across all their therapies and groups (MySessionsController),
// by day. Read-only: each row opens its therapy or group page, or joins its chat once an online session is due (the
// counsellor dashboard's Today rule, Support/todaySessions.js). Nothing about the people in a session is shown.
import { computed } from 'vue'
import { Head, Link } from '@inertiajs/vue3'
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue'
import Card from '@/Components/Card.vue'
import PageSection from '@/Components/PageSection.vue'
import useNow from '@/Composables/useNow'
import useFormat from '@/Composables/useFormat'
import { groupSessionsByDay } from '@/Support/mySessions'
import { t } from '@/Support/i18n'

const props = defineProps({
    sessions: { type: Object, required: true },
})

const clock = useNow()
const { formatDate, formatDateTime } = useFormat()

const days = computed(() => groupSessionsByDay(props.sessions.items, clock.value).map((day) => ({
    ...day,
    rows: day.rows.map((row) => ({ ...row, href: row.target ? route(...row.target) : null })),
})))

function dayTitle(day) {
    if (day.kind === 'today') return t('my_sessions.day.today')
    if (day.kind === 'tomorrow') return t('my_sessions.day.tomorrow')
    return formatDate(day.rows[0].session.startTime, { weekday: 'long', day: 'numeric', month: 'long' })
}

const time = (value) => formatDateTime(value, { hour: '2-digit', minute: '2-digit' })

function phaseLabel(phase) {
    if (phase === 'live') return t('my_sessions.phase.live')
    if (phase === 'ready') return t('my_sessions.phase.ready')
    if (phase === 'over') return t('my_sessions.phase.over')
    return null
}

const joinClass = 'inline-flex min-h-[44px] items-center justify-center rounded-md border border-transparent bg-gray-800 px-4 text-sm font-semibold text-white hover:bg-gray-700 focus:outline-none focus:ring-2 focus:ring-indigo-500 focus:ring-offset-2'
const openClass = 'inline-flex min-h-[44px] items-center justify-center rounded-md border border-gray-300 bg-white px-4 text-sm font-semibold text-gray-700 shadow-sm hover:bg-gray-50 focus:outline-none focus:ring-2 focus:ring-indigo-500 focus:ring-offset-2'
</script>

<template>
    <Head :title="t('my_sessions.title')" />

    <AuthenticatedLayout>
        <template #header>
            <h2 class="font-semibold text-xl text-gray-800 leading-tight">{{ t('my_sessions.title') }}</h2>
        </template>

        <div class="py-6 sm:py-10">
            <div class="mx-auto w-full max-w-3xl px-4 space-y-4">
                <p class="text-sm text-gray-700">{{ t('my_sessions.intro') }}</p>

                <Card v-if="!sessions.total">
                    <p class="text-sm text-gray-600">{{ t('my_sessions.empty') }}</p>
                    <!-- SCRUM-525: an empty list says where sessions come from. -->
                    <Link :href="route('therapies')" class="mt-3 inline-block text-sm font-medium text-blue-700 underline hover:text-blue-900">{{ t('therapies.go_to_yours') }}</Link>
                </Card>

                <PageSection v-for="day in days" :key="day.key" :level="3" :title="dayTitle(day)">
                    <ul class="-my-3 divide-y divide-gray-100">
                        <li v-for="row in day.rows" :key="row.session.id" class="flex flex-wrap items-center justify-between gap-3 py-3">
                            <div class="min-w-0 flex-1">
                                <time :datetime="row.session.startTime" class="block text-sm font-semibold text-gray-900">
                                    {{ t('my_sessions.time_range', { start: time(row.session.startTime), end: time(row.session.endTime) }) }}
                                </time>
                                <div class="text-sm text-gray-900 [overflow-wrap:anywhere]">{{ row.session.name }}</div>
                                <div class="text-xs text-gray-600 [overflow-wrap:anywhere]">
                                    {{ row.session.forType === 'group' ? t('my_sessions.kind.group') : t('my_sessions.kind.individual') }}:
                                    {{ row.session.for?.name }}
                                </div>
                                <div v-if="row.session.type === 'IN_PERSON' || phaseLabel(row.phase)" class="mt-1 flex flex-wrap gap-1">
                                    <span v-if="row.session.type === 'IN_PERSON'" class="rounded-full border border-gray-200 bg-gray-50 px-2 py-0.5 text-xs text-gray-700">{{ t('my_sessions.in_person') }}</span>
                                    <span v-if="phaseLabel(row.phase)"
                                        class="rounded-full border px-2 py-0.5 text-xs"
                                        :class="['live', 'over'].includes(row.phase) ? 'border-green-200 bg-green-50 text-green-800' : 'border-gray-200 bg-gray-50 text-gray-700'"
                                    >{{ phaseLabel(row.phase) }}</span>
                                </div>
                            </div>
                            <Link
                                v-if="row.href"
                                :href="row.href"
                                :class="row.action === 'join' ? joinClass : openClass"
                                class="shrink-0"
                                :aria-label="row.action === 'join' ? t('my_sessions.join_label', { name: row.session.name }) : t('my_sessions.open_label', { name: row.session.name })"
                            >
                                {{ row.action === 'join' ? t('my_sessions.join') : t('my_sessions.open') }}
                            </Link>
                        </li>
                    </ul>
                </PageSection>

                <p v-if="sessions.total > sessions.items.length" class="text-sm text-gray-600">
                    {{ t('my_sessions.more', { shown: sessions.items.length, total: sessions.total }) }}
                </p>
            </div>
        </div>
    </AuthenticatedLayout>
</template>
