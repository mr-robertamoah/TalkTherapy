<template>
  <AuthenticatedLayout>
    <!-- SCRUM-515: the main task first -- the title, where the therapy stands, and its main actions (with the rest in
         "More"), straight above the session's status bar. -->
    <template #header>
      <div class="flex flex-col gap-3 sm:flex-row sm:items-start sm:justify-between">
        <div class="min-w-0">
          <div class="flex items-start gap-2">
            <h2 class="min-w-0 break-words font-semibold text-lg sm:text-xl text-gray-800 leading-tight capitalize">
              {{ computedTherapy.name }}
            </h2>
            <HelpButton
              :title="`get help on ${therapyType} Page`"
              :page="PAGES.therapy"
              :user="$page.props.auth?.user"
            />
          </div>
          <div class="mt-2 flex flex-wrap items-center gap-2 text-sm text-gray-600">
            <span
              v-if="computedTherapy.status"
              class="inline-flex items-center gap-1.5 rounded-full px-2.5 py-0.5 text-xs font-semibold"
              :class="STATUS_CHIP[stateKey]"
            >
              <span class="h-2 w-2 shrink-0 rounded-full" :class="STATUS_DOT[stateKey]" aria-hidden="true"></span>
              {{ therapyStateLabel }}
            </span>
            <span
              v-if="computedTherapy.paymentType"
              class="inline-flex items-center rounded-full border border-gray-200 bg-white px-2.5 py-0.5 text-xs font-medium text-gray-700"
            >{{ computedTherapy.paymentType === 'PAID' ? t('therapy.page.payment.paid') : t('therapy.page.payment.free') }}</span>
            <SponsoredBadge v-if="computedTherapy.sponsor" :sponsor="computedTherapy.sponsor" />
            <span v-if="therapyType === 'group'">{{ t('therapy.page.group') }}</span>
            <span v-if="computedTherapy.createdAt">{{ t('therapy.page.created', { time: toDiffForHumans(computedTherapy.createdAt) }) }}</span>
          </div>
        </div>

        <TherapyActions
          v-if="!formerMemberView && !offerPreview"
          class="sm:shrink-0"
          :therapy="computedTherapy"
          :therapy-type="therapyType"
          :computed-is-admin-viewer="computedIsAdminViewer"
          :computed-is-user="computedIsUser"
          :computed-is-counsellor="computedIsCounsellor"
          :computed-is-participant="computedIsParticipant"
          :computed-is-in-session="computedIsInSession"
          :active-session="activeSession"
          :pending-session-schedule-proposal="pendingSessionScheduleProposal"
          :counsellor="counsellor"
          :counsellors="counsellors"
          :pending-request="pendingRequest"
          :pending-membership-request="pendingMembershipRequest"
          :link-invitation="linkInvitation"
          @clicked-go-to-chat="$emit('clicked-go-to-chat')"
          @clicked-report="$emit('clicked-report')"
          @clicked-create-session="$emit('clicked-create-session')"
          @clicked-create-discussion="$emit('clicked-create-discussion')"
          @clicked-end-therapy="$emit('clicked-end-therapy')"
          @clicked-update="$emit('clicked-update')"
          @clicked-delete="$emit('clicked-delete')"
          @clicked-propose-schedule="$emit('clicked-propose-schedule')"
          @clicked-assistance-request="$emit('clicked-assistance-request')"
          @clicked-join-group="$emit('clicked-join-group', $event)"
          @clicked-leave-group="$emit('clicked-leave-group')"
        />
      </div>
      <p v-if="computedTherapy.status === 'ENDED' && !formerMemberView && !offerPreview" class="mt-3 text-sm text-gray-600">
        {{ therapyType === 'group' ? t('therapy.page.group_ended_note') : t('therapy.page.ended_note') }}
      </p>
    </template>

    <!-- SCRUM-514: the active session's and discussion's status bars, straight under the title (the page renders
         them -- SessionStatusBar). A direct child of the page content, so a running session's bar can stick on a phone.
         SCRUM-515: nothing else on this page sticks to the top (it would collide with the bar). -->
    <slot v-if="!formerMemberView && !offerPreview" name="status" />

    <!-- SCRUM-288: why the actions above are limited, right under them. SCRUM-381: and for a group's counsellors,
         which of its members are paused. -->
    <div v-if="!formerMemberView && !offerPreview && computedIsParticipant && (computedTherapy.viewerAccessPaused || computedTherapy.clientAccessPaused || computedTherapy.pausedMembers?.length)" class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 mt-4">
      <TherapyPausedBanner :viewer-paused="!!computedTherapy.viewerAccessPaused" :therapy="computedTherapy" :therapy-type="therapyType" />
    </div>

    <!-- SCRUM-73: someone who left the group. For a private group this is all they see (the
         server sends only its name and a masked preview); a public one they can still read below. -->
    <div v-if="isFormerMember && !computedIsParticipant" class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 mt-4 sm:mt-6">
      <Card>
        <div class="text-gray-800 font-semibold">You left this group</div>
        <p class="mt-2 text-sm text-gray-600">
          <template v-if="formerMemberView">
            You are no longer a member of <strong>{{ computedTherapy.name }}</strong>, so its members, sessions, topics and messages are hidden.
          </template>
          <template v-else>You are no longer a member of <strong>{{ computedTherapy.name }}</strong>.</template>
          You can still report something that happened while you were in it.
        </p>
        <p v-if="pendingMembershipRequest" class="mt-2 text-sm text-gray-600">
          Your request to join again is waiting for the creator's answer.
        </p>
        <p v-else-if="computedTherapy.status === 'ENDED'" class="mt-2 text-sm text-gray-600">
          This group therapy has ended.
        </p>
        <div class="mt-4 flex flex-wrap gap-2 justify-end">
          <SecondaryButton @click="$emit('clicked-report')">make a report</SecondaryButton>
          <PrimaryButton
            v-if="formerMemberView && !pendingMembershipRequest && computedTherapy.status !== 'ENDED'"
            @click="$emit('clicked-join-group')"
          >{{ computedTherapy.allowAnyone ? 'join again' : 'ask to join again' }}</PrimaryButton>
        </div>
      </Card>
    </div>

    <!-- SCRUM-501: a counsellor's preview of a private therapy open to offers -- all they see, no participant actions. -->
    <div v-if="offerPreview" class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 mt-4 sm:mt-6 pb-8 sm:pb-12">
      <slot name="offer-preview" />
    </div>

    <template v-if="!formerMemberView && !offerPreview">
    <!-- Pending Session Schedule Proposal (SCRUM-208/TT-2.5c, individual therapy only) -->
    <SessionScheduleProposalSection
      v-if="therapyType === 'individual'"
      :proposal="pendingSessionScheduleProposal"
      :user-id="userId"
      :computed-is-participant="computedIsParticipant"
      :responding="scheduleProposalRequest.responding"
      @clicked-response="(response, reason) => $emit('clicked-schedule-response', response, reason)"
      @clicked-counter-offer="$emit('clicked-schedule-counter-offer')"
    />

    <div class="pt-0 pb-8 sm:pb-12">
      <!-- SCRUM-515: sessions, topics and (for counsellors) discussions as compact cards side by side, not full bands. -->
      <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 mt-4 sm:mt-6 grid gap-4 sm:gap-6 lg:grid-cols-2">
        <TherapyRecentSections
          :recent-sessions="recentSessions"
          :recent-topics="recentTopics"
          :therapy="therapy"
          :therapy-type="therapyType"
          :empty-actions="emptyActions"
          @on-update="$emit('handle-session-topic-update', $event)"
          @on-delete="$emit('handle-session-topic-delete', $event)"
          @clicked-create-session="$emit('clicked-create-session')"
          @clicked-propose-schedule="$emit('clicked-propose-schedule')"
          @clicked-go-to-chat="$emit('clicked-go-to-chat')"
        />

        <!-- Discussions (for counsellors) -->
        <TherapyDiscussions
          v-if="$page.props.auth.user?.counsellor"
          class="lg:col-span-2"
          :discussions="discussions"
          :loader="loader"
          :computed-therapy="computedTherapy"
          :can-create="emptyActions.discussion === 'create_discussion'"
          @get-discussions="$emit('get-discussions', $event)"
          @clicked-create-discussion="$emit('clicked-create-discussion')"
          @on-update="$emit('handle-discussion-update', $event)"
          @on-delete="$emit('handle-discussion-delete', $event)"
        />
      </div>

      <!-- About this therapy: collapsible sections (SCRUM-515, they replace the tabs) -->
      <TherapyInformation
        :therapy="computedTherapy"
        :therapy-type="therapyType"
        :counsellor="counsellor"
        :counsellors="counsellors"
        :pending-request="pendingRequest"
        :request="request"
        :pending-membership-request="pendingMembershipRequest"
        :membership-request="membershipRequest"
        :getting="getting"
        :counsellor-links="counsellorLinks"
        :member-links="memberLinks"
        :link-invitation="linkInvitation"
        :computed-is-user="computedIsUser"
        :computed-is-counsellor="computedIsCounsellor"
        :computed-is-participant="computedIsParticipant"
        :computed-can-participate="computedCanParticipate"
        @clicked-response="$emit('clicked-response', $event)"
        @create-link="$emit('create-link', $event)"
        @get-links="$emit('get-links', $event)"
        @link-updated="(kind, idx, link) => $emit('link-updated', kind, idx, link)"
        @link-deleted="(kind, idx) => $emit('link-deleted', kind, idx)"
        @clicked-join-group="$emit('clicked-join-group', $event)"
        @clicked-membership-response="$emit('clicked-membership-response', $event)"
        @clicked-assistance-request="$emit('clicked-assistance-request')"
      >
        <template #therapy-component>
          <slot name="therapy-component" />
        </template>
      </TherapyInformation>

      <!-- SCRUM-501: a minor client's guardian's offer controls (the page decides). -->
      <div v-if="$slots.offers" class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 mt-4 sm:mt-6">
        <slot name="offers" />
      </div>

      <!-- SCRUM-37: a 1:1 therapy's outcome check-ins, for its counsellor and its client (the server decides). -->
      <div v-if="therapyType !== 'group' && computedTherapy.checkInsEnabled" class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 mt-4 sm:mt-6">
        <OutcomeCheckInsPanel :therapy-id="computedTherapy.id" />
      </div>

      <!-- SCRUM-32: its counsellors can raise a safety flag (only while the server says they may: the feature is
           on, and the therapy is going or ended recently). -->
      <div v-if="computedIsCounsellor && computedTherapy.canRaiseSafetyFlag" class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 mt-4 sm:mt-6">
        <SafetyFlagPanel :therapy-id="computedTherapy.id" :is-group="therapyType === 'group'" :client-name="therapyType === 'group' ? '' : (computedTherapy.user?.fullName ?? '')" />
      </div>

      <!-- SCRUM-438: its counsellor exports the notes they wrote here, as a PDF (the server decides who may). -->
      <div v-if="computedIsCounsellor && computedTherapy.notesExport" class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 mt-4 sm:mt-6">
        <Card as="section" aria-labelledby="notes-export-title" class="text-sm text-gray-700">
          <h2 id="notes-export-title" class="text-lg font-medium text-gray-900">Your notes</h2>
          <p class="mt-1">Download the notes you wrote on this therapy's sessions and messages. Never your clients' words, and never another counsellor's notes.</p>
          <ConfirmedPdfExport
            id-prefix="notes-export-form"
            class="mt-3"
            :gate="computedTherapy.notesExport"
            :url="therapyType === 'group' ? route('api.notes_export.group', { groupTherapyId: computedTherapy.id }) : route('api.notes_export.therapy', { therapyId: computedTherapy.id })"
            :with-date-range="false"
            open-label="Export my notes as PDF"
            title="Export your notes as a PDF"
            intro="These are confidential clinical notes: once downloaded, keeping the file secure is your responsibility."
            what="your notes"
            fallback-name="talktherapy-notes.pdf"
            done-text="Your notes have downloaded as a PDF. We've let you know on your account."
          />
        </Card>
      </div>

      <!-- SCRUM-493: a 1:1 therapy's session recordings, for the people allowed to play them (the page decides). -->
      <div v-if="$slots.recordings" class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 mt-4 sm:mt-6">
        <slot name="recordings" />
      </div>

      <!-- Likes and comments (SCRUM-354): public therapies only -- `engagement` is absent otherwise -->
      <TherapyEngagementBar
        v-if="computedTherapy.engagement"
        :therapy="computedTherapy"
        :type="therapyType === 'individual' ? 'Therapy' : 'GroupTherapy'"
      />
    </div>
    </template>

    <!-- Modals -->
    <slot name="modals" />
  </AuthenticatedLayout>
