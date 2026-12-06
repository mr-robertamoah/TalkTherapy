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
  // SCRUM-501: 'offer' when the server sent a counsellor's preview of a private therapy open to offers.
  preview: { default: null },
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
    :preview="preview"
  />
</template>