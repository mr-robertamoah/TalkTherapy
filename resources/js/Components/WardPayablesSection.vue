<script setup>
// SCRUM-622 (SCRUM-593 M4): the Guardian Hub's "Pay for <ward>" section -- what the ward's guardian can pay for on their
// behalf (guardian.wards.payables: GetWardPayablesAction, WardPayableResource), each as a minimal card: what it is, its
// price, how it is paid, and for a session its date and whether it is online or in person (a group's own name as the
// title -- SCRUM-623, the user's decision). Nothing about members,
// counsellors beyond the label, or what is said -- the product owner's decision, so a members-only group the guardian
// can't open is paid for here too. Pay goes through the usual checkout (usePayment.initiate with `wardId`); the callback
// brings the guardian back to the hub, whose page shows how it went.
import { computed, onMounted, reactive, ref } from 'vue'
import axios from 'axios'
import SecondaryButton from '@/Components/SecondaryButton.vue'
import PrimaryButton from '@/Components/PrimaryButton.vue'
import usePayment from '@/Composables/usePayment'
import useFormat from '@/Composables/useFormat'
import { refusalIsLasting, wardPayableViews } from '@/Support/wardPayables.js'
import { t } from '@/Support/i18n'

const props = defineProps({
    // { id, firstName }
    ward: { type: Object, required: true },
})

const { initiate } = usePayment(ref(null))
const { formatMoney, formatDateTime } = useFormat()

const state = reactive({ items: [], loading: false, failed: false })
// The card whose payment is starting (one at a time), and each card's refusal from the server.
const payingKey = ref(null)
const errors = reactive({})

async function load() {
    if (state.loading) return
    state.loading = true
    state.failed = false
    try {
        const res = await axios.get(route('guardian.wards.payables', { ward: props.ward.id }))
        state.items = wardPayableViews(res.data?.data)
    } catch {
        state.failed = true
    } finally {
        state.loading = false
    }
}

async function pay(item) {
    if (payingKey.value) return
    payingKey.value = item.key
    delete errors[item.key]
    try {
        // Leaves for the checkout on success; the page is left behind, so nothing to reset.
        await initiate(item.route, item.id, { wardId: props.ward.id })
    } catch (error) {
        errors[item.key] = error?.message || t('guardian.pay.failed')
        payingKey.value = null
        // A refusal that won't pass on its own (already paid, covered, no longer theirs...): the list is reloaded so a
        // stale card drops; its message stays (under the section if the card has gone).
        if (refusalIsLasting(error?.status)) load()
    }
}

// The refusals that aren't shown under a card any more because the card went when the list was reloaded.
const orphanErrors = computed(() => Object.entries(errors)
    .filter(([key]) => !state.items.some((item) => item.key === key))
    .map(([key, message]) => ({ key, message })))

onMounted(load)
</script>

<template>
    <div>
        <p class="text-sm text-gray-700">{{ t('guardian.pay.intro', { name: ward.firstName }) }}</p>

        <p v-for="refusal in orphanErrors" :key="refusal.key" class="mt-3 text-sm text-red-700" role="alert">{{ refusal.message }}</p>

        <p v-if="state.loading && !state.items.length" class="mt-3 text-sm text-gray-600" role="status">{{ t('guardian.pay.loading') }}</p>
        <div v-else-if="state.failed" class="mt-3 flex flex-wrap items-center gap-2 text-sm text-gray-700" role="alert">
            <span>{{ t('guardian.pay.load_failed') }}</span>
            <SecondaryButton type="button" @click="load">{{ t('guardian.pay.try_again') }}</SecondaryButton>
        </div>
        <p v-else-if="!state.items.length" class="mt-3 text-sm text-gray-600">{{ t('guardian.pay.empty') }}</p>

        <ul v-else class="mt-3 space-y-3">
            <li
                v-for="item in state.items"
                :key="item.key"
                class="rounded-lg border border-gray-200 bg-white p-4 shadow-sm"
            >
                <div class="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
                    <div class="min-w-0 space-y-1">
                        <p class="break-words font-medium text-gray-900">{{ item.title }}</p>
                        <!-- SCRUM-623: a group is titled by its name; its label (the start date) stays underneath. -->
                        <p v-if="item.name && item.label" class="text-sm text-gray-600">{{ item.label }}</p>
                        <p class="text-sm text-gray-600">
                            {{ item.kind === 'group' ? t('guardian.pay.group') : t('guardian.pay.individual') }}
                            ·
                            {{ item.per === 'session' ? t('guardian.pay.per_session') : t('guardian.pay.per_therapy') }}
                        </p>
                        <p v-if="item.session" class="text-sm text-gray-600">
                            <time v-if="item.session.startsAt" :datetime="item.session.startsAt">{{ formatDateTime(item.session.startsAt, { weekday: 'short', day: 'numeric', month: 'short', hour: 'numeric', minute: '2-digit' }) }}</time>
                            <template v-if="item.session.startsAt"> · </template>
                            {{ item.session.inPerson ? t('guardian.pay.in_person') : t('guardian.pay.online') }}
                        </p>
                    </div>
                    <div class="flex shrink-0 items-center justify-between gap-4 sm:justify-end">
                        <p v-if="item.amount" class="text-base font-semibold text-gray-900">{{ formatMoney(item.amount.minor, item.amount.currency) }}</p>
                        <PrimaryButton
                            type="button"
                            :busy="payingKey === item.key"
                            :disabled="!!payingKey && payingKey !== item.key"
                            :aria-label="t('guardian.pay.pay_label', { what: item.title, name: ward.firstName })"
                            @click="pay(item)"
                        >{{ t('guardian.pay.pay') }}</PrimaryButton>
                    </div>
                </div>
                <p v-if="errors[item.key]" class="mt-3 text-sm text-red-700" role="alert">{{ errors[item.key] }}</p>
            </li>
        </ul>
    </div>
</template>
