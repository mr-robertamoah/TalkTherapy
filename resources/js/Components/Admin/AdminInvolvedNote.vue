<script setup>
// SCRUM-587: what an admin list shows instead of actions (or details) on a row that involves the viewer -- their own care,
// a ward's, or a counsellor caring for them. The server refuses those actions anyway; this says why. `counsellor`: the
// row is a counsellor caring for them; otherwise any other involved row. Text from lang/en/admin.php.
import { computed } from 'vue'
import { t } from '@/Support/i18n'

const props = defineProps({
    counsellor: { type: Boolean, default: false },
})

const text = computed(() => (props.counsellor ? t('admin.involvement.counsellor_row') : t('admin.involvement.row')))
</script>

<template>
    <p class="text-xs text-gray-700">{{ text }}</p>
</template>
