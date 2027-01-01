<script setup>
import { Head, Link, usePage } from "@inertiajs/vue3";
import { computed, ref, watch, watchEffect } from "vue";
import AuthenticatedLayout from "@/Layouts/AuthenticatedLayout.vue";
import TherapyComponent from "@/Components/TherapyComponent.vue";
import Alert from "@/Components/Alert.vue";
import ConfirmDialog from "@/Components/ConfirmDialog.vue";
import SessionStatusBar from "@/Components/SessionStatusBar.vue";
import useTherapyState from "@/Composables/useTherapyState";
import useAlert from "@/Composables/useAlert";
import useAuth from "@/Composables/useAuth";
import useConfirm from "@/Composables/useConfirm";
import { t } from "@/Support/i18n";
import { sessionActionGates, sessionBarLayout } from "@/Support/sessionStatus";
import { followServerItem } from "@/Composables/followServerItem";
import useNow from "@/Composables/useNow";
import { askDisputeSession as askDisputeSessionDialog } from "@/Composables/useSessionDispute";

const { goToLogin } = useAuth();
const { alertData, clearAlertData, setAlertData, setFailedAlertData, setSuccessAlertData } = useAlert();
// SCRUM-513: abandoning a session is asked first.
const { dialog: confirmDialog, ask, confirm, cancel } = useConfirm();

const props = defineProps({
  therapy: { default: null },
  therapyType: { type: String, default: "individual" },
});

// Re-invoking useTherapyState here (rather than sharing UnifiedTherapy.vue's instance) mirrors
// this codebase's established pattern of independently re-joining the presence channel per
// mounted page -- see TherapyComponent.vue's own `.private('sessions.{id}')` join alongside it.
const therapyRef = ref(props.therapy);
// SCRUM-288 (browser QA): follow Inertia's reloaded `therapy` prop. The pause/resume events reload it,
// and without this the chat page kept the old pause state (no banner, composer still shown) until a
// hard reload -- as UnifiedTherapy.vue already does since SCRUM-379.
watch(() => props.therapy, (therapy) => { therapyRef.value = therapy; });
const {
  activeSession,
  onlineParticipants,
  listening,
  timer,
  computedTherapy,
  computedIsUser,
  computedIsCounsellor,
  computedIsParticipant,
  computedIsInSession,
  userId,
  startTimer,
  listenToTherapy,
  updateSessionOrTopic,
  deleteSessionOrTopic,
  addSessionOrTopic,
} = useTherapyState(therapyRef, props.therapyType, { setSuccessAlertData, setAlertData });

const newSession = ref(null);
// SCRUM-514: the call panel is TherapyComponent's; the status bar's "Join video" opens it.
const videoActive = ref(false);
const sessionActionRunning = ref("");
const currentUpdatedSessionOrTopic = ref(null);
const currentDeletedSessionOrTopic = ref(null);

// The page prop is a TherapyResource ({data: {...}}) -- read through it like the rest of this
// page does. Reading props.therapy.activeSession directly left activeSession unset until a
// broadcast arrived, so nothing could be sent from a freshly loaded chat page.
// SCRUM-539: a watch on the prop only (Composables/followServerItem.js) -- a watchEffect also tracked the timer, so
// ending a session put the stale prop copy back over the server's answer.
followServerItem(
  () => (props.therapy?.data ? props.therapy.data : props.therapy)?.activeSession,
  activeSession,
  startTimer
);

watchEffect(() => {
  let currentTherapy = props.therapy?.data ? props.therapy.data : props.therapy;
  let user = usePage().props.auth.user;

  if (!user?.id || !currentTherapy?.id) return;

  if (listening.value) return;
  listening.value = true;
  listenToTherapy(currentTherapy);
});

function handleSessionTopicUpdate(item) {
  updateSessionOrTopic(item);
  currentUpdatedSessionOrTopic.value = item;
}

function handleSessionTopicDelete(item) {
  deleteSessionOrTopic(item);
  currentDeletedSessionOrTopic.value = item;
}

