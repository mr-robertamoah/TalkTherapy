<script setup>
// SCRUM-561 (TT-7.12): on every page while payments are simulated on this server (the shared `paymentsSimulated` prop,
// SimulatedPayments::isOn()) -- so a tester always knows nothing is charged or paid out. Not dismissible. A slim bar in
// the page's flow, at the top of both layouts; it wraps on a phone rather than hiding any of its words.
import { computed } from 'vue'
import { usePage } from '@inertiajs/vue3'
import { t } from '@/Support/i18n'

const page = usePage()
const show = computed(() => page.props.paymentsSimulated === true)
</script>

<template>
    <aside v-if="show" :aria-label="t('layout.payments_simulated.label')" class="shrink-0 border-b border-amber-300 bg-amber-100">
        <p class="mx-auto max-w-7xl px-4 py-2 text-sm text-amber-950 sm:px-6 lg:px-8">
            <span class="font-semibold">{{ t('layout.payments_simulated.title') }}</span>
            {{ t('layout.payments_simulated.body') }}
        </p>
    </aside>
</template>
