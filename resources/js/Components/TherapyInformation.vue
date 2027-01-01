<template>
  <!-- SCRUM-515: "About this therapy" -- collapsible sections instead of the old tab bar (which scrolled sideways and
       stuck to the top). Each section's content renders only while it's open, as each tab's did only while active. -->
  <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 mt-4 sm:mt-6">
    <!-- The guided tour's empty anchor (it mounts into its target). -->
    <div id="therapy-info-id" class="relative"></div>
    <Card as="section" :padded="false" aria-labelledby="therapy-info-title">
      <h2 id="therapy-info-title" class="px-4 pt-4 pb-2 text-lg font-medium text-gray-900 sm:px-6 sm:pt-6">
        {{ therapyType === 'group' ? t('therapy.page.sections.group_title') : t('therapy.page.sections.title') }}
      </h2>
      <div class="divide-y divide-gray-200 border-t border-gray-200">
        <!-- Background Story / About -->
        <DisclosureSection v-model:open="open.therapy_background_story" :title="therapyType === 'group' ? t('therapy.page.sections.about') : t('therapy.page.sections.story')">
          <div
            id="therapy_background_story"
            class="max-h-[500px] overflow-y-auto whitespace-pre-line break-words text-sm"
            :class="backgroundContent ? 'text-gray-700' : 'text-gray-600'"
          >
            {{ backgroundContent || (therapyType === 'group' ? 'nothing said about therapy' : 'no background story') }}
          </div>
        </DisclosureSection>

        <!-- Participants -->
        <DisclosureSection v-model:open="open.therapy_participants" :title="t('therapy.page.sections.participants')">
          <div class="w-full space-y-4 sm:space-y-6" id="therapy_participants">
            <!-- Counsellors Section -->
            <div class="w-full">
              <h4 class="text-sm font-semibold text-gray-900">
                {{ therapyType === 'group' ? t('therapy.page.participants.counsellors') : t('therapy.page.participants.counsellor') }}
              </h4>
        
              <!-- Individual Therapy Counsellor -->
              <template v-if="therapyType === 'individual'">
                <!-- SCRUM-606: a compact row, not a large card. -->
                <div v-if="counsellor" class="my-3 grid gap-2 sm:grid-cols-2">
                  <ParticipantRow
                    :name="counsellorName(counsellor)"
                    :username="counsellor.deleted ? '' : (counsellor.username ?? '')"
                    :avatar="counsellor.avatar ?? ''"
                    :href="!computedIsCounsellor && !counsellor.deleted && counsellor.id ? route('counsellor.show', { counsellorId: counsellor.id }) : ''"
                  >
                    <CounsellorVerificationBadge v-if="counsellor.verification && !counsellor.deleted" class="mt-1 w-fit" :verification="counsellor.verification" />
                  </ParticipantRow>
                </div>
                <div v-else-if="pendingRequest" class="relative">
                  <FormLoader :show="request.responding" :text="'responding'" />
                  <div
                    class="text-center text-sm text-gray-600 w-full"
                    v-if="
                      pendingRequest.from?.isCounsellor &&
                      pendingRequest.from?.userId == $page.props.auth.user?.id
                    "
                  >
                    your offer to help is waiting for the client.
                  </div>

                  <template v-else>
                    <div class="text-center text-sm text-gray-600 w-full">
                      you have a pending request to assist.
                    </div>

                    <div
                      class="flex flex-wrap justify-end items-center gap-2 p-2"
                    >
                      <PrimaryButton
                        :disabled="request.responding"
                        @click="$emit('clicked-response', 'accepted')"
                        class="shrink-0"
                        >accept</PrimaryButton
                      >
                      <DangerButton
                        :disabled="request.responding"
                        @click="$emit('clicked-response', 'rejected')"
                        class="shrink-0"
                        >reject</DangerButton
                      >
                    </div>
                  </template>
                </div>
                <div v-else class="my-3 flex justify-center items-start flex-col">
                  <PrimaryButton
                    @click="$emit('clicked-assistance-request')"
                    v-if="computedCanParticipate && therapy.status !== 'ENDED'"
                    >{{
                      !computedIsUser ? "offer to help" : "find a counsellor"
                    }}</PrimaryButton
                  >
                  <div class="mt-2 text-sm text-center p-2 text-gray-600">
                    no counsellor yet
                  </div>
                </div>
              </template>

              <!-- Group Therapy Counsellors -->
              <template v-else>
                <ul v-if="counsellors.length" class="my-3 grid gap-2 sm:grid-cols-2">
                  <li v-for="(counsellor, idx) in counsellors" :key="counsellor.id ?? idx" class="min-w-0">
                  <ParticipantRow
                    :name="counsellorName(counsellor)"
                    :username="counsellor.deleted ? '' : (counsellor.username ?? '')"
                    :avatar="counsellor.avatar ?? ''"
                    :href="!computedIsCounsellor && !counsellor.deleted && counsellor.id ? route('counsellor.show', { counsellorId: counsellor.id }) : ''"
                  >
                    <CounsellorVerificationBadge v-if="counsellor.verification && !counsellor.deleted" class="mt-1 w-fit" :verification="counsellor.verification" />
                  </ParticipantRow>
                  </li>
                </ul>
                <div v-else class="mt-2 text-sm p-2 text-gray-600">no counsellors yet</div>
                <!-- SCRUM-389: while the group has a free counsellor place -- its creator invites
                     counsellors, another counsellor offers to help (the creator accepts). -->
                <div
                  v-if="therapy.viewer?.action === 'offerSent'"
                  class="my-2 text-sm text-gray-600"
                >Your offer to help is waiting for the group's creator.</div>
                <div
                  v-else-if="therapy.viewer?.action === 'invited'"
                  class="my-2 text-sm text-gray-600"
                >You've been invited to help with this group. Accept it from your requests.</div>
                <div v-else-if="computedCanOfferOrInvite" class="my-2">
                  <PrimaryButton @click="$emit('clicked-assistance-request')">
                    {{ computedIsUser ? "find a counsellor" : "offer to help" }}
                  </PrimaryButton>
                </div>
              </template>
            </div>

            <!-- User/Creator Section -->
            <div class="w-full">
              <h4 class="text-sm font-semibold text-gray-900">
                {{ therapyType === 'group' ? t('therapy.page.participants.creator') : t('therapy.page.participants.client') }}
              </h4>
              <!-- SCRUM-606: a compact row, not a grey slab. "Member" (SCRUM-602) and anonymous people have no id: a plain
                   avatar and no username. -->
              <div class="my-3 grid gap-2 sm:grid-cols-2">
                <ParticipantRow
                  v-if="therapyType === 'individual' || userToShow.isUser"
                  :name="userToShow.fullName ?? ''"
                  :username="userToShow.id ? (userToShow.username ?? '') : ''"
                />
                <ParticipantRow
                  v-else
                    :name="counsellorName(userToShow)"
                    :username="userToShow.deleted ? '' : (userToShow.username ?? '')"
                    :avatar="userToShow.avatar ?? ''"
                    :href="!computedIsCounsellor && !userToShow.deleted && userToShow.id ? route('counsellor.show', { counsellorId: userToShow.id }) : ''"
                  >
                    <CounsellorVerificationBadge v-if="userToShow.verification && !userToShow.deleted" class="mt-1 w-fit" :verification="userToShow.verification" />
                  </ParticipantRow>
              </div>
            </div>

            <!-- Membership Section (group therapy join flow, SCRUM-72) -->
            <div v-if="therapyType === 'group'" class="w-full">
              <div class="flex justify-between items-baseline">
                <h4 class="text-sm font-semibold text-gray-900">Membership</h4>
                <div v-if="therapy.membersCount != null" class="text-sm text-gray-500">
                  {{ therapy.membersCount }} of {{ therapy.maxUsers }} {{ therapy.maxUsers == 1 ? 'member' : 'members' }}
                </div>
              </div>

              <div class="my-3 relative">
                <!-- The creator, viewing a request someone else sent to join -->
                <template v-if="computedIsUser && pendingMembershipRequest">
                  <FormLoader :show="membershipRequest.responding" :text="'responding'" />

                  <div class="text-center text-sm text-gray-600 w-full">
                    someone has requested to join this group therapy.
                  </div>

                  <div class="flex flex-wrap justify-end items-center gap-2 p-2">
                    <PrimaryButton
                      :disabled="membershipRequest.responding"
                      @click="$emit('clicked-membership-response', 'accepted')"
                      class="shrink-0"
                      >accept</PrimaryButton
                    >
                    <DangerButton
                      :disabled="membershipRequest.responding"
                      @click="$emit('clicked-membership-response', 'rejected')"
                      class="shrink-0"
                      >reject</DangerButton
                    >
                  </div>
                </template>

                <!-- An ordinary member: they may leave (SCRUM-73) -->
                <!-- SCRUM-515: leaving is in the header's "More" menu (with its confirmation). -->
                <template v-else-if="therapy.isMember">
                  <div class="text-sm text-center text-gray-600 w-full">
                    you are a member of this group therapy.
                  </div>
                  <p v-if="therapy.status !== 'ENDED'" class="mt-2 text-sm text-center text-gray-600">{{ t('therapy.page.member_leave_hint') }}</p>
                </template>

                <!-- The creator or a counsellor, with no pending request to respond to -->
                <template v-else-if="computedIsParticipant">
                  <div class="text-sm text-center text-gray-600 w-full">
                    {{ computedIsUser ? 'you created this group therapy.' : 'you are a counsellor of this group therapy.' }}
                  </div>
                </template>

                <!-- Opened from a member invitation link (SCRUM-383) -->
                <template v-else-if="linkInvitation">
                  <div class="text-center text-sm text-gray-700 w-full">
                    you have been invited to join this group therapy.
                  </div>
                  <div class="flex justify-center mt-3">
                    <PrimaryButton @click="$emit('clicked-join-group', { invitation: linkInvitation.uuid })">join group</PrimaryButton>
                  </div>
                </template>

                <!-- Own pending join request -->
                <template v-else-if="pendingMembershipRequest">
                  <FormLoader :show="membershipRequest.responding" :text="'responding'" />

                  <div class="text-center text-sm text-gray-600 w-full">
                    your request to join this group therapy is pending approval.
                  </div>
                </template>

                <!-- Not a member, nothing pending -->
                <template v-else-if="therapy.status !== 'ENDED'">
                  <div class="flex justify-center">
                    <PrimaryButton @click="$emit('clicked-join-group')">join group</PrimaryButton>
                  </div>
                </template>

                <template v-else>
                  <div class="text-sm text-center text-gray-600 w-full">
                    this group therapy has ended.
                  </div>
                </template>
              </div>
            </div>

            <!-- Invitation links (SCRUM-383): counsellors, and for a group, members -->
            <TherapyLinksPanel
              v-if="shouldShowCounsellorLinks"
              :title="t('therapy.links.counsellor_title')"
              :description="therapyType === 'group' ? t('therapy.links.counsellor_help_group') : t('therapy.links.counsellor_help')"
              :empty-text="t('therapy.links.counsellor_empty')"
              :links="counsellorLinks"
              :busy="getting.show && ['links counsellor', 'create link counsellor'].includes(getting.type)"
              :busy-text="getting.type == 'create link counsellor' ? t('therapy.links.creating') : t('therapy.links.loading')"
              :creating="getting.show && getting.type == 'create link counsellor'"
              @create="$emit('create-link', 'counsellor')"
              @more="$emit('get-links', 'counsellor')"
              @updated="(idx, link) => $emit('link-updated', 'counsellor', idx, link)"
              @deleted="(idx) => $emit('link-deleted', 'counsellor', idx)"
            />

            <TherapyLinksPanel
              v-if="shouldShowMemberLinks"
              :title="t('therapy.links.member_title')"
              :description="t('therapy.links.member_help')"
              :empty-text="t('therapy.links.member_empty')"
              :links="memberLinks"
              :busy="getting.show && ['links member', 'create link member'].includes(getting.type)"
              :busy-text="getting.type == 'create link member' ? t('therapy.links.creating') : t('therapy.links.loading')"
              :creating="getting.show && getting.type == 'create link member'"
              @create="$emit('create-link', 'member')"
              @more="$emit('get-links', 'member')"
              @updated="(idx, link) => $emit('link-updated', 'member', idx, link)"
              @deleted="(idx) => $emit('link-deleted', 'member', idx)"
            />
          </div>
        </DisclosureSection>

        <DisclosureSection v-model:open="open.therapy_details" :title="t('therapy.page.sections.details')">
          <TherapyDetails :therapy="therapy" :therapy-type="therapyType" />
        </DisclosureSection>

        <DisclosureSection v-if="therapy.paymentType == 'PAID'" v-model:open="open.therapy_payment_details" :title="t('therapy.page.sections.payment')">
          <TherapyPaymentDetails
            :therapy="therapy"
            :therapy-type="therapyType"
            :computed-is-participant="computedIsParticipant"
            :computed-is-counsellor="computedIsCounsellor"
          />
        </DisclosureSection>

        <!-- TT-3.1e-f/SCRUM-285: TherapyResource's own videoConsent field is already null unless this therapy actually
             has a minor client (GroupTherapy never gets the field). -->
        <DisclosureSection v-if="therapy.videoConsent" v-model:open="open.therapy_video_consent" :title="t('therapy.page.sections.video_consent')">
          <VideoConsentPanel :therapy="therapy" :is-counsellor="computedIsCounsellor" />
        </DisclosureSection>

        <DisclosureSection v-model:open="open.therapy_other_details" :title="t('therapy.page.sections.other_details')">
          <TherapyOtherDetails :therapy="therapy" :therapy-type="therapyType" />
        </DisclosureSection>

        <DisclosureSection v-model:open="open.therapy_stats" :title="t('therapy.page.sections.stats')">
          <TherapyStats :therapy="therapy" />
        </DisclosureSection>

        <!-- Participants open the chat from the header's "Open chat"; this is for everyone else who may read it. -->
        <DisclosureSection v-if="!computedIsParticipant" v-model:open="open.chat_history" :title="t('therapy.page.sections.chat_history')">
          <slot name="therapy-component" />
        </DisclosureSection>
      </div>
    </Card>
  </div>
