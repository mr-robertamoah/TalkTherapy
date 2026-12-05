<script setup>
import { computed, nextTick, ref, watch } from 'vue'
import axios from 'axios'
import useFormat from '@/Composables/useFormat'
import { t, tChoice } from '@/Support/i18n'

// SCRUM-493 (TT-3.4f): a list of session recordings -- when, how long, when it goes -- with Play and (for the people in
// the session) Delete. Display only: the server decides who sees which recording and re-checks every play and delete
// (ListSessionRecordingsAction, EnsureUserCanPlaySessionRecordingAction).
// - Play asks the server for a short-lived link (playUrl(recording), a POST) and plays it in one <audio> element with no
//   download control. A failure shows one calm line, never the server's English.
// - Delete deletes the session's recording (every recording of that session, for both people), after a confirm step.
//   Nothing here says who deleted it or why one is "set to be deleted".
const props = defineProps({
  // [{ id, sessionId, recordedAt, durationSeconds, deletesAt, state, canPlay }]
  recordings: { type: Array, required: true },
  // (recording) => the URL to POST for a play link.
  playUrl: { type: Function, required: true },
  deletable: { type: Boolean, default: false },
})

const emit = defineEmits(['deleted'])

const { formatDate } = useFormat()

const items = ref([...props.recordings])
watch(() => props.recordings, (value) => { items.value = [...value] })

const playing = ref(null)
const audioSrc = ref('')
const audio = ref(null)
const busyId = ref(null)
const confirming = ref(null)
const message = ref('')
const failure = ref('')
// The link lasts five minutes: a seek after that fails, so a fresh link is asked for once and playback carries on from
// where it was (resumeAt, applied once the new source's metadata has loaded). A second failure in a row stops there.
const renewed = ref(false)
const resumeAt = ref(null)

const playingLabel = computed(() => (playing.value ? t('recordings.list.playing', { date: day(playing.value.recordedAt) }) : ''))

function day(iso) {
  return iso ? formatDate(iso, { year: 'numeric', month: 'long', day: 'numeric' }) : ''
}

function length(seconds) {
  if (seconds === null || seconds === undefined) return t('recordings.list.duration.unknown')
  if (seconds < 60) return t('recordings.list.duration.under_a_minute')
  const minutes = Math.round(seconds / 60)

  return tChoice('recordings.list.duration.minutes', minutes, { count: minutes })
}

function deletion(recording) {
  if (recording.state === 'set_to_delete') return t('recordings.list.states.set_to_delete')
  if (recording.state === 'preparing') return t('recordings.list.states.preparing')

  return recording.deletesAt ? day(recording.deletesAt) : t('recordings.list.no_date')
}

async function play(recording) {
  busyId.value = recording.id
  failure.value = ''
  message.value = ''

  try {
    const response = await axios.post(props.playUrl(recording))
    playing.value = recording
    renewed.value = false
    resumeAt.value = null
    audioSrc.value = response.data.url
    await nextTick()
    audio.value?.focus()
    audio.value?.play?.()?.catch?.(() => {})
  } catch {
    failure.value = t('recordings.list.play_failed')
  } finally {
    busyId.value = null
  }
}

async function renewLink() {
  if (!playing.value || renewed.value) {
    if (playing.value) failure.value = t('recordings.list.play_failed')
    return
  }

  renewed.value = true
  resumeAt.value = audio.value?.currentTime ?? 0

  try {
    const response = await axios.post(props.playUrl(playing.value))
    audioSrc.value = response.data.url
  } catch {
    failure.value = t('recordings.list.play_failed')
  }
}

function resume() {
  if (resumeAt.value === null || !audio.value) return
  audio.value.currentTime = resumeAt.value
  resumeAt.value = null
  audio.value.play?.()?.catch?.(() => {})
}

function closePlayer() {
  audio.value?.pause?.()
  playing.value = null
  audioSrc.value = ''
}

async function remove(recording) {
  busyId.value = recording.id
  failure.value = ''
  message.value = ''

  try {
    await axios.delete(route('sessions.recordings.destroy', recording.sessionId))
    if (playing.value?.sessionId === recording.sessionId) closePlayer()
    items.value = items.value.filter((item) => item.sessionId !== recording.sessionId)
    confirming.value = null
    message.value = t('recordings.list.deleted')
    emit('deleted', recording.sessionId)
  } catch {
    failure.value = t('recordings.list.delete_failed')
  } finally {
    busyId.value = null
  }
}
</script>

