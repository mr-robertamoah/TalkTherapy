<script setup>
import { computed, onBeforeUnmount, ref, watch } from 'vue'
import { t } from '@/Support/i18n'

// SCRUM-492 (TT-3.4e): the call's recording indicator, for both people. Persistent and not dismissable: it shows while
// the server (or the provider's SDK) says the call is being recorded, including while reconnecting and in audio only
// -- VideoCallPanel.vue keeps it outside its status branches. "Asking to record…" is the quieter requested state.
// The live region stays mounted so screen readers hear each change once, the stop included.
const props = defineProps({
  // 'recording' | 'requested' | null (recordingPolicy.js indicatorFor()).
  indicator: { type: String, default: null },
  // Whether this person is in (or rejoining) the call -- nothing shows otherwise.
  visible: { type: Boolean, default: false },
})

const shown = computed(() => (props.visible ? props.indicator : null))
const announcement = ref('')
let timer = null

// Cleared, then set a moment later, so a repeated message is read again (as useVideoSession's announce()).
function announce(message) {
  clearTimeout(timer)
  announcement.value = ''
  timer = setTimeout(() => {
    announcement.value = message
  }, 100)
}

// Review 7: "no longer being recorded" only when recording stopped while this person is still in the call -- not when
// the indicator went because they left it.
watch([shown, () => props.visible], ([next, visible], [previous]) => {
  if (next === previous) return
  if (next === 'recording') announce(t('video.recording.announce.recording'))
  else if (next === 'requested') announce(t('video.recording.announce.requested'))
  else if (previous === 'recording' && visible) announce(t('video.recording.announce.stopped'))
})

onBeforeUnmount(() => clearTimeout(timer))
</script>

<template>
  <div>
    <div class="sr-only" role="status" aria-live="polite" data-testid="video-recording-announcement">{{ announcement }}</div>

    <div
      v-if="shown === 'recording'"
      class="mb-3 inline-flex items-center gap-2 rounded-full border border-red-200 bg-red-50 px-3 py-1 text-sm font-medium text-red-800"
      data-testid="video-recording-indicator"
    >
      <span class="inline-block h-2 w-2 rounded-full bg-red-600" aria-hidden="true" />
      {{ t('video.recording.indicator.recording') }}
    </div>

    <div
      v-else-if="shown === 'requested'"
      class="mb-3 inline-flex items-center gap-2 rounded-full border border-gray-200 bg-gray-50 px-3 py-1 text-sm text-gray-700"
      data-testid="video-recording-requested"
    >
      {{ t('video.recording.indicator.requested') }}
    </div>
  </div>
</template>
