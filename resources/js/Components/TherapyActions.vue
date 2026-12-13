<template>
  <!-- SCRUM-515: the therapy page's actions, in its header -- the main task as buttons ("Open chat" for participants,
       then the one thing this person most likely came to do), and everything rarer or destructive in "More". The
       gates are the old Actions panel's, unchanged; the page asks before anything destructive (its dialogs). -->
  <!-- The guided tour's anchor (it mounts into its target, so an empty one), there even with no actions. -->
  <div>
  <div id="therapy-actions-id" class="relative"></div>
  <div
    v-if="primaryActions.length || menuItems.length"
    class="flex flex-wrap items-center gap-2 sm:justify-end"
  >
    <component
      :is="action.key === 'open_chat' ? PrimaryButton : SecondaryButton"
      v-for="action in primaryActions"
      :key="action.key"
      type="button"
      @click="run(action.key)"
    >{{ action.label }}</component>

    <ActionMenu
      class="ms-auto sm:ms-0"
      :items="menuItems"
      :label="t('therapy.page.actions.more_label')"
      :text="t('therapy.page.actions.more')"
      separate-danger
      @select="run"
    />
  </div>
  </div>
</template>

<script setup>
import { computed } from 'vue'
import { usePage } from '@inertiajs/vue3'
import PrimaryButton from '@/Components/PrimaryButton.vue'
import SecondaryButton from '@/Components/SecondaryButton.vue'
import ActionMenu from '@/Components/ActionMenu.vue'
import { t } from '@/Support/i18n'
import { therapyActions } from '@/Support/therapyActions'

const props = defineProps({
  therapy: { default: null },
  therapyType: { type: String, default: 'individual' },
  computedIsUser: { type: Boolean, default: false },
  // SCRUM-491: an administrator who takes no part in the therapy.
  computedIsAdminViewer: { type: Boolean, default: false },
  computedIsCounsellor: { type: Boolean, default: false },
  computedIsParticipant: { type: Boolean, default: false },
  computedIsInSession: { type: Boolean, default: false },
  activeSession: { default: null },
  pendingSessionScheduleProposal: { default: null },
  // SCRUM-515: for "Request a counsellor", "Offer to help" and "Join group" (the participants section's own conditions).
  counsellor: { default: null },
  counsellors: { default: () => [] },
  pendingRequest: { default: null },
  pendingMembershipRequest: { default: null },
  linkInvitation: { default: null },
})

const emit = defineEmits([
  'clicked-report',
  'clicked-create-session',
  'clicked-create-discussion',
  'clicked-end-therapy',
  'clicked-update',
  'clicked-delete',
  'clicked-propose-schedule',
  'clicked-go-to-chat',
  'clicked-assistance-request',
  'clicked-join-group',
  'clicked-leave-group',
])

const isGroup = computed(() => props.therapyType === 'group')

// The policy is Support/therapyActions.js (tested); this only names and wires its keys.
const actions = computed(() => {
  const user = usePage().props.auth.user

  return therapyActions({
    therapyType: props.therapyType,
    therapy: props.therapy,
    isUser: props.computedIsUser,
    isCounsellor: props.computedIsCounsellor,
    isParticipant: props.computedIsParticipant,
    isAdminViewer: props.computedIsAdminViewer,
    isInSession: props.computedIsInSession,
    signedIn: !!user,
    viewerIsCounsellor: !!user?.counsellor,
    activeSession: props.activeSession,
    pendingSessionScheduleProposal: props.pendingSessionScheduleProposal,
    counsellor: props.counsellor,
    counsellors: props.counsellors,
    pendingRequest: props.pendingRequest,
    pendingMembershipRequest: props.pendingMembershipRequest,
    linkInvitation: props.linkInvitation,
  })
})

const LABELS = computed(() => ({
  open_chat: t('therapy.page.actions.open_chat'),
  create_session: t('therapy.page.actions.create_session'),
  propose_time: t('therapy.page.actions.propose_time'),
  request_counsellor: t('therapy.page.actions.request_counsellor'),
  offer_help: t('therapy.page.actions.offer_help'),
  join_group: t('therapy.page.actions.join_group'),
  create_discussion: t('therapy.page.actions.create_discussion'),
  update: isGroup.value ? t('therapy.page.actions.update_group') : t('therapy.page.actions.update'),
  report: t('therapy.page.actions.report'),
  end: isGroup.value ? t('therapy.page.actions.end_group') : t('therapy.page.actions.end'),
  leave: t('therapy.page.actions.leave'),
  // SCRUM-491: an administrator outside the therapy may delete it, whatever its state.
  delete: props.computedIsAdminViewer
    ? (isGroup.value ? t('therapy.delete.admin_group_action') : t('therapy.delete.admin_action'))
    : (isGroup.value ? t('therapy.page.actions.delete_group') : t('therapy.page.actions.delete')),
}))

const named = (items) => items.map((item) => ({ ...item, label: LABELS.value[item.key] }))
const primaryActions = computed(() => named(actions.value.primary))
const menuItems = computed(() => named(actions.value.menu))

function run(key) {
  ({
    open_chat: () => emit('clicked-go-to-chat'),
    create_session: () => emit('clicked-create-session'),
    propose_time: () => emit('clicked-propose-schedule'),
    request_counsellor: () => emit('clicked-assistance-request'),
    offer_help: () => emit('clicked-assistance-request'),
    join_group: () => emit('clicked-join-group', props.linkInvitation ? { invitation: props.linkInvitation.uuid } : undefined),
    create_discussion: () => emit('clicked-create-discussion'),
    update: () => emit('clicked-update'),
    report: () => emit('clicked-report'),
    end: () => emit('clicked-end-therapy'),
    leave: () => emit('clicked-leave-group'),
    delete: () => emit('clicked-delete'),
  })[key]?.()
}
</script>
