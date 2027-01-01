<template>
  <!-- SCRUM-515: the "Details" section's content (the page's disclosure is its card and heading).
       SCRUM-606: compact tiles, two to a row on a phone, three from lg. -->
  <div class="w-full" id="therapy_details">
    <dl class="grid grid-cols-2 gap-2 sm:gap-3 lg:grid-cols-3">
      <DetailTile :label="t('therapy.page.details.payment_type')">
        <span class="capitalize">{{ therapy.paymentType }}</span>
        <!-- SCRUM-180: only ever sent to its client. -->
        <div v-if="therapy.sponsor" class="mt-1"><SponsoredBadge :sponsor="therapy.sponsor" /></div>
      </DetailTile>
      <DetailTile :label="t('therapy.page.details.session_type')"><span class="capitalize">{{ therapy.sessionType }}</span></DetailTile>
      <DetailTile :label="t('therapy.page.details.status')"><span class="capitalize">{{ therapy.statusLabel ?? therapy.status }}</span></DetailTile>

      <!-- Group therapy specific details -->
      <template v-if="therapyType === 'group'">
        <DetailTile :label="t('therapy.page.details.max_sessions')">{{ therapy.maxSessions }}</DetailTile>
        <DetailTile :label="t('therapy.page.details.max_users')">{{ therapy.maxUsers }}</DetailTile>
        <DetailTile :label="t('therapy.page.details.max_counsellors')">{{ therapy.maxCounsellors }}</DetailTile>
      </template>
    </dl>

    <!-- Cases Section -->
    <div class="mt-4">
      <h4 class="mb-2 text-sm font-semibold text-gray-900">{{ t('therapy.page.details.cases') }}</h4>

      <ul v-if="therapy.cases?.length" class="flex flex-wrap gap-2">
        <li
          v-for="l in therapy.cases"
          :key="l.id"
          :title="l.about ?? ''"
          class="min-w-0 max-w-full rounded-md border border-gray-200 bg-white px-3 py-2"
        >
          <span class="text-sm font-medium capitalize text-gray-700">{{ l.name }}</span>
          <p v-if="l.about" class="mt-0.5 break-words text-xs text-gray-500 sm:text-sm">{{ l.about }}</p>
        </li>
      </ul>
      <p v-else class="text-sm text-gray-500">{{ t('therapy.page.details.no_cases') }}</p>
    </div>
  </div>
</template>

<script setup>
import DetailTile from '@/Components/DetailTile.vue'
import SponsoredBadge from '@/Components/SponsoredBadge.vue'
import { t } from '@/Support/i18n'

defineProps({
  therapy: { default: null },
  therapyType: { type: String, default: 'individual' },
})
</script>
