<script setup>
// SCRUM-599: for a per-session paid group's own counsellors -- each paid session (newest first, a few a page) and, for
// each current member, whether they paid, are covered by an organisation, or haven't paid. The server decides who may
// see it (api.group.therapies.session_payments) and masks a member who chose to be anonymous, as the per-therapy roster.
import { onMounted, ref } from 'vue'
import axios from 'axios'
import Pagination from '@/Components/Pagination.vue'
import { t } from '@/Support/i18n'
import useFormat from '@/Composables/useFormat'
import { standingKey, standingTone } from '@/Support/sessionPaymentRoster'

const props = defineProps({
    groupTherapyId: { type: [Number, String], required: true },
})

const { formatDateTime } = useFormat()

// Literal keys (the i18n check refuses dynamic ones).
const standingText = (member) => ({
    paid: () => t('payments.session_roster.standing.paid'),
    organisation: () => t('payments.session_roster.standing.organisation'),
    pending: () => t('payments.session_roster.standing.pending'),
    failed: () => t('payments.session_roster.standing.failed'),
    unpaid: () => t('payments.session_roster.standing.unpaid'),
    joined_later: () => t('payments.session_roster.standing.joined_later'),
})[standingKey(member)]()

const sessions = ref([])
const meta = ref(null)
const loading = ref(false)
const failed = ref(false)

async function load(url = null) {
    loading.value = true
    failed.value = false
    try {
        const response = await axios.get(url ?? route('api.group.therapies.session_payments', { groupTherapyId: props.groupTherapyId }))
        sessions.value = response.data.data
        meta.value = response.data.meta
    } catch {
        failed.value = true
    } finally {
        loading.value = false
    }
}

onMounted(() => load())
</script>

<template>
    <section class="mt-4 pt-4 border-t border-gray-200" aria-labelledby="group-session-payments-heading">
        <h5 id="group-session-payments-heading" class="text-gray-600 tracking-wide font-semibold">{{ t('payments.session_roster.title') }}</h5>
        <p class="mt-1 text-xs text-gray-500">{{ t('payments.session_roster.intro') }}</p>

        <p v-if="loading && !sessions.length" class="mt-3 text-sm text-gray-500" role="status">{{ t('payments.session_roster.loading') }}</p>
        <p v-else-if="failed" class="mt-3 text-sm text-red-700" role="alert">{{ t('payments.session_roster.load_failed') }}</p>
        <p v-else-if="!sessions.length" class="mt-3 text-sm text-gray-500">{{ t('payments.session_roster.empty') }}</p>

        <ul v-else class="mt-3 space-y-2" :aria-busy="loading">
            <li v-for="session in sessions" :key="session.id" class="rounded-md border border-gray-200 bg-white shadow-sm">
                <details>
                    <summary class="flex flex-wrap items-center justify-between gap-x-3 gap-y-1 cursor-pointer px-3 py-2 min-h-[44px]">
                        <span class="min-w-0">
                            <span class="block text-sm font-medium text-gray-900 break-words">{{ session.name }}</span>
                            <span class="block text-xs text-gray-500">{{ formatDateTime(session.startTime) }}</span>
                        </span>
                        <span class="text-xs font-semibold text-gray-700 whitespace-nowrap">
                            {{ t('payments.session_roster.paid_count', { paid: session.paidCount, total: session.expectedCount }) }}
                        </span>
                    </summary>
                    <p v-if="!session.members.length" class="px-3 pb-3 text-sm text-gray-500">{{ t('payments.session_roster.no_members') }}</p>
                    <ul v-else class="px-3 pb-2">
                        <li
                            v-for="member in session.members"
                            :key="member.id"
                            class="flex flex-wrap items-center justify-between gap-x-3 gap-y-1 py-2 border-t border-gray-100"
                        >
                            <span class="min-w-0 text-sm text-gray-700 break-words">
                                {{ member.fullName }}
                                <span v-if="member.username" class="text-gray-500">@{{ member.username }}</span>
                            </span>
                            <span class="shrink-0 rounded-full border px-2 py-0.5 text-xs font-medium" :class="standingTone(standingKey(member))">
                                {{ standingText(member) }}
                            </span>
                        </li>
                    </ul>
                </details>
            </li>
        </ul>

        <Pagination v-if="meta" :meta="meta" :label="t('payments.session_roster.pages')" @navigate="load" />
    </section>
</template>
