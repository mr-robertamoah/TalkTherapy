<script setup>
import { router } from '@inertiajs/vue3'
import { t, tChoice } from '@/Support/i18n'
import SessionRecordingsList from '@/Components/SessionRecordingsList.vue'
import YourDataSection from './YourDataSection.vue'

// SCRUM-493 (TT-3.4f): "What we hold about you" -- how many session recordings the person is in, each one's dates, and
// Play (where they may) and Delete for every one, deleted therapies' sessions included (their therapy page is gone, so
// this is where they're deleted). From GetYourDataAction's `recordings` (ListSessionRecordingsAction::forPerson).
const props = defineProps({
  // { count, items }
  recordings: { type: Object, required: true },
  retentionDays: { type: Number, default: null },
})

// Review R9: the count (and the rest of the page) from the server again after a delete.
function refresh() {
  router.reload({ only: ['data'] })
}
</script>

<template>
  <YourDataSection id="recordings" :title="t('recordings.your_data.title')">
    <p>{{ props.recordings.count ? tChoice('recordings.your_data.count', props.recordings.count, { count: props.recordings.count }) : t('recordings.your_data.none') }}</p>
    <p v-if="props.recordings.count > props.recordings.items.length" class="mt-1 text-gray-600">
      {{ t('recordings.your_data.more', { shown: props.recordings.items.length }) }}
    </p>
    <SessionRecordingsList
      v-if="props.recordings.items.length"
      class="mt-3"
      :recordings="props.recordings.items"
      :play-url="(recording) => route('recordings.play', recording.id)"
      deletable
      @deleted="refresh"
    />
    <template #why>{{ t('recordings.your_data.why') }}</template>
    <template #kept>{{ t('recordings.your_data.kept', { days: props.retentionDays ?? '' }) }}</template>
    <template #who>{{ t('recordings.your_data.who') }}</template>
  </YourDataSection>
</template>