</template>

<script setup>
import { computed, reactive } from 'vue'
import Card from '@/Components/Card.vue'
import DisclosureSection from '@/Components/DisclosureSection.vue'
import { t } from '@/Support/i18n'
import ParticipantRow from '@/Components/ParticipantRow.vue'
import CounsellorVerificationBadge from '@/Components/CounsellorVerificationBadge.vue'
import TherapyLinksPanel from '@/Components/TherapyLinksPanel.vue'
import PrimaryButton from '@/Components/PrimaryButton.vue'
import DangerButton from '@/Components/DangerButton.vue'
import FormLoader from '@/Components/FormLoader.vue'
import TherapyDetails from '@/Components/TherapyDetails.vue'
import TherapyPaymentDetails from '@/Components/TherapyPaymentDetails.vue'
import TherapyOtherDetails from '@/Components/TherapyOtherDetails.vue'
import TherapyStats from '@/Components/TherapyStats.vue'
import VideoConsentPanel from '@/Components/VideoConsentPanel.vue'

const props = defineProps({
  therapy: { default: null },
  therapyType: { type: String, default: 'individual' },
  counsellor: { default: null },
  counsellors: { default: () => [] },
  pendingRequest: { default: null },
  request: { default: () => ({ responding: false, status: null }) },
  pendingMembershipRequest: { default: null },
  membershipRequest: { default: () => ({ responding: false, status: null }) },
  getting: { default: () => ({ show: false, type: '' }) },
  counsellorLinks: { default: () => ({ page: 1, data: [] }) },
  memberLinks: { default: () => ({ page: 1, data: [] }) },
  linkInvitation: { default: null },
  computedIsUser: { type: Boolean, default: false },
  computedIsCounsellor: { type: Boolean, default: false },
  computedCanParticipate: { type: Boolean, default: false },
  computedIsParticipant: { type: Boolean, default: false },
})

