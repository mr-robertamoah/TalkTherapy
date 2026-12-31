<template>
  <!-- SCRUM-515: the "Stats" section's content (the page's disclosure is its card and heading).
       SCRUM-606: compact tiles, two to a row on a phone, four from sm. -->
  <div class="w-full" id="therapy_stats">
    <dl class="grid grid-cols-2 gap-2 sm:grid-cols-4 sm:gap-3">
      <DetailTile :label="t('therapy.page.stats.total')">{{ formatNumber(therapy.sessionsCreated ?? 0) }}</DetailTile>
      <DetailTile :label="t('therapy.page.stats.held')">{{ formatNumber(therapy.sessionsHeld ?? 0) }}</DetailTile>
      <DetailTile :label="t('therapy.page.stats.free_held')">{{ formatNumber(therapy.freeSessions ?? 0) }}</DetailTile>
      <DetailTile :label="t('therapy.page.stats.paid_held')">{{ formatNumber(therapy.paidSessions ?? 0) }}</DetailTile>
    </dl>
  </div>
</template>

<script setup>
import DetailTile from '@/Components/DetailTile.vue'
import useFormat from '@/Composables/useFormat'
import { t } from '@/Support/i18n'

const { formatNumber } = useFormat()

defineProps({
  therapy: { default: null },
})
</script>
