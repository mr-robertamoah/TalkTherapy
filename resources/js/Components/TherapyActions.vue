<template>
  <!-- SCRUM-515: the therapy page's actions, in its header -- the main task as buttons ("Open chat" for participants,
       then the one thing this person most likely came to do), and everything rarer or destructive in "More". The
       gates are the old Actions panel's, unchanged; the page asks before anything destructive (its dialogs). -->
  <div
    v-if="primaryActions.length || menuItems.length"
    id="therapy-actions-id"
    class="flex flex-wrap items-center gap-2"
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
</template>

<script setup>
import { computed } from 'vue'
import { usePage } from '@inertiajs/vue3'
import PrimaryButton from '@/Components/PrimaryButton.vue'
import SecondaryButton from '@/Components/SecondaryButton.vue'
import ActionMenu from '@/Components/ActionMenu.vue'
import { t } from '@/Support/i18n'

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
  // SCRUM-515: for "Request a counsellor" and "Join group" (the participants section's own conditions).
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
const ended = computed(() => props.therapy?.status === 'ENDED')
const roomForSessions = computed(() => props.therapy?.maxSessions > props.therapy?.sessionsHeld)

// SCRUM-288: no new sessions, proposals or settings changes while the therapy is paused for a missing
// guardian (the viewer's own, or this 1:1's client). Report, end and delete stay available.
const computedAccessPaused = computed(() => !!(props.therapy?.viewerAccessPaused || props.therapy?.clientAccessPaused))

const canCreateSession = computed(() => !ended.value && !props.computedIsAdminViewer && props.computedIsCounsellor && !computedAccessPaused.value && roomForSessions.value)

const canProposeTime = computed(() => !ended.value && !props.computedIsAdminViewer && !isGroup.value && props.computedIsParticipant
  && !computedAccessPaused.value && !props.activeSession && !props.pendingSessionScheduleProposal && roomForSessions.value)

// The client (or a group's creator) with no counsellor yet -- the participants section's "find a counsellor".
const canRequestCounsellor = computed(() => {
  if (ended.value || !props.computedIsUser) return false
  if (!isGroup.value) return !props.counsellor && !props.pendingRequest

  return !props.counsellors?.length && !!props.therapy?.canTakeCounsellor
})

// Someone who isn't in the group yet -- the participants section's "join group" (an invitation link's too).
const canJoinGroup = computed(() => {
  if (!isGroup.value || props.computedIsParticipant || props.therapy?.isMember || !usePage().props.auth.user) return false
  if (props.linkInvitation) return true

  return !props.pendingMembershipRequest && !ended.value
})

const notInSession = computed(() => !ended.value && !props.computedIsAdminViewer && !props.computedIsInSession)

// Only the group's creator may end it (EnsureCanUpdateTherapyAction).
const canEnd = computed(() => notInSession.value && (isGroup.value ? props.computedIsUser : props.computedIsParticipant) && !!props.therapy?.sessionsHeld)
const canUpdate = computed(() => notInSession.value && props.computedIsUser && !computedAccessPaused.value)
const canDelete = computed(() => props.computedIsAdminViewer || (notInSession.value && props.computedIsUser))
// SCRUM-73: an ordinary member may leave while the group runs.
const canLeave = computed(() => isGroup.value && !!props.therapy?.isMember && !ended.value)

// One role action beside "Open chat": a counsellor's "Create session", else "Propose a time", else "Request a
// counsellor", else "Join group".
const roleAction = computed(() => {
  if (canCreateSession.value) return { key: 'create_session', label: t('therapy.page.actions.create_session') }
  if (canProposeTime.value) return { key: 'propose_time', label: t('therapy.page.actions.propose_time') }
  if (canRequestCounsellor.value) return { key: 'request_counsellor', label: t('therapy.page.actions.request_counsellor') }
  if (canJoinGroup.value) return { key: 'join_group', label: t('therapy.page.actions.join_group') }

  return null
})

const primaryActions = computed(() => [
  props.computedIsParticipant && { key: 'open_chat', label: t('therapy.page.actions.open_chat') },
  roleAction.value,
].filter(Boolean))

const menuItems = computed(() => [
  // A counsellor whose main button is "Create session" can still propose a time.
  canProposeTime.value && roleAction.value?.key !== 'propose_time' && { key: 'propose_time', label: t('therapy.page.actions.propose_time') },
  !ended.value && !props.computedIsAdminViewer && props.computedIsCounsellor && { key: 'create_discussion', label: t('therapy.page.actions.create_discussion') },
  canUpdate.value && { key: 'update', label: isGroup.value ? t('therapy.page.actions.update_group') : t('therapy.page.actions.update') },
  // SCRUM-347: every participant may report, the client included -- no confirmation, it opens the report form.
  props.computedIsParticipant && !props.computedIsAdminViewer && { key: 'report', label: t('therapy.page.actions.report') },
  canEnd.value && { key: 'end', label: isGroup.value ? t('therapy.page.actions.end_group') : t('therapy.page.actions.end'), danger: true },
  canLeave.value && { key: 'leave', label: t('therapy.page.actions.leave'), danger: true },
  canDelete.value && { key: 'delete', label: deleteLabel.value, danger: true },
].filter(Boolean))

const deleteLabel = computed(() => {
  // SCRUM-491: an administrator outside the therapy may delete it, whatever its state.
  if (props.computedIsAdminViewer) return isGroup.value ? t('therapy.delete.admin_group_action') : t('therapy.delete.admin_action')

  return isGroup.value ? t('therapy.page.actions.delete_group') : t('therapy.page.actions.delete')
})

function run(key) {
  ({
    open_chat: () => emit('clicked-go-to-chat'),
    create_session: () => emit('clicked-create-session'),
    propose_time: () => emit('clicked-propose-schedule'),
    request_counsellor: () => emit('clicked-assistance-request'),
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