// SCRUM-389: a group with a free counsellor place, for its creator or a counsellor who isn't on it.
// From the server (GroupTherapyResource): the creator while the group can take a counsellor, or a
// counsellor whose card would offer to help (ResolveTherapyCardStateAction).
const computedCanOfferOrInvite = computed(() => {
  if (props.therapyType !== 'group') return false
  if (props.computedIsUser) return !!props.therapy?.canTakeCounsellor

  return props.therapy?.viewer?.action === 'offer'
})

// Which sections are open. The story is open to begin with, as its tab was. SCRUM-383 QA: someone opening a member
// invitation starts on Participants instead, where the invitation and its "join group" button are.
const openOnInvitation = props.therapyType === 'group' && !!props.linkInvitation && !props.computedIsParticipant
const open = reactive({
  therapy_background_story: !openOnInvitation,
  therapy_participants: openOnInvitation,
  therapy_details: false,
  therapy_payment_details: false,
  therapy_video_consent: false,
  therapy_other_details: false,
  therapy_stats: false,
  chat_history: false,
})

// SCRUM-606: a counsellor's row name ("deleted" when their profile is gone).
function counsellorName(counsellor) {
  return counsellor?.deleted ? t('counsellors.directory.deleted') : (counsellor?.name ?? '')
}

const backgroundContent = computed(() => {
  return props.therapyType === 'group' 
    ? props.therapy.about 
    : props.therapy.backgroundStory
})

const userToShow = computed(() => {
  return props.therapyType === 'group' 
    ? props.therapy.addedby 
    : props.therapy.user
})

const shouldShowCounsellorLinks = computed(() => {
  if (props.therapyType === 'group') {
    const active = props.therapy.activeCounsellorIds?.length ?? 0
    return props.computedIsUser && props.therapy.status !== 'ENDED' && active < (props.therapy.maxCounsellors ?? 1)
  }
  return props.computedIsUser && !props.counsellor
})

// SCRUM-383: the creator invites members while the group is running and has room.
const shouldShowMemberLinks = computed(() => {
  return props.therapyType === 'group' && props.computedIsUser && props.therapy.status !== 'ENDED'
})

defineEmits([
  'clicked-response',
  'clicked-assistance-request',
  'clicked-join-group',
  'clicked-membership-response',
  'create-link',
  'get-links',
  'link-updated',
  'link-deleted',
])
</script>
