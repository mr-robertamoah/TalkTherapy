<script setup>
import { computed, nextTick, ref, watch } from 'vue'
import Modal from '@/Components/Modal.vue'
import { t, tChoice } from '@/Support/i18n'
import { consentWordingUsable, showAskControl, showWithdrawControl, withdrawKind } from '@/Video/recordingPolicy'

// SCRUM-492 (TT-3.4e): the recording controls in a connected call (VideoCallPanel.vue) -- display only; the server
// decides everything (useSessionRecording.js, Video/recordingPolicy.js).
// - "Ask to record": the counsellor, while canAsk and nothing is asked for or running.
// - The consent dialog: whoever has a request to answer (the counsellor too -- asking isn't agreeing). Two equal
//   buttons. "Don't record" (and closing the dialog) only closes it here; nothing is sent. A request closed that way
//   can be reopened from the panel while it's still open ("Answer the recording request").
// - Withdraw: both people, while there is a request or a recording to withdraw from and they have no request of their
//   own to answer, behind a confirm step -- "Stop recording for this session" while something is asked for or
//   running, "Delete this session's recording" for an earlier one.
// Renders nothing while recording is off and nothing is asked for or running.
const props = defineProps({
  // useSessionRecording()'s return value.
  recording: { type: Object, required: true },
})

const state = computed(() => props.recording.state.value)
const busy = computed(() => props.recording.busy.value)
const failure = computed(() => props.recording.failure.value)
const prompt = computed(() => props.recording.consentPrompt.value)
const dismissedRequest = computed(() => props.recording.dismissedRequest.value)

const canAsk = computed(() => showAskControl(state.value))
// Security review L2: not while this person still has their own answer to give (open or closed here).
const canWithdraw = computed(() => showWithdrawControl(state.value, !!prompt.value || !!dismissedRequest.value))
const deleting = computed(() => withdrawKind(state.value) === 'delete')
const confirmingWithdraw = ref(false)
// A short confirmation after this person's own agree or withdraw ('' | 'agreed' | 'withdrawn').
const done = ref('')

// Each consent wording by its version (config video.recording.consent_wording_version). A version this page doesn't
// know, or a request without the retention days it quotes, gets no wording and no "Agree" -- nobody agrees to text
// they weren't shown in full (security review M2).
const WORDINGS = {
  '2026-12-04': (days) => ({
    title: t('video.recording.consent.v2026_12_04.title'),
    lines: [
      t('video.recording.consent.v2026_12_04.intro'),
      t('video.recording.consent.v2026_12_04.audio_only'),
      t('video.recording.consent.v2026_12_04.continues'),
      tChoice('video.recording.consent.v2026_12_04.retention', days),
      t('video.recording.consent.v2026_12_04.stop'),
      t('video.recording.consent.v2026_12_04.decline'),
    ],
  }),
}

const wording = computed(() => (
  consentWordingUsable(prompt.value, Object.keys(WORDINGS)) ? WORDINGS[prompt.value.wordingVersion](prompt.value.retentionDays) : null
))

const FAILURES = {
  in_progress: () => t('video.recording.errors.in_progress'),
  too_many: () => t('video.recording.errors.too_many'),
  ask_failed: () => t('video.recording.errors.ask_failed'),
  no_longer_open: () => t('video.recording.errors.no_longer_open'),
  wording_changed: () => t('video.recording.errors.wording_changed'),
  agree_failed: () => t('video.recording.errors.agree_failed'),
  withdraw_failed: () => t('video.recording.errors.withdraw_failed'),
}
const failureText = computed(() => (failure.value ? (FAILURES[failure.value] ?? FAILURES.ask_failed)() : ''))
// Where the last failure is shown: in the dialog for an agreement, in the panel otherwise.
const failedIn = ref('panel')
const panelFailure = computed(() => (failedIn.value === 'panel' ? failureText.value : ''))
const dialogFailure = computed(() => (failedIn.value === 'dialog' ? failureText.value : ''))

const visible = computed(() => canAsk.value || canWithdraw.value || !!dismissedRequest.value || !!panelFailure.value || !!done.value)

// Review 1: an old failure never sits under a new request, a closed dialog, or a changed status.
function clearStaleFailure() {
  props.recording.clearFailure()
  failedIn.value = 'panel'
}
watch(() => prompt.value?.recordingId ?? null, clearStaleFailure)
watch(() => state.value.status, () => {
  if (failedIn.value === 'panel') props.recording.clearFailure()
})

async function clickedAsk() {
  done.value = ''
  failedIn.value = 'panel'
  await props.recording.ask()
}

async function clickedAgree() {
  done.value = ''
  failedIn.value = 'dialog'
  if (await props.recording.agree()) done.value = 'agreed'
}

function clickedDecline() {
  props.recording.dismissConsent()
}

function clickedReopen() {
  props.recording.reopenConsent()
}

// Review 8: the confirm takes focus (on Cancel, the safe choice) and gives it back to the control on cancel.
const withdrawTrigger = ref(null)
const withdrawCancel = ref(null)

async function openWithdrawConfirm() {
  confirmingWithdraw.value = true
  await nextTick()
  withdrawCancel.value?.focus()
}

async function cancelWithdraw() {
  confirmingWithdraw.value = false
  await nextTick()
  withdrawTrigger.value?.focus()
}

async function confirmWithdraw() {
  done.value = ''
  failedIn.value = 'panel'
  if (await props.recording.withdraw()) done.value = 'withdrawn'
  confirmingWithdraw.value = false
}

// The withdraw confirm goes with the control (e.g. the other person withdrew first).
watch(canWithdraw, (can) => {
  if (!can) confirmingWithdraw.value = false
})

// Once recording is running, "you agreed" is no longer news.
watch(() => state.value.status, (status) => {
  if (status !== 'requested' && done.value === 'agreed') done.value = ''
})
</script>