async function clickedAbandonSession() {
  if (!activeSession.value?.id) return;

  sessionActionRunning.value = t("therapy.session_actions.abandoning");
  await axios
    .post(route("api.sessions.abandon", activeSession.value.id))
    .then((res) => {
      updateSessionOrTopic(res.data.session);
    })
    .catch((err) => {
      console.error(err);
      goToLogin(err);
      setFailedAlertData({
        message: t("therapy.session_actions.abandon_failed"),
      });
    })
    .finally(() => {
      sessionActionRunning.value = "";
    });
}

async function clickedStartSession() {
  if (!activeSession.value?.id) return;

  sessionActionRunning.value = t("therapy.session_actions.starting");
  await axios
    .post(route("api.sessions.in_session", activeSession.value.id))
    .then((res) => {
      updateSessionOrTopic(res.data.session);
    })
    .catch((err) => {
      console.error(err);
      goToLogin(err);
      setFailedAlertData({
        message: t("therapy.session_actions.start_failed"),
        timer: 4000,
      });
    })
    .finally(() => {
      sessionActionRunning.value = "";
    });
}

async function clickedEndSession() {
  if (!activeSession.value?.id) return;

  sessionActionRunning.value = t("therapy.session_actions.ending");
  await axios
    .post(route("api.sessions.end", activeSession.value.id))
    .then((res) => {
      updateSessionOrTopic(res.data.session);
    })
    .catch((err) => {
      console.error(err);
      goToLogin(err);
      setFailedAlertData({
        message: t("therapy.session_actions.end_failed"),
        timer: 4000,
      });
    })
    .finally(() => {
      sessionActionRunning.value = "";
    });
}

// SCRUM-514: the session status bar's actions -- the same gates as the therapy page's (Support/sessionStatus.js),
// against the same wall clock the bar reads.
const now = useNow();
const sessionGates = computed(() =>
  sessionActionGates({
    session: activeSession.value,
    userId: userId.value,
    now: now.value,
    isParticipant: computedIsParticipant.value,
    accessPaused: !!(computedTherapy.value?.viewerAccessPaused || computedTherapy.value?.clientAccessPaused),
    therapyType: props.therapyType,
    needsGuardianVideoConsent: !!computedTherapy.value?.viewerNeedsGuardianVideoConsent,
  })
);

// Start or end it when that's due, otherwise "Join video" while the call is open to this person (then in the menu).
// Nothing for someone reading a public therapy's chat: the actions are participants'.
const sessionBar = computed(() => {
  if (!computedIsParticipant.value) return { primary: null, menu: [] };

  return sessionBarLayout(sessionGates.value, {
    // SCRUM-557: joining a start waiting on this person confirms it, so the button says so (Confirm stays the main one).
    fallback: sessionGates.value.canJoinVideo && !videoActive.value
      ? { key: "video", label: sessionGates.value.joinConfirmsStart ? t("therapy.status_bar.actions.join_and_start") : t("therapy.status_bar.actions.join_video") }
      : null,
    labels: {
      start: t("therapy.status_bar.actions.start"),
      end: t("therapy.status_bar.actions.end"),
      abandon: t("therapy.status_bar.actions.abandon"),
      dispute: t("sessions.dispute.action"),
    },
  });
});

// SCRUM-558 (M5): "Something's wrong with this session" (useSessionDispute).
function askDisputeSession() {
  askDisputeSessionDialog({
    ask,
    t,
    session: activeSession.value,
    onSent: (data) => {
      updateSessionOrTopic(data.session);
      setSuccessAlertData({ message: data.message, time: 6000 });
    },
  });
}

// Every key named (review N5): anything else does nothing.
function clickedSessionAction(action) {
  if (action === "video") {
    videoActive.value = true;
    return;
  }
  if (action === "start") return clickedStartSession();
  // Review S1: once the other person has ended it, ending finalises it as held -- billed, and final.
  if (action === "end") {
    return ask(
      {
        title: t("therapy.status_bar.confirm_end.title"),
        message: t("therapy.status_bar.confirm_end.message"),
        confirmLabel: t("therapy.status_bar.confirm_end.confirm"),
        variant: "warning",
      },
      () => clickedEndSession()
    );
  }
  if (action === "dispute") return askDisputeSession();
  if (action === "abandon") {
    return ask(
      {
        title: t("therapy.session_actions.abandon_confirm.title"),
        message: t("therapy.session_actions.abandon_confirm.message"),
        confirmLabel: t("therapy.session_actions.abandon_confirm.confirm"),
      },
      () => clickedAbandonSession()
    );
  }
}
</script>

