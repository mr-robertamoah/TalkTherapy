<script setup>
import { Head, Link, usePage } from "@inertiajs/vue3";
import { computed, onBeforeUnmount, onMounted, ref, watch } from "vue";
import AuthenticatedLayout from "@/Layouts/AuthenticatedLayout.vue";
import Alert from "@/Components/Alert.vue";
import SessionStatusBar from "@/Components/SessionStatusBar.vue";
import MessageBadge from "@/Components/MessageBadge.vue";
import MediaCapture from "@/Components/MediaCapture.vue";
import ChatComposer from "@/Components/ChatComposer.vue";
import useMessage from "@/Composables/useMessage";
import useAlert from "@/Composables/useAlert";
import useAuth from "@/Composables/useAuth";
import useEnums from "@/Composables/useEnums";
import useConnectionStatus from "@/Composables/useConnectionStatus";
import { createAnnouncementQueue } from "@/Composables/announcements";
import { acquireChannel } from "@/Composables/sharedChannel";
import useTypingIndicator from "@/Composables/useTypingIndicator";
import { t } from "@/Support/i18n";

let discussionChannel = null;

const { DiscussionStatusEnum } = useEnums();
const { goToLogin } = useAuth();
const { alertData, clearAlertData, setFailedAlertData, setSuccessAlertData } = useAlert();
const { bindConnectionStatus, unbindConnectionStatus } = useConnectionStatus({
  onDisconnected: () =>
    setFailedAlertData({
      message: t("discussions.chat.connection_lost"),
      time: 6000,
    }),
  onReconnected: () =>
    setSuccessAlertData({
      message: t("discussions.chat.connection_restored"),
      time: 3000,
    }),
});
const {
  message,
  files,
  computedHasMessage,
  scrollToBottom,
  messageFilesInput,
  messageArea,
  changeFile,
  resetMessage,
  clickedIcon,
  mediaCaptureData,
  closeMediaCapture,
  removeUploadFile,
  selectForUpdate,
  selectAsReply,
  removeReply,
  sendMessage,
} = useMessage();

const props = defineProps({
  discussion: {
    default: null,
  },
});

const getting = ref({ show: false, type: "" });
const discussionMessages = ref({ data: [], page: 1 });
const discussionCounsellors = ref({ data: [], page: 1 });
const listening = ref(false);

onMounted(() => {
  getDiscussionMessages();
  getDiscussionCounsellors();
  listenToMessages();
  bindConnectionStatus();
});

// SCRUM-68: who else is typing (names from the discussion's presence list).
const typing = useTypingIndicator();
const typingLabel = typing.label;

watch(
  () => message.value.content,
  (value, old) => {
    // Not while editing a message already sent: choosing one fills the box without anyone typing.
    if (!discussionChannel || message.value.id) return;
    if (value) typing.typing();
    else if (old) typing.stopped();
  }
);

onBeforeUnmount(() => {
  typing.dispose();
  // SCRUM-370: shared with any DiscussionModal for the same discussion -- release, never leave.
  discussionChannel?.release();
  unbindConnectionStatus();
});

const computedUser = computed(() => usePage().props.auth.user);

const computedBackHref = computed(() => {
  if (!props.discussion?.forId) return route("home");

  return props.discussion.forType === "Therapy"
    ? route("therapies.get", { therapyId: props.discussion.forId })
    : route("group.therapies.get", { groupTherapyId: props.discussion.forId });
});

const computedCanSendMessage = computed(() => {
  if (props.discussion?.status !== DiscussionStatusEnum.inSession) return false;

  if (!computedUser.value?.id) return false;

  if (props.discussion.addedby.userId == computedUser.value?.id) return true;

  if (
    discussionCounsellors.value.data.filter((c) => c.userId == computedUser.value?.id)
      .length
  )
    return true;

  return false;
});

const computedCounsellorAccount = computed(() => {
  let counsellor = null;
  let idx = -1;

  if (props.discussion.addedby.userId == computedUser.value?.id)
    counsellor = props.discussion.addedby;
  else
    idx = discussionCounsellors.value.data.findIndex(
      (c) => c.userId == computedUser.value?.id
    );

  if (idx > -1) counsellor = discussionCounsellors.value.data[idx];

  if (!counsellor) return null;

  return {
    type: "Counsellor",
    id: counsellor.id,
    userId: counsellor.userId,
    isCounsellor: true,
    avatar: counsellor.avatar,
  };
});