</template>

<script setup>
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue'
import HelpButton from '@/Components/HelpButton.vue'
import Card from '@/Components/Card.vue'
import PrimaryButton from '@/Components/PrimaryButton.vue'
import SecondaryButton from '@/Components/SecondaryButton.vue'
import TherapyPausedBanner from '@/Components/TherapyPausedBanner.vue'
import SafetyFlagPanel from '@/Components/Safety/SafetyFlagPanel.vue'
import OutcomeCheckInsPanel from '@/Components/CheckIns/OutcomeCheckInsPanel.vue'
import ConfirmedPdfExport from '@/Components/ConfirmedPdfExport.vue'
import TherapyRecentSections from '@/Components/TherapyRecentSections.vue'
import TherapyDiscussions from '@/Components/TherapyDiscussions.vue'
import TherapyInformation from '@/Components/TherapyInformation.vue'
import TherapyEngagementBar from '@/Components/TherapyEngagementBar.vue'
import TherapyActions from '@/Components/TherapyActions.vue'
import SponsoredBadge from '@/Components/SponsoredBadge.vue'
import SessionScheduleProposalSection from '@/Components/SessionScheduleProposalSection.vue'
import useLocalDateTimed from '@/Composables/useLocalDateTime'
import useGuidedTours from '@/Composables/useGuidedTours'
import { computed } from 'vue'
import { usePage } from '@inertiajs/vue3'
import { t } from '@/Support/i18n'
import { emptyListActions, therapyActions, therapyState } from '@/Support/therapyActions'