<template>
  <div>
    <div
      v-if="visible"
      class="mb-3 rounded-md border border-gray-200 bg-white p-3 text-sm"
      data-testid="video-recording-controls"
    >
      <div class="flex flex-wrap items-center gap-3">
        <template v-if="canAsk">
          <button
            type="button"
            class="px-3 py-1.5 text-sm rounded-md border border-gray-200 bg-white text-gray-700 hover:bg-gray-50 disabled:opacity-50"
            :disabled="!!busy"
            data-testid="video-recording-ask"
            @click="clickedAsk"
          >
            {{ busy === 'ask' ? t('video.recording.ask.busy') : t('video.recording.ask.action') }}
          </button>
          <span class="text-gray-600">{{ t('video.recording.ask.hint') }}</span>
        </template>

        <button
          v-if="dismissedRequest"
          type="button"
          class="px-3 py-1.5 text-sm rounded-md border border-gray-200 bg-white text-gray-700 hover:bg-gray-50"
          data-testid="video-recording-reopen"
          @click="clickedReopen"
        >
          {{ t('video.recording.consent.reopen') }}
        </button>

        <button
          v-if="canWithdraw && !confirmingWithdraw"
          ref="withdrawTrigger"
          type="button"
          class="px-3 py-1.5 text-sm rounded-md border border-gray-200 bg-white text-gray-700 hover:bg-red-50 hover:text-red-700 disabled:opacity-50"
          :disabled="!!busy"
          data-testid="video-recording-withdraw"
          @click="openWithdrawConfirm"
        >
          {{ deleting ? t('video.recording.withdraw.action_delete') : t('video.recording.withdraw.action') }}
        </button>
      </div>

      <div
        v-if="confirmingWithdraw"
        class="mt-3 rounded-md border border-red-200 bg-red-50 p-3"
        role="alertdialog"
        aria-labelledby="video-recording-withdraw-title"
        aria-describedby="video-recording-withdraw-body"
      >
        <div id="video-recording-withdraw-title" class="font-medium text-red-900">
          {{ deleting ? t('video.recording.withdraw.confirm_title_delete') : t('video.recording.withdraw.confirm_title') }}
        </div>
        <div id="video-recording-withdraw-body" class="mt-1 text-red-900">
          {{ deleting ? t('video.recording.withdraw.confirm_body_delete') : t('video.recording.withdraw.confirm_body') }}
        </div>
        <div class="mt-3 flex gap-3">
          <button
            type="button"
            class="px-3 py-1.5 text-sm rounded-md border border-red-700 bg-red-700 text-white hover:bg-red-800 disabled:opacity-50"
            :disabled="!!busy"
            data-testid="video-recording-withdraw-confirm"
            @click="confirmWithdraw"
          >
            {{ busy === 'withdraw' ? t('video.recording.withdraw.busy') : t('video.recording.withdraw.confirm') }}
          </button>
          <button
            ref="withdrawCancel"
            type="button"
            class="px-3 py-1.5 text-sm rounded-md border border-gray-200 bg-white text-gray-700"
            :disabled="busy === 'withdraw'"
            @click="cancelWithdraw"
          >
            {{ t('video.recording.withdraw.cancel') }}
          </button>
        </div>
      </div>

      <div v-if="panelFailure" class="mt-2 text-gray-700" role="status" data-testid="video-recording-error">{{ panelFailure }}</div>
      <div v-else-if="done === 'withdrawn'" class="mt-2 text-gray-700" role="status">{{ t('video.recording.withdraw.done') }}</div>
      <div v-else-if="done === 'agreed'" class="mt-2 text-gray-700" role="status">{{ t('video.recording.consent.agreed') }}</div>
    </div>

    <!-- The consent dialog. Closing it (Escape, the backdrop) is the same as "Don't record": nothing is sent. The
         wording, not either button, takes focus first, so neither answer is preselected. -->
    <Modal
      :show="!!prompt"
      max-width="lg"
      labelledby="video-recording-consent-title"
      @close="clickedDecline"
    >
      <div class="p-6" data-testid="video-recording-consent">
        <h2 id="video-recording-consent-title" class="text-lg font-medium text-gray-900">
          {{ wording ? wording.title : t('video.recording.consent.v2026_12_04.title') }}
        </h2>

        <div class="mt-3 space-y-2 text-sm text-gray-700 focus:outline-none" tabindex="0" autofocus>
          <template v-if="wording">
            <p v-for="(line, index) in wording.lines" :key="index">{{ line }}</p>
          </template>
          <p v-else>{{ t('video.recording.consent.unknown_version') }}</p>
        </div>

        <div v-if="dialogFailure" class="mt-3 text-sm text-gray-700" role="status">{{ dialogFailure }}</div>

        <div class="mt-6 grid grid-cols-2 gap-3">
          <button
            v-if="wording"
            type="button"
            class="px-4 py-2 text-sm rounded-md border border-gray-300 bg-white text-gray-800 hover:bg-gray-50 disabled:opacity-50"
            :disabled="!!busy"
            data-testid="video-recording-agree"
            @click="clickedAgree"
          >
            {{ busy === 'agree' ? t('video.recording.consent.agree_busy') : t('video.recording.consent.agree') }}
          </button>
          <button
            type="button"
            class="px-4 py-2 text-sm rounded-md border border-gray-300 bg-white text-gray-800 hover:bg-gray-50 disabled:opacity-50"
            :class="{ 'col-span-2': !wording }"
            :disabled="busy === 'agree'"
            data-testid="video-recording-decline"
            @click="clickedDecline"
          >
            {{ t('video.recording.consent.decline') }}
          </button>
        </div>
      </div>
    </Modal>
  </div>
</template>
