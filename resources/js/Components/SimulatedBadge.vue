<script setup>
// SCRUM-561 (TT-7.12): the one label for a money record made while payments were simulated (isSimulated on the money
// resources) -- a payment, earning, invoice, receipt, payout or refund where no real money moved. Every page showing
// one uses this, so testers see the same word everywhere. `label` overrides the word for a page that needs a fuller
// one ("Simulated: not sent"); the spoken text always says no real money moved. Solid, readable on phones. Violet with
// a dashed border: a hue no status pill uses, so it never reads as another status (amber is pending, emerald paid...).
import { computed } from 'vue'
import { t } from '@/Support/i18n'

const props = defineProps({
    label: { type: String, default: null },
})

const text = computed(() => props.label ?? t('ui.simulated.label'))
</script>

<template>
    <span class="inline-flex items-center rounded-full border border-dashed border-violet-400 bg-violet-50 px-2 py-0.5 text-xs font-medium text-violet-900 whitespace-nowrap" :title="t('ui.simulated.spoken')">
        <span aria-hidden="true">{{ text }}</span>
        <span class="sr-only">{{ t('ui.simulated.spoken') }}</span>
    </span>
</template>