<template>
  <Head
    :title="computedTherapy?.name ? t('therapy.chat.head', { name: computedTherapy.name }) : t('therapy.chat.untitled')"
  />

  <!-- SCRUM-516: with a session going the page is the chat -- the screen's height: header, status bar, the messages (the
       one thing that scrolls), the message box at the bottom. Without one it's the sessions-and-topics browser, a
       normal page. -->
  <AuthenticatedLayout :fill="!!activeSession">
    <template #header>
      <div class="flex justify-between items-center gap-3 w-full">
        <h2 class="min-w-0 truncate font-semibold text-lg sm:text-xl text-gray-800 leading-tight">
          {{ t('therapy.chat.heading', { name: computedTherapy?.name ?? '' }) }}
        </h2>
        <Link
          :href="
            route(therapyType === 'individual' ? 'therapies.get' : 'group.therapies.get', {
              [therapyType === 'individual' ? 'therapyId' : 'groupTherapyId']:
                computedTherapy?.id,
            })
          "
          class="shrink-0 text-sm text-gray-600 hover:underline"
        >
          {{ t('therapy.chat.back') }}
        </Link>
      </div>
    </template>

    <!-- SCRUM-613 (browser QA): with no session running, the picker, filter and messages get the page's side padding on a
         phone too (px-4, as the status bar has); from sm up, sm:px-6 / lg:px-8 as before. -->
    <div
      class="max-w-4xl w-full mx-auto sm:px-6 lg:px-8 relative"
      :class="activeSession ? 'flex-1 min-h-0 flex flex-col overflow-y-auto pt-2 sm:py-4' : 'py-6 px-4'"
    >
      <!-- SCRUM-514: the same status bar as the therapy page -- "Join video" while a call is open to this person. Someone
           reading a public therapy's chat sees where the session is, but not who is online and no actions (the presence
           channel and the actions are participants'). -->
      <SessionStatusBar
        v-if="activeSession"
        class="px-4 sm:px-0 mb-2 shrink-0"
        :item="activeSession"
        :participants="computedIsParticipant ? onlineParticipants : null"
        :group="therapyType === 'group'"
        :primary="sessionBar.primary"
        :primary-busy="!!sessionActionRunning"
        :actions="sessionBar.menu"
        :feedback="sessionActionRunning"
        :note="computedIsParticipant && sessionGates.abandonClosedAtHalfway ? t('therapy.status_bar.abandon_closed_halfway') : ''"
        @action="clickedSessionAction"
      />

      <TherapyComponent
        :therapy="computedTherapy"
        :therapy-type="therapyType"
        :new-session="newSession"
        :active-session="activeSession"
        :deleted-session-or-topic="currentDeletedSessionOrTopic"
        :updated-session-or-topic="currentUpdatedSessionOrTopic"
        :is-participant="computedIsParticipant"
        :is-user="computedIsUser"
        :is-counsellor="computedIsCounsellor"
        :show-sessions="!activeSession"
        v-model:video-active="videoActive"
        :class="{ 'flex-1': activeSession }"
        @update-active-session="(data) => (activeSession = data)"
        @created="addSessionOrTopic"
        @updated="handleSessionTopicUpdate"
        @done-updating="() => (currentUpdatedSessionOrTopic = null)"
        @done-deleting="() => (currentDeletedSessionOrTopic = null)"
        @deleted="handleSessionTopicDelete"
      />
    </div>

    <ConfirmDialog v-bind="confirmDialog" @confirm="confirm" @cancel="cancel" />

    <Alert
      :show="alertData.show"
      :type="alertData.type"
      :message="alertData.message"
      :time="alertData.time"
      @close="clearAlertData"
    />
  </AuthenticatedLayout>
</template>