function listenToMessages() {
  if (listening.value) return;

  listening.value = true;
  let userId = computedUser.value?.id;
  const enqueueMessage = createAnnouncementQueue();

  discussionChannel = acquireChannel(`discussions.${props.discussion.id}`, { presence: true });
  discussionChannel.listen(".message.created", (data) => {
    if (data.message?.fromUserId == userId) return;

    enqueueMessage(data.message, addNewMessage);
  });
  typing.attach(discussionChannel);
}

async function getDiscussionMessages() {
  if (getting.value.show) return;

  getting.value.show = true;

  await axios
    .get(
      route("api.discussion.messages.get", {
        discussionId: props.discussion.id,
        page: discussionMessages.value?.page,
      })
    )
    .then((res) => {

      if (discussionMessages.value.page == 1) discussionMessages.value.data = [];

      discussionMessages.value.data = [
        ...discussionMessages.value.data,
        ...res.data.data,
      ];

      if (discussionMessages.value.page == 1 && discussionMessages.value.data.length)
        discussionMessages.value.data[0].scroll = true;
      else if (discussionMessages.value.data.length > 10)
        discussionMessages.value.data[11].scroll = true;

      updateDiscussionMessagesPage(res);
    })
    .catch((err) => {
      console.error(err);

      if (err?.response?.message) {
        setFailedAlertData({
          message: err?.response?.message,
          time: 5000,
        });
        return;
      }

      setFailedAlertData({
        message: t("discussions.chat.load_failed"),
        time: 5000,
      });

      goToLogin(err);
    })
    .finally(() => {
      getting.value.show = false;
    });
}

async function getDiscussionCounsellors() {
  if (!discussionCounsellors.value.page) return;

  await axios
    .get(
      route(`api.discussions.counsellors`, {
        page: discussionCounsellors.value.page,
        discussionId: props.discussion.id,
      })
    )
    .then((res) => {

      if (discussionCounsellors.value.page == 1) discussionCounsellors.value.data = [];

      discussionCounsellors.value.data = [
        ...discussionCounsellors.value.data,
        ...res.data.data,
      ];

      updatePage(res, discussionCounsellors);
    })
    .catch((err) => {
      console.error(err);
      goToLogin(err);
    });
}

function updatePage(res, data) {
  if (res.data.links.next) data.value.page = data.value.page + 1;
  else data.value.page = 0;
}

function updateDiscussionMessagesPage(res) {
  if (res.data.links.next) discussionMessages.value.page += 1;
  else discussionMessages.value.page = 0;
}

function replaceOldMessage(data) {
  discussionMessages.value.data.splice(
    discussionMessages.value.data.findIndex((d) => d.id == data.id),
    1,
    { ...data }
  );
}

function replaceFirstMessage(data) {
  discussionMessages.value.data.splice(0, 1, { ...data });
}

// SCRUM-516: from the message box (ChatComposer).
function sendComposedMessage() {
  sendMessage({
    item: props.discussion,
    itemType: "Discussion",
    addNewMessage,
    from: computedCounsellorAccount.value,
    action: replaceOldMessage,
  });
}

function addNewMessage(newMessage) {
  if (!newMessage) return;

  discussionMessages.value.data = [
    { ...newMessage },
    ...discussionMessages.value.data.filter((m) => newMessage.id !== m.id),
  ];

  scrollToBottom();
}
</script>