const { toDiffForHumans } = useLocalDateTimed()
const { PAGES } = useGuidedTours()

const props = defineProps({
  // Therapy data
  therapy: { default: null },
  therapyType: { type: String, default: 'individual' },
  
  // State from composable
  activeSession: { default: null },
  recentSessions: { default: () => [] },
  recentTopics: { default: () => [] },
  discussions: { default: () => ({ page: 1, data: [] }) },
  
  // Computed values
  computedTherapy: { default: null },
  computedIsUser: { type: Boolean, default: false },
  computedIsCounsellor: { type: Boolean, default: false },
  computedIsParticipant: { type: Boolean, default: false },
  computedIsInSession: { type: Boolean, default: false },
  computedCanParticipate: { type: Boolean, default: false },
  userId: { default: null },
  
  // UI state
  loader: { default: () => ({ show: false, type: '' }) },
  getting: { default: () => ({ show: false, type: '' }) },
  
  // Therapy-specific data
  counsellor: { default: null },
  counsellors: { default: () => [] },
  pendingRequest: { default: null },
  request: { default: () => ({ responding: false, status: null }) },
  pendingMembershipRequest: { default: null },
  membershipRequest: { default: () => ({ responding: false, status: null }) },
  counsellorLinks: { default: () => ({ page: 1, data: [] }) },
  memberLinks: { default: () => ({ page: 1, data: [] }) },
  linkInvitation: { default: null },
  // SCRUM-73: the viewer left this group; formerMemberView -- and it is private, so only the
  // "you left" box shows.
  isFormerMember: { type: Boolean, default: false },
  formerMemberView: { type: Boolean, default: false },
  // SCRUM-501: the page is a counsellor's preview of a private therapy open to offers (the offer-preview slot).
  offerPreview: { type: Boolean, default: false },
  pendingSessionScheduleProposal: { default: null },
  scheduleProposalRequest: { default: () => ({ responding: false }) },
})

