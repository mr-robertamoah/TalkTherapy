<script setup>
import UnifiedTherapy from '@/Pages/UnifiedTherapy.vue'

const props = defineProps({
  therapy: { default: null },
  recentSessions: { default: null },
  recentTopics: { default: null },
  pendingRequest: { default: null },
  pendingSessionScheduleProposal: { default: null },
  canDeleteRecordingsNow: { type: Boolean, default: false },
  sessionRecordings: { type: Array, default: () => [] },
});
</script>

<template>
  <UnifiedTherapy
    :therapy="therapy"
    therapy-type="individual"
    :recent-sessions="recentSessions"
    :recent-topics="recentTopics"
    :pending-request="pendingRequest"
    :pending-session-schedule-proposal="pendingSessionScheduleProposal"
    :can-delete-recordings-now="canDeleteRecordingsNow"
    :session-recordings="sessionRecordings"
  />
</template>