<template>
  <Head :title="discussion?.name ? t('discussions.chat.head', { name: discussion.name }) : t('discussions.chat.untitled')" />

  <!-- SCRUM-516: the screen's height -- header, status bar, the messages (the one thing that scrolls), the message box. -->
  <AuthenticatedLayout fill>
    <template #header>
      <div class="flex justify-between items-center gap-3 w-full">
        <h2 class="min-w-0 truncate font-semibold text-lg sm:text-xl text-gray-800 leading-tight">
          {{ t('discussions.chat.heading', { name: discussion?.name ?? '' }) }}
        </h2>
        <Link :href="computedBackHref" class="shrink-0 text-sm text-gray-600 hover:underline">
          {{ t('discussions.chat.back') }}
        </Link>
      </div>
    </template>

    <div class="max-w-4xl w-full mx-auto sm:px-6 lg:px-8 pt-2 sm:py-4 relative flex-1 min-h-0 flex flex-col overflow-y-auto">
      <!-- SCRUM-514: where the discussion is in its time, as on its therapy's page (its actions are in its dialog there). -->
      <SessionStatusBar v-if="discussion" kind="discussion" class="px-4 sm:px-0 mb-2 shrink-0" :item="discussion" :sticky="false" />
      <div class="rounded-lg bg-stone-200 w-full mb-2 flex flex-col flex-1 min-h-[10rem]">
        <div
          class="flex-1 min-h-0 relative p-2 overflow-hidden overflow-y-auto space-y-2 flex items-center flex-col"
          :class="{ 'justify-end': discussionMessages.data?.length <= 3 }"
          id="message_area"
          ref="messageArea"
        >
          <div
            v-if="
              !getting.show && !discussionMessages.page && discussionMessages.data.length
            "
            class="absolute top-1 left-1/2 -translate-x-1/2 z-10 text-sm text-gray-600"
          >
            {{ t('discussions.chat.no_more') }}
          </div>
          <div v-if="!getting.show && discussionMessages.page > 1" class="w-full">
            <button
              type="button"
              :aria-label="t('therapy.chat.load_older')"
              :title="t('therapy.chat.load_older')"
              @click="getDiscussionMessages"
              class="block mx-auto min-w-[44px] min-h-[44px] p-2 text-lg text-gray-600 rounded-md hover:bg-stone-300 focus:outline-none focus-visible:ring-2 focus-visible:ring-indigo-500"
            >
              <span aria-hidden="true">...</span>
            </button>
          </div>
          <template v-if="discussionMessages.data.length">
            <MessageBadge
              v-for="(msg, idx) in discussionMessages.data.toReversed()"
              :key="idx"
              :idx="idx"
              :msg="msg"
              :item="discussion"
              :is-counsellor="true"
              :allow-actions="computedCanSendMessage"
              :current-reply="message.replying?.id && message.replying?.id == msg.id"
              @on-success="(data) => replaceFirstMessage(data)"
              @on-update="(data) => replaceOldMessage(data)"
              @select-as-reply="(data) => selectAsReply(data, idx)"
              @select-for-update="(data) => selectForUpdate(data, idx)"
            />
          </template>
          <div
            v-else
            class="text-gray-600 text-sm font-bold w-full flex-1 py-8 flex justify-center items-center my-auto"
          >
            {{ computedCanSendMessage ? t('discussions.chat.empty') : t('discussions.chat.empty_read_only') }}
          </div>
        </div>
      </div>

      <ChatComposer
        v-model="message.content"
        :replying="message.replying"
        :editing="!!message.id"
        :files="files"
        :can-send="computedHasMessage"
        :read-only="!getting.show && !computedCanSendMessage"
        :loading="getting.show && !discussionMessages.data.length"
        @send="sendComposedMessage"
        @cancel-reply="removeReply"
        @cancel-edit="resetMessage"
        @remove-file="removeUploadFile"
        @attach="clickedIcon"
      >
        <template #status>
          <div class="text-xs text-gray-500 italic min-h-4" role="status" aria-live="polite">{{ typingLabel }}</div>
        </template>
      </ChatComposer>

      <input
        type="file"
        name="messageFiles"
        ref="messageFilesInput"
        @change="changeFile"
        class="hidden"
        id="messageFiles"
        multiple
        accept="image/*"
      />
    </div>

    <Alert
      :show="alertData.show"
      :type="alertData.type"
      :message="alertData.message"
      :time="alertData.time"
      @close="clearAlertData"
    />

    <MediaCapture
      :show="mediaCaptureData.show"
      :type="mediaCaptureData.type"
      @close="closeMediaCapture"
      @send-file="
        (file) => {
          files = [file, ...files];
        }
      "
    />
  </AuthenticatedLayout>
</template>
