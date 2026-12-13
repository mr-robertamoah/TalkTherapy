<script setup>
import { computed } from 'vue'
import { t } from '@/Support/i18n'
import SessionRecordingsList from '@/Components/SessionRecordingsList.vue'

// SCRUM-493 (TT-3.4f): the recordings list in a solid card with its heading -- on a therapy's page (the people allowed
// to play, who may also delete), on the administrator's report page (play only, each play logged) and on the suspended
// page (delete only -- the user's decision D2).
const props = defineProps({
  recordings: { type: Array, required: true },
  playUrl: { type: Function, required: true },
  admin: { type: Boolean, default: false },
  suspended: { type: Boolean, default: false },
})

const intro = computed(() => {
  if (props.admin) return t('recordings.list.admin_intro')
  if (props.suspended) return t('recordings.list.suspended_intro')

  return t('recordings.list.intro')
})
</script>

<template>
  <section aria-labelledby="session-recordings-title" class="rounded-lg border border-gray-200 bg-white p-4 sm:p-6 shadow-sm">
    <h2 id="session-recordings-title" class="text-lg font-medium text-gray-900">{{ t('recordings.list.title') }}</h2>
    <p class="mt-1 text-sm text-gray-600">{{ intro }}</p>
    <SessionRecordingsList class="mt-3" :recordings="recordings" :play-url="playUrl" :deletable="!admin" />
  </section>
</template>
