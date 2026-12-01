<script setup>
// TT-7.10b/SCRUM-468: money whose platform fee was waived (a commission-free period) -- "Commission-free" for a
// counsellor's earning, "Waived" for an organisation's charge or invoice line. The amount waived is shown, not only on
// hover, so touch and screen-reader users get it too. Never which period, nor its reason.
import { computed } from 'vue'
import useFormat from '@/Composables/useFormat'
import { t } from '@/Support/i18n'

const props = defineProps({
    label: { type: String, required: true },
    amount: { type: Number, default: null }, // minor units (pesewas/cents)
    currency: { type: String, default: null },
})

const { formatMoney } = useFormat()
const amountText = computed(() => (props.amount != null && props.currency ? formatMoney(props.amount, props.currency) : null))
const spoken = computed(() => (amountText.value
    ? t('ui.fee_waived.spoken_amount', { label: props.label, amount: amountText.value })
    : t('ui.fee_waived.spoken', { label: props.label })))
</script>

<template>
    <span class="inline-flex items-center gap-1 rounded-full border border-emerald-200 bg-emerald-50 px-2 py-0.5 text-xs font-medium text-emerald-800 whitespace-nowrap" :title="spoken">
        <span aria-hidden="true">{{ label }}<template v-if="amountText"> · {{ t('ui.fee_waived.amount', { amount: amountText }) }}</template></span>
        <span class="sr-only">{{ spoken }}</span>
    </span>
</template>
