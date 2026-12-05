<script setup>
import { t } from '@/Support/i18n'
import SessionRecordingsList from '@/Components/SessionRecordingsList.vue'

// SCRUM-493 (TT-3.4f): the recordings list in a solid card with its heading -- on a therapy's page (the people allowed
// to play, who may also delete) and on the administrator's report page (play only, each play logged).
defineProps({
  recordings: { type: Array, required: true },
  playUrl: { type: Function, required: true },
  admin: { type: Boolean, default: false },
})
</script>

<template>
  <section aria-labelledby="session-recordings-title" class="rounded-lg border border-gray-200 bg-white p-4 shadow-sm">
    <h3 id="session-recordings-title" class="font-semibold text-gray-900">{{ t('recordings.list.title') }}</h3>
    <p class="mt-1 text-sm text-gray-600">{{ admin ? t('recordings.list.admin_intro') : t('recordings.list.intro') }}</p>
    <SessionRecordingsList class="mt-3" :recordings="recordings" :play-url="playUrl" :deletable="!admin" />
  </section>
</template>