// SCRUM-491 (the user's decision): an administrator who isn't in the therapy gets its actions panel with only
// "delete" (EnsureCanUpdateTherapyAction lets administrators delete either kind of therapy). SCRUM-587: the server says
// whether this viewer acts as an administrator here (viewerActsAsAdmin) -- never one who is its client, a member (former
// ones too) or a guardian of one.
const computedIsAdminViewer = computed(() => !!props.computedTherapy?.viewerActsAsAdmin)

// SCRUM-525: the empty sessions/topics/discussions cards' next step -- the header's own actions (the same gates as
// TherapyActions.vue), so a card only offers what the header does.
const emptyActions = computed(() => emptyListActions(therapyActions({
  therapyType: props.therapyType,
  therapy: props.computedTherapy,
  isUser: props.computedIsUser,
  isCounsellor: props.computedIsCounsellor,
  isParticipant: props.computedIsParticipant,
  isAdminViewer: computedIsAdminViewer.value,
  isInSession: props.computedIsInSession,
  signedIn: !!usePage().props.auth.user,
  viewerIsCounsellor: !!usePage().props.auth.user?.counsellor,
  activeSession: props.activeSession,
  pendingSessionScheduleProposal: props.pendingSessionScheduleProposal,
  counsellor: props.counsellor,
  counsellors: props.counsellors,
  pendingRequest: props.pendingRequest,
  pendingMembershipRequest: props.pendingMembershipRequest,
  linkInvitation: props.linkInvitation,
})))