<template>
  <div class="text-sm text-gray-800">
    <p v-if="!items.length" class="text-gray-600">{{ t('recordings.list.empty') }}</p>

    <ul v-else class="divide-y divide-gray-200 rounded-lg border border-gray-200 bg-white">
      <li v-for="recording in items" :key="recording.id" class="p-3">
        <div class="flex flex-wrap items-center justify-between gap-3">
          <dl class="grid grid-cols-3 gap-x-6">
            <div>
              <dt class="text-xs font-medium text-gray-500">{{ t('recordings.list.columns.recorded') }}</dt>
              <dd class="mt-1 text-gray-900">{{ day(recording.recordedAt) }}</dd>
            </div>
            <div>
              <dt class="text-xs font-medium text-gray-500">{{ t('recordings.list.columns.length') }}</dt>
              <dd class="mt-1 text-gray-900">{{ length(recording.durationSeconds) }}</dd>
            </div>
            <div>
              <dt class="text-xs font-medium text-gray-500">{{ t('recordings.list.columns.deletion') }}</dt>
              <dd class="mt-1 text-gray-900">{{ deletion(recording) }}</dd>
            </div>
          </dl>

          <div class="flex items-center gap-2">
            <button
              v-if="recording.canPlay"
              type="button"
              class="rounded-md border border-gray-300 bg-white px-3 py-1.5 text-sm font-medium text-gray-800 hover:bg-gray-50 disabled:opacity-50"
              :disabled="busyId === recording.id"
              :aria-label="t('recordings.list.play_label', { date: day(recording.recordedAt) })"
              @click="play(recording)"
            >{{ t('recordings.list.play') }}</button>
            <button
              v-if="deletable && recording.state !== 'set_to_delete' && confirming !== recording.id"
              type="button"
              class="rounded-md border border-red-300 bg-white px-3 py-1.5 text-sm font-medium text-red-700 hover:bg-red-50 disabled:opacity-50"
              :disabled="busyId === recording.id"
              :aria-label="t('recordings.list.delete_label', { date: day(recording.recordedAt) })"
              @click="confirming = recording.id"
            >{{ t('recordings.list.delete') }}</button>
          </div>
        </div>

        <div v-if="confirming === recording.id" role="alertdialog" :aria-label="t('recordings.list.confirm_title')" class="mt-3 rounded-md border border-red-200 bg-red-50 p-3 text-red-900">
          <p class="font-medium">{{ t('recordings.list.confirm_title') }}</p>
          <p class="mt-1">{{ t('recordings.list.confirm_body') }}</p>
          <div class="mt-3 flex gap-2">
            <button type="button" class="rounded-md border border-red-700 bg-red-700 px-3 py-1.5 text-sm font-medium text-white hover:bg-red-800 disabled:opacity-50" :disabled="busyId === recording.id" @click="remove(recording)">{{ t('recordings.list.confirm') }}</button>
            <button type="button" class="rounded-md border border-gray-300 bg-white px-3 py-1.5 text-sm font-medium text-gray-800 hover:bg-gray-50" @click="confirming = null">{{ t('recordings.list.cancel') }}</button>
          </div>
        </div>
      </li>
    </ul>

    <div v-if="playing" class="mt-3 rounded-lg border border-gray-200 bg-white p-3">
      <div class="flex items-center justify-between gap-2">
        <p class="font-medium text-gray-900">{{ playingLabel }}</p>
        <button type="button" class="text-sm text-indigo-700 underline hover:text-indigo-900" @click="closePlayer">{{ t('recordings.list.close_player') }}</button>
      </div>
      <!-- No download control; the link lasts minutes and the server re-checks every request. -->
      <audio ref="audio" :src="audioSrc" controls controlslist="nodownload" preload="metadata" class="mt-2 w-full" :aria-label="playingLabel" @contextmenu.prevent @error="renewLink" @loadedmetadata="resume" @playing="renewed = false" />
    </div>

    <p v-if="message" role="status" class="mt-3 text-green-800">{{ message }}</p>
    <p v-if="failure" role="alert" class="mt-3 text-red-700">{{ failure }}</p>
  </div>
</template>
