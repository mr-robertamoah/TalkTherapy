<script setup>
// SCRUM-565 (SCRUM-561 M3): above a payout account form (a counsellor's destination, an organisation's account) while
// payments are simulated on this server (the shared `paymentsSimulated` prop) -- nothing is checked with a bank, any
// number is saved as a simulated account, so a tester must not type real details. Solid, the SimulatedBadge's violet.
import { computed } from 'vue'
import { usePage } from '@inertiajs/vue3'
import { t } from '@/Support/i18n'

const page = usePage()
const show = computed(() => page.props.paymentsSimulated === true)
</script>

<template>
    <p v-if="show" role="note" class="rounded-md border border-dashed border-violet-400 bg-violet-50 p-3 text-sm text-violet-900">
        {{ t('ui.simulated.payout_details_warning') }}
    </p>
</template>