// SCRUM-515: the header's status chip (Support/therapyActions.js therapyState): ended, paused (a missing guardian:
// SCRUM-288), waiting for a counsellor, or active.
const stateKey = computed(() => therapyState({
  therapyType: props.therapyType,
  therapy: props.computedTherapy,
  counsellor: props.counsellor,
  counsellors: props.counsellors,
}))
const therapyStateLabel = computed(() => ({
  ended: t('therapy.page.status.ended'),
  paused: t('therapy.page.status.paused'),
  waiting: t('therapy.page.status.waiting'),
  active: t('therapy.page.status.active'),
})[stateKey.value])
const STATUS_CHIP = {
  active: 'bg-green-50 text-green-800',
  paused: 'bg-amber-50 text-amber-900',
  waiting: 'bg-sky-50 text-sky-800',
  ended: 'bg-gray-100 text-gray-800',
}
const STATUS_DOT = {
  active: 'bg-green-600',
  paused: 'bg-amber-500',
  waiting: 'bg-sky-500',
  ended: 'bg-gray-400',
}

defineEmits([
  'handle-session-topic-update',
  'handle-session-topic-delete',
  'get-discussions',
  'handle-discussion-update',
  'handle-discussion-delete',
  'clicked-response',
  'clicked-join-group',
  'clicked-membership-response',
  'clicked-leave-group',
  'create-link',
  'get-links',
  'link-updated',
  'link-deleted',
  'clicked-report',
  'clicked-create-session',
  'clicked-create-discussion',
  'clicked-end-therapy',
  'clicked-update',
  'clicked-delete',
  'clicked-propose-schedule',
  'clicked-schedule-response',
  'clicked-schedule-counter-offer',
  'clicked-assistance-request',
  'clicked-go-to-chat',
])
</script>