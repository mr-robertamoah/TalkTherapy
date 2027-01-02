<script setup>
import { Head, router, useForm, usePage } from '@inertiajs/vue3'
import { computed, ref, watch, watchEffect } from 'vue'
import { default as _ } from 'lodash'

import BaseTherapyLayout from '@/Components/BaseTherapyLayout.vue'
import MiniModal from '@/Components/MiniModal.vue'
import JoinGroupTherapyModal from '@/Components/JoinGroupTherapyModal.vue'
import { offerToHelp, refusalMessage } from '@/Composables/useOfferToHelp'
import Alert from '@/Components/Alert.vue'
import FormLoader from '@/Components/FormLoader.vue'
import PrimaryButton from '@/Components/PrimaryButton.vue'
import WarningButton from '@/Components/WarningButton.vue'
import SecondaryButton from '@/Components/SecondaryButton.vue'
import ConfirmDialog from '@/Components/ConfirmDialog.vue'
import TextInput from '@/Components/TextInput.vue'
import TextBox from '@/Components/TextBox.vue'
import InputLabel from '@/Components/InputLabel.vue'
import InputError from '@/Components/InputError.vue'
import CounsellorComponent from '@/Components/CounsellorComponent.vue'
import UserComponent from '@/Components/UserComponent.vue'
import CreateReportModal from '@/Components/CreateReportModal.vue'
import IndividualTherapyFormModal from '@/Components/IndividualTherapyFormModal.vue'
import GroupTherapyFormModal from '@/Components/GroupTherapyFormModal.vue'
import SessionFormModal from '@/Components/SessionFormModal.vue'
import DiscussionFormModal from '@/Components/DiscussionFormModal.vue'
import DiscussionModal from '@/Components/DiscussionModal.vue'
import ProposeSessionScheduleModal from '@/Components/ProposeSessionScheduleModal.vue'
import SessionScheduleCounterOfferModal from '@/Components/SessionScheduleCounterOfferModal.vue'
import SessionAttendanceSection from '@/Components/SessionAttendanceSection.vue'
import SessionRecordingsCard from '@/Components/SessionRecordingsCard.vue'
import TherapyOfferPreview from '@/Components/OpenToOffers/TherapyOfferPreview.vue'
import GuardianOffersPanel from '@/Components/OpenToOffers/GuardianOffersPanel.vue'
import Checkbox from '@/Components/Checkbox.vue'
import SessionStatusBar from '@/Components/SessionStatusBar.vue'
import SessionModal from '@/Components/SessionModal.vue'
import useLinkedSession from '@/Composables/useLinkedSession'
import { t } from '@/Support/i18n'
import { sessionActionGates, sessionBarLayout } from '@/Support/sessionStatus'
import { followServerItem } from '@/Composables/followServerItem'
import useNow from '@/Composables/useNow'
import useFormat from '@/Composables/useFormat'

import useTherapyState from '@/Composables/useTherapyState'
import useModal from '@/Composables/useModal'
import useAlert from '@/Composables/useAlert'
import useAuth from '@/Composables/useAuth'
import useAppLink from '@/Composables/useAppLink'
import useEnums from '@/Composables/useEnums'
import usePayment from '@/Composables/usePayment'
import OrganisationPaysChoice from '@/Components/OrganisationPaysChoice.vue'
import { organisationChargeAlert, sessionCoverRefusalText } from '@/Support/organisationPays.js'
import useConfirm, { failureMessage } from '@/Composables/useConfirm'
import { askDisputeSession as askDisputeSessionDialog } from '@/Composables/useSessionDispute'

const { modalData, showModal, closeModal } = useModal()
// SCRUM-591: a therapy's price is kept in major units.
const { formatMoneyMajor } = useFormat()
// SCRUM-538: why deleting, ending or leaving the therapy failed -- shown in its (still open) dialog; cleared whenever
// another dialog opens or it closes.
const therapyDialogError = ref('')
// SCRUM-583: the refusal's code -- `contact_support` adds a "Contact support" link under the dialog's error.
const therapyDialogErrorCode = ref(null)
watch(() => modalData.value.type, () => { therapyDialogError.value = ''; therapyDialogErrorCode.value = null })
// SCRUM-513: abandoning the active session is asked first (ending the therapy has its own dialog below).
const { dialog: confirmDialog, ask, confirm, cancel } = useConfirm()
const { RequestTypeEnum } = useEnums()
const { goToLogin } = useAuth()
const { createLink, getlinks } = useAppLink()
const {
  alertData,
  clearAlertData,
  setAlertData,
  setSuccessAlertData,
  setFailedAlertData,
} = useAlert()

const props = defineProps({
  therapy: { default: null },
  therapyType: { type: String, default: 'individual' },
  recentSessions: { default: null },
  recentTopics: { default: null },
  pendingRequest: { default: null },
  pendingMembershipRequest: { default: null },
  pendingSessionScheduleProposal: { default: null },
  // SCRUM-383: opened from a member invitation link the viewer may use -- { uuid }.
  linkInvitation: { default: null },
  // SCRUM-73/383: why the server sent only a preview of a private group ('invitation' |
  // 'former_member'), and whether the viewer left this group. SCRUM-501: 'offer' -- a counsellor's
  // preview of a private individual therapy open to offers.
  preview: { default: null },
  isFormerMember: { type: Boolean, default: false },
  // SCRUM-491: decided by the server (an administrator the therapy doesn't involve, guardians included).
  canDeleteRecordingsNow: { type: Boolean, default: false },
  // SCRUM-493 (TT-3.4f): the session recordings this person may play (TherapyController; empty for anyone else).
  sessionRecordings: { type: Array, default: () => [] },
})

// Initialize therapy state
const therapyRef = ref(props.therapy)
// SCRUM-379: an update redirects back and Inertia hands this page a fresh `therapy` prop, but the ref
// kept the copy from the first load, so the edit forms reopened with stale values (a group just made
// anonymous showed "Stay anonymous" unchecked, and saving again could turn it off).
watch(() => props.therapy, (therapy) => { therapyRef.value = therapy })
const {
  activeSession,
  activeDiscussion,
  recentSessions,
  recentTopics,
  discussions,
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
  leaveGroupPage,
  updateSessionOrTopic,
  deleteSessionOrTopic,
  addSessionOrTopic,
} = useTherapyState(therapyRef, props.therapyType, { setSuccessAlertData, setAlertData, onMembershipChanged: refreshMemberLinks })

// SCRUM-383 QA: a join through a member link used that link -- the creator's link panels (shown
// only to them) are fetched again from page 1, so the used link no longer shows as active.
function refreshMemberLinks() {
  if (props.therapyType !== 'group' || !shouldGetCounsellorLinks()) return
  getTherapyLinks('member', { fresh: true })
  getTherapyLinks('counsellor', { fresh: true })
}

const {
  initiating: payInitiating,
  requestingRefund,
  transactionStatus,
  statusBannerType,
  statusBannerMessage,
  dismissStatus,
  canPayForSession,
  canRequestRefund,
  isOrgRetainerCovered,
  payForSession,
  requestRefund,
  paymentStatusLabel,
  isRetryStatus,
  viewerScopedPaymentStatus,
  organisationCoverFor,
  paymentWaitsForCounsellor,
} = usePayment(therapyRef, props.therapyType)

// UI state
const loader = ref({ show: false, type: "" })
const sessionActionRunning = ref("")
const request = ref({ responding: false, status: null })
const membershipRequest = ref({ responding: false, status: null })
const scheduleProposalRequest = ref({ responding: false })
const scheduleCounterOfferRequest = ref(null)
// SCRUM-383: the invitation link uuid when "join" was opened from a member invitation.
const joinInvitation = ref(null)
const counsellorSearch = ref("")
const newSession = ref(null)
const counsellor = ref(null)
const counsellors = ref([])
// SCRUM-383: invitation links by kind -- counsellors (both therapy types) and a group's members.
const therapyLinks = ref({
  counsellor: { page: 1, data: [] },
  member: { page: 1, data: [] },
})
const currentUpdatedSessionOrTopic = ref(null)
const getting = ref({ show: false, type: "" })
const currentDeletedSessionOrTopic = ref(null)
const searchedCounsellors = ref([])
const selectedCounsellors = ref([])
const page = ref(1)
const therapyForm = useForm({})
// SCRUM-491: an administrator deleting an individual therapy may also have its session recordings deleted at once,
// even under an open complaint (the server ignores the flag from anyone else).
const deleteForm = useForm({ deleteRecordingsNow: false })
const computedCanDeleteRecordingsNow = computed(() => props.therapyType === 'individual' && props.canDeleteRecordingsNow)
// Review L2: never carried over -- unticked whenever the delete dialog opens or closes.
watch(() => modalData.value.show && modalData.value.type === 'delete', () => deleteForm.reset())

// Computed properties
// SCRUM-510: the assistance dialog's heading.
const therapyActionTitle = computed(() => (computedIsUser.value ? t('therapy.assistance.title_find') : t('therapy.assistance.title_offer')))
// SCRUM-525: the browser tab's title.
const headTitle = computed(() => {
  const name = computedTherapy.value?.name
  if (props.therapyType === 'group') return name ? t('therapy.head.group_title', { name }) : t('therapy.head.untitled_group')

  return name ? t('therapy.head.title', { name }) : t('therapy.head.untitled')
})
const computedCanParticipate = computed(() => {
  const user = usePage().props.auth.user
  // `user?.id &&`: a masked client has a null id (SCRUM-345), and a guest's undefined == null.
  if ((user?.id && user.id == computedTherapy.value.user?.id) || user?.counsellor) return true
  return false
})

// SCRUM-73 QA: joining a group that needs approval sends its creator a request (unless invited).
// (An invitation joins straight away -- JoinGroupTherapyModal decides that.)
const joinNeedsApproval = computed(() => !computedTherapy.value?.allowAnyone)

// Watchers
// A new search starts again from its first page (QA, SCRUM-392: it used to ask for the next page of
// the old search).
watch(() => counsellorSearch.value, () => {
  if (!counsellorSearch.value) return
  page.value = 1
  debouncedGetCounsellors()
})

// One-time payment status banner, on return from Paystack's checkout (transactionStatus is a
// flash value -- dismissStatus() prevents it resurfacing on a later action within this same visit).
watchEffect(() => {
  if (!transactionStatus.value) return

  if (statusBannerType.value === 'success') {
    setSuccessAlertData({ message: statusBannerMessage.value, time: 8000 })
  } else {
    setFailedAlertData({ message: statusBannerMessage.value, time: 8000 })
  }
  dismissStatus()
})

watchEffect(() => {
  if (props.therapy?.id || props.therapy?.data?.id) {
    waitForAlert()
    
    if (props.therapyType === 'individual') {
      counsellor.value = props.therapy.data
        ? props.therapy.data.counsellor
        : props.therapy.counsellor
    } else {
      counsellors.value = props.therapy.data
        ? props.therapy.data.counsellors
        : props.therapy.counsellors
    }
  }
})

// SCRUM-521 (UI-12): opened from the calendar with ?session=<id> -- that session's details open here (not for a preview).
const { linkedSession, unavailable: linkedSessionUnavailable, closeLinkedSession } = useLinkedSession({
  therapyId: () => computedTherapy.value?.id,
  therapyType: () => props.therapyType,
  enabled: () => !props.preview && !computedTherapy.value?.isPreview,
})
watch(linkedSessionUnavailable, (unavailable) => {
  if (unavailable) setFailedAlertData({ message: t('calendar.linked_session_unavailable'), time: 6000 })
})

// SCRUM-539: only when the server's copy changes (a load or a reload) -- never re-run by the page's own updates, which
// put the stale copy back over a session the viewer had just ended (Composables/followServerItem.js).
followServerItem(() => props.therapy?.activeSession, activeSession, startTimer)
followServerItem(() => props.therapy?.activeDiscussion, activeDiscussion, startTimer)

watchEffect(() => {
  if (props.recentSessions?.data?.length)
    recentSessions.value = [...props.recentSessions.data]
  if (props.recentSessions?.length) 
    recentSessions.value = [...props.recentSessions]
})

watchEffect(() => {
  if (props.recentTopics?.data?.length) 
    recentTopics.value = [...props.recentTopics.data]
  if (props.recentTopics?.length) 
    recentTopics.value = [...props.recentTopics]
})

// Once per therapy, not on every change of the page's state: inside a watchEffect, the fetches
// below read their own paging state, so the first response re-ran them and the second page-1 fetch
// appended duplicates (QA). SCRUM-73/383: a preview (a former member, or an invitation to a private
// group) has no links, discussions or channel.
watch(
  () => computedTherapy.value?.id,
  (therapyId) => {
    const currentTherapy = computedTherapy.value
    const user = usePage().props.auth.user

    if (!user?.id || !therapyId || currentTherapy.isPreview) return

    // The creator's (or client's) invitation links
    if (shouldGetCounsellorLinks()) getTherapyLinks('counsellor', { fresh: true })
    if (props.therapyType === 'group' && shouldGetCounsellorLinks()) getTherapyLinks('member', { fresh: true })

    // Get discussions for counsellors
    if (user?.counsellor) getDiscussions(currentTherapy)

    if (listening.value) return
    listening.value = true
    listenToTherapy(currentTherapy)
  },
  { immediate: true }
)

// Helper functions
function shouldGetCounsellorLinks() {
  const user = usePage().props.auth.user
  const currentTherapy = computedTherapy.value
  
  if (props.therapyType === 'individual') {
    return !currentTherapy.counsellor && !!user?.id && user.id == currentTherapy.user?.id
  } else {
    return (
      (!!user?.id && user.id == currentTherapy.addedby?.id && currentTherapy.addedby.isUser) ||
      (!!user?.id && user.id == currentTherapy.addedby?.userId && currentTherapy.addedby.isCounsellor)
    )
  }
}

// SCRUM-514: the active session's actions -- one set of gates for its status bar and its details dialog, against the
// page's one wall clock (the bar reads the same).
const now = useNow()
const sessionGates = computed(() => sessionActionGates({
  session: activeSession.value,
  userId: userId.value,
  now: now.value,
  isParticipant: computedIsParticipant.value,
  accessPaused: !!(computedTherapy.value?.viewerAccessPaused || computedTherapy.value?.clientAccessPaused),
  therapyType: props.therapyType,
}))

// The session bar: start or end it when that's due, otherwise "Open chat" for an online session (as its dialog's
// "Open chat" button); the menu has its details and the rest. Ending and abandoning are asked first.
const sessionBar = computed(() => sessionBarLayout(sessionGates.value, {
  fallback: activeSession.value?.type === 'ONLINE' ? { key: 'chat', label: t('therapy.status_bar.actions.open_chat') } : null,
  details: { key: 'details', label: t('therapy.status_bar.actions.session_details') },
  labels: {
    start: t('therapy.status_bar.actions.start'),
    end: t('therapy.status_bar.actions.end'),
    abandon: t('therapy.status_bar.actions.abandon'),
    dispute: t('sessions.dispute.action'),
  },
}))

function sessionBarAction(key) {
  if (key === 'details') return showModal('have session')
  if (key === 'chat') return clickedGoToChat()
  if (key === 'start') return clickedStartSession()
  if (key === 'end') return askEndSession()
  if (key === 'abandon') return askAbandonSession()
  if (key === 'dispute') return askDisputeSession()
}

// SCRUM-558 (M5): "Something's wrong with this session" (useSessionDispute).
function askDisputeSession() {
  askDisputeSessionDialog({
    ask,
    t,
    session: activeSession.value,
    onSent: (data) => {
      updateSessionOrTopic(data.session)
      setSuccessAlertData({ message: data.message, time: 6000 })
    },
  })
}

// Review S1: once the other person has ended it, ending finalises it as held -- billed, and final.
function askEndSession() {
  ask(
    {
      title: t('therapy.status_bar.confirm_end.title'),
      message: t('therapy.status_bar.confirm_end.message'),
      confirmLabel: t('therapy.status_bar.confirm_end.confirm'),
      variant: 'warning',
    },
    () => clickedEndSession()
  )
}

function clickedGoToDiscussionChat() {
  router.get(route('discussions.chat', { discussionId: activeDiscussion.value.id }))
}

function clickedGoToChat() {
  const routeName = props.therapyType === 'individual' ? 'therapies.chat' : 'group.therapies.chat'
  const paramName = props.therapyType === 'individual' ? 'therapyId' : 'groupTherapyId'

  router.get(route(routeName, { [paramName]: computedTherapy.value?.id }))
}

function handleSessionTopicUpdate(item) {
  updateSessionOrTopic(item)
  currentUpdatedSessionOrTopic.value = item
}

function handleSessionTopicDelete(item) {
  deleteSessionOrTopic(item)
  currentDeletedSessionOrTopic.value = item
}



// API calls
async function waitForAlert() {
  if (isNotParticipant()) return

  await axios
    .post(route(`alert.wait`), {
      alertableType: props.therapyType === 'individual' ? "Therapy" : "GroupTherapy",
      alertableId: computedTherapy.value?.id,
    })
    .then((res) => {
    })
    .catch((err) => {
      console.error(err)
    })
}

function isNotParticipant() {
  // SCRUM-73/383 QA: the same participants the server accepts (isParticipant()). The old check read
  // `therapy.user`, which a group resource never sends -- so a preview (an invitation, a former
  // member) or anyone browsing a public group was taken for a participant and POST /api/alerts
  // answered 422.
  if (props.preview || computedTherapy.value?.isPreview || !userId.value) return true

  return !computedIsParticipant.value
}

async function getDiscussions(therapy) {
  if (!discussions.value.page) return

  setLoader("discussions")
  await axios
    .get(
      route("api.discussions", {
        page: discussions.value.page,
        counsellorId: usePage().props.auth.user?.counsellor?.id,
        forId: therapy.id,
        forType: props.therapyType === 'individual' ? "Therapy" : "GroupTherapy",
      })
    )
    .then((res) => {

      if (discussions.value.page == 1) discussions.value.data = []

      discussions.value.data = [...discussions.value.data, ...res.data.data]

      updateRefPage(res, discussions)
    })
    .catch((err) => {
      console.error(err)
      goToLogin(err)

      if (err.response?.data?.message) {
        setFailedAlertData({
          message: err.response.data.message,
          time: 10000,
        })
        return
      }

      setFailedAlertData({
        message: t('common.errors.try_later'),
        time: 5000,
      })
    })

  endLoader()
}

const debouncedGetCounsellors = _.debounce(() => {
  getCounsellors()
}, 500)

async function getCounsellors() {
  setLoader("counsellors")
  await axios
    .get(
      route("counsellors.request.get", { name: counsellorSearch.value, page: page.value })
    )
    .then((res) => {
      if (page.value > 1) {
        searchedCounsellors.value = [...searchedCounsellors.value, ...res.data.data]
        updatePage(res)
        return
      }

      searchedCounsellors.value = [...res.data.data]
      updatePage(res)
    })
    .catch((err) => {
      console.error(err)
      goToLogin(err)
    })

  endLoader()
}

// SCRUM-383: one pair of helpers for every invitation-link kind (see therapyLinks).
function linkTypeOf(kind) {
  if (kind === 'member') return 'GROUP_THERAPY_PARTICIPANT'
  return props.therapyType === 'individual' ? 'THERAPY_COUNSELLOR' : 'GROUP_THERAPY_COUNSELLOR'
}

async function createTherapyLink(kind) {
  setGetting(`create link ${kind}`)

  const link = await createLink({
    type: linkTypeOf(kind),
    addedbyId: usePage().props.auth.user?.id,
    addedbyType: "User",
    forId: computedTherapy.value?.id,
    forType: props.therapyType === 'individual' ? "Therapy" : "GroupTherapy",
  })

  clearGetting()
  if (!link) return

  therapyLinks.value[kind].data = [link, ...therapyLinks.value[kind].data]
}

// `fresh`: start again from page 1 (the page's first load of a therapy).
async function getTherapyLinks(kind, { fresh = false } = {}) {
  const links = therapyLinks.value[kind]
  if (fresh) links.page = 1
  if (!links.page) return
  setGetting(`links ${kind}`)

  const res = await getlinks({
    page: links.page,
    type: linkTypeOf(kind),
    forId: computedTherapy.value?.id,
    forType: props.therapyType === 'individual' ? "Therapy" : "GroupTherapy",
  })

  clearGetting()
  if (!res) return

  // Page 1 replaces the list, so a repeated first fetch never shows a link twice.
  links.data = links.page == 1 ? [...res.data.data] : [...links.data, ...res.data.data]
  links.page = res.data.links?.next ? links.page + 1 : 0
}

// SCRUM-383: the link panels tell the page what changed; the list lives here.
function linkUpdated(kind, idx, link) {
  if (link) therapyLinks.value[kind].data.splice(idx, 1, link)
}

function linkDeleted(kind, idx) {
  therapyLinks.value[kind].data.splice(idx, 1)
}

// Action handlers
function clickedReport() {
  showModal("report")
}

function clickedCreateSession() {
  showModal("create session")
}

function clickedCreateDiscussion() {
  showModal("create discussion")
}

function clickedEndTherapy() {
  showModal("end")
}

function clickedUpdate() {
  showModal("update")
}

function clickedDelete() {
  showModal("delete")
}

async function clickedResponse(response) {
  request.value.responding = true
  await axios
    .post(route("requests.respond", { requestId: props.pendingRequest.id }), { response })
    .then((res) => {

      request.value.status = res.data.request.status
      if (res.data.request?.status !== response.toUpperCase() && response == "accepted") {
        setSuccessAlertData({
          time: 5000,
          message:
            res.data.request.type == RequestTypeEnum.therapy
              ? t('therapy.alerts.another_counsellor')
              : "",
        })
        return
      }

      // SCRUM-389: the counsellor is `to` for an invitation, `from` for their own offer.
      if (res.data.request?.status == "ACCEPTED") {
        const joined = res.data.request.direction === 'offer' ? res.data.request.from : res.data.request.to
        if (props.therapyType === 'individual') {
          counsellor.value = joined
        } else {
          counsellors.value.push(joined)
        }
      }

      setSuccessAlertData({
        time: 5000,
        message: t('therapy.alerts.responded'),
      })
    })
    .catch((err) => {
      console.error(err)

      setFailedAlertData({
        time: 5000,
        message: (err.response?.status == 422 && (err.response?.data?.error ?? err.response?.data?.message)) || t('common.errors.generic'),
      })
    })
  request.value.responding = false
}

// Group therapy membership/join (SCRUM-72)
function clickedJoinGroup(options = null) {
  joinInvitation.value = options?.invitation ?? null
  showModal("join group")
}

// SCRUM-392: the shared JoinGroupTherapyModal does the joining (by link for an invitation); this
// tells the person and loads the page again -- from a preview (a former member rejoining) or an
// invitation the whole page, now as a member.
function joinedGroup({ joined }) {
  setSuccessAlertData({
    message: joined
      ? t('therapy.alerts.joined')
      : t('therapy.alerts.join_pending'),
    time: 4000,
  })

  const invited = !!joinInvitation.value
  closeModal()
  joinInvitation.value = null
  if (invited || props.preview) router.visit(route("group.therapies.get", { groupTherapyId: computedTherapy.value?.id }))
  else router.reload({ only: ["therapy", "pendingMembershipRequest"] })
}

// SCRUM-73: leaving a group, after the confirmation.
function clickedLeaveGroup() {
  showModal("leave group")
}

async function leaveGroupTherapy() {
  setLoader("leave group")

  await axios
    .post(route("api.group.therapies.leave", { groupTherapyId: computedTherapy.value?.id }))
    .then(() => {
      setSuccessAlertData({ message: t('therapy.alerts.left'), time: 4000 })
      closeModal()
      // Off the page and its channel -- once, whether this or the GroupTherapyLeftEvent broadcast
      // gets there first (useTherapyState).
      leaveGroupPage()
    })
    .catch((err) => {
      goToLogin(err)
      therapyDialogError.value = failureMessage(err)
      therapyDialogErrorCode.value = err.response?.data?.code ?? null
    })

  endLoader()
}

async function clickedMembershipResponse(response) {
  membershipRequest.value.responding = true

  await axios
    .post(route("requests.respond", { requestId: props.pendingMembershipRequest.id }), { response })
    .then((res) => {

      membershipRequest.value.status = res.data.request.status

      setSuccessAlertData({
        time: 5000,
        message: t('therapy.alerts.membership_responded'),
      })

      router.reload({ only: ["therapy", "pendingMembershipRequest"] })
    })
    .catch((err) => {
      console.error(err)

      setFailedAlertData({
        time: 5000,
        message: t('common.errors.generic'),
      })
    })

  membershipRequest.value.responding = false
}

// Session schedule proposal (SCRUM-208/TT-2.5c)
function clickedProposeSchedule() {
  showModal("propose schedule")
}

async function clickedScheduleResponse(response, reason) {
  scheduleProposalRequest.value.responding = true

  await axios
    .post(
      route("requests.respond", { requestId: props.pendingSessionScheduleProposal.id }),
      reason ? { response, reason } : { response }
    )
    .then((res) => {

      setSuccessAlertData({
        time: 5000,
        message:
          response === "accepted"
            ? t('therapy.alerts.proposal_accepted')
            : t('therapy.alerts.proposal_responded'),
      })

      router.reload({ only: ["therapy", "pendingSessionScheduleProposal", "recentSessions"] })
    })
    .catch((err) => {
      console.error(err)

      // requests.respond's failure shape uses an "error" key, not "message" (RequestController::respond()).
      setFailedAlertData({
        time: 5000,
        message: err.response?.data?.error ?? t('common.errors.generic'),
      })
    })

  scheduleProposalRequest.value.responding = false
}

function clickedScheduleCounterOffer() {
  scheduleCounterOfferRequest.value = props.pendingSessionScheduleProposal
}

function scheduleCounterOfferSent() {
  scheduleCounterOfferRequest.value = null
  router.reload({ only: ["pendingSessionScheduleProposal"] })
}

function scheduleProposalSent() {
  closeModal()
  router.reload({ only: ["pendingSessionScheduleProposal"] })
}

function handleScheduleModalAlert(alert) {
  if (alert.type === "success") {
    setSuccessAlertData({ message: alert.message, time: 5000 })
    return
  }
  setFailedAlertData({ message: alert.message, time: 5000 })
}

// Utility functions
function setLoader(type) {
  loader.value.type = type
  loader.value.show = true
}

function endLoader() {
  loader.value.type = ""
  loader.value.show = false
}

function setGetting(type) {
  getting.value.type = type
  getting.value.show = true
}

function clearGetting() {
  getting.value.type = ""
  getting.value.show = false
}

function updatePage(res) {
  if (res.data.links.next) page.value += 1
  else page.value = 0
}

function updateRefPage(res, data) {
  if (res.data.links.next) data.value.page += 1
  else data.value.page = 0
}

function addToSelected(counsellor) {
  selectedCounsellors.value = [
    ...selectedCounsellors.value.filter((c) => c.id !== counsellor.id),
    counsellor,
  ]
}

function removeFromSelected(counsellor) {
  selectedCounsellors.value = [
    ...selectedCounsellors.value.filter((c) => c.id !== counsellor.id),
  ]
}

// SCRUM-392: through useOfferToHelp, like the cards (one request, one refusal message).
async function sendAssistanceRequest() {
  setLoader("assistance")

  await offerToHelp(props.therapyType === 'group' ? 'group' : 'individual', computedTherapy.value?.id, selectedCounsellors.value.map((c) => c.id))
    .then(() => {
      setSuccessAlertData({
        message: computedIsUser.value
          ? t('therapy.assistance.sent_request')
          : t('therapy.assistance.sent_offer'),
        time: 4000,
      })

      closeModal()
      // SCRUM-389: the page now shows "offer sent" (pendingRequest).
      selectedCounsellors.value = []
      router.reload({ only: ["pendingRequest"] })
    })
    .catch((err) => {
      goToLogin(err)
      setFailedAlertData({
        message: refusalMessage(err, computedIsUser.value
          ? t('therapy.assistance.failed_request')
          : t('therapy.assistance.failed_offer')),
        time: 6000,
      })
    })

  endLoader()
}

async function deleteTherapy() {
  const routeName = props.therapyType === 'individual' ? 'therapies.delete' : 'group.therapies.delete'
  const paramName = props.therapyType === 'individual' ? 'therapyId' : 'groupTherapyId'
  
  deleteForm
    .transform((data) => (computedCanDeleteRecordingsNow.value ? data : {}))
    .delete(route(routeName, { [paramName]: computedTherapy.value.id }), {
    onStart: () => setLoader("delete"),
    onFinish: () => endLoader(),
    // SCRUM-379: Inertia's onError gets the errors object; the refusal reason is its `alert`. SCRUM-538: shown in the
    // dialog, which stays open.
    onError: (errors) => {
      therapyDialogError.value = errors?.alert || t('common.errors.generic')
      therapyDialogErrorCode.value = errors?.alertCode ?? null
    },
    // The server redirects home and flashes the success message there (successAlert); an alert set here was lost
    // with this page.
    onSuccess: () => closeModal(),
  })
}

async function endTherapy() {
  const routeName = props.therapyType === 'individual' ? 'therapies.end' : 'group.therapies.end'
  const paramName = props.therapyType === 'individual' ? 'therapyId' : 'groupTherapyId'
  
  therapyForm.post(route(routeName, { [paramName]: computedTherapy.value.id }), {
    onStart: () => setLoader("delete"),
    onFinish: () => endLoader(),
    // SCRUM-379: Inertia's onError gets the errors object; the refusal reason is its `alert`. SCRUM-538: shown in the
    // dialog, which stays open.
    onError: (errors) => {
      therapyDialogError.value = errors?.alert || t('common.errors.generic')
      therapyDialogErrorCode.value = errors?.alertCode ?? null
    },
    onSuccess: (res) => {

      setAlertData({
        message: t('therapy.end_dialog.ended'),
        type: "success",
        show: true,
        time: 4000,
      })
      closeModal()
    },
  })
}

// Session actions
function askAbandonSession() {
  ask(
    {
      title: t('therapy.session_actions.abandon_confirm.title'),
      message: t('therapy.session_actions.abandon_confirm.message'),
      confirmLabel: t('therapy.session_actions.abandon_confirm.confirm'),
    },
    () => clickedAbandonSession()
  )
}

async function clickedAbandonSession() {
  if (!activeSession.value?.id) return

  sessionActionRunning.value = t('therapy.session_actions.abandoning')
  await axios.post(route('api.sessions.abandon', activeSession.value.id))
    .then((res) => {
      updateSessionOrTopic(res.data.session)
    })
    .catch((err) => {
      console.error(err)
      goToLogin(err)
      setFailedAlertData({
        message: t('therapy.session_actions.abandon_failed'),
      })
    })
    .finally(() => {
      sessionActionRunning.value = ''
    })
}

async function clickedStartSession() {
  if (!activeSession.value?.id) return

  sessionActionRunning.value = t('therapy.session_actions.starting')
  await axios.post(route('api.sessions.in_session', activeSession.value.id))
    .then((res) => {
      updateSessionOrTopic(res.data.session)
    })
    .catch((err) => {
      console.error(err)
      goToLogin(err)
      setFailedAlertData({
        message: t('therapy.session_actions.start_failed'),
        timer: 4000,
      })
    })
    .finally(() => {
      sessionActionRunning.value = ''
    })
}

async function clickedEndSession() {
  if (!activeSession.value?.id) return

  sessionActionRunning.value = t('therapy.session_actions.ending')
  await axios.post(route('api.sessions.end', activeSession.value.id))
    .then((res) => {
      updateSessionOrTopic(res.data.session)
    })
    .catch((err) => {
      console.error(err)
      goToLogin(err)
      setFailedAlertData({
        message: t('therapy.session_actions.end_failed'),
        timer: 4000,
      })
    })
    .finally(() => {
      sessionActionRunning.value = ''
    })
}

// SCRUM-564: what this session would cost (the therapy's in-person price for an in-person session, as the charge uses
// -- GetPayableAmountAction), marked free; only shown while its payments are simulated.
const sessionPriceText = computed(() => {
  const data = computedTherapy.value?.paymentData ?? {}
  // SCRUM-595 (review): a blank in-person price ('') means the online price, as the server reads it.
  const amount = activeSession.value?.type === 'IN_PERSON' && (data.inPersonAmount ?? '') !== '' ? data.inPersonAmount : data.amount

  return amount ? t('payments.simulated.price', { price: formatMoneyMajor(amount, data.currency) }) : t('payments.simulated.free')
})

// SCRUM-616: whether the member's organisation pays for their place in this session -- for a group paid per session,
// worked out at this session's own price (an in-person one may be above the organisation's cap), and why not when not.
const sessionOrganisationCover = computed(() => organisationCoverFor(activeSession.value))
const sessionCoverRefusal = computed(() => sessionCoverRefusalText(sessionOrganisationCover.value.refusal, t))

const sessionPayLabel = computed(() => {
  if (computedTherapy.value?.paymentsSimulated) return t('payments.simulated.continue')

  return isRetryStatus(viewerScopedPaymentStatus(activeSession.value)) ? t('therapy.session_dialog.pay_again') : t('therapy.session_dialog.pay')
})

// SCRUM-595: organizationId -- the member's organisation pays for their place in this session (charged now, no
// checkout page); null -- their own checkout, as before.
async function clickedPaySession(organizationId = null) {
  if (!activeSession.value?.id) return

  try {
    const transaction = await payForSession(activeSession.value, { organizationId })
    if (!organizationId) return

    const alert = organisationChargeAlert(transaction?.status, t)
    if (alert.type === 'failed') setFailedAlertData({ message: alert.message, time: 8000 })
    else setSuccessAlertData({ message: alert.message, time: 8000 })
    router.reload({ preserveScroll: true })
  } catch (err) {
    setFailedAlertData({ message: err.message, code: err.code })
  }
}

// TT-7.7b/SCRUM-250: mirrors TherapyPaymentDetails.vue's own PER_THERAPY refund-request block.
const showSessionRefundForm = ref(false)
const sessionRefundReason = ref('')
const sessionRefundReasonError = ref('')

function cancelSessionRefundRequest() {
  showSessionRefundForm.value = false
  sessionRefundReason.value = ''
  sessionRefundReasonError.value = ''
}

async function clickedRequestSessionRefund() {
  sessionRefundReasonError.value = ''

  if (sessionRefundReason.value.trim().length < 10) {
    sessionRefundReasonError.value = t('therapy.session_dialog.refund_reason_short')
    return
  }

  try {
    await requestRefund(activeSession.value.transactionId, sessionRefundReason.value)
    showSessionRefundForm.value = false
    sessionRefundReason.value = ''
    setSuccessAlertData({ message: t('therapy.session_dialog.refund_submitted'), time: 6000 })
    router.reload({ only: ['therapy'], preserveScroll: true })
  } catch (err) {
    setFailedAlertData({ message: err.message })
  }
}

function reportCreated() {}
</script>

<template>
  <Head :title="headTitle" />

  <BaseTherapyLayout
    :therapy="therapy"
    :therapy-type="therapyType"
    :active-session="activeSession"
    :recent-sessions="recentSessions"
    :recent-topics="recentTopics"
    :discussions="discussions"
    :computed-therapy="computedTherapy"
    :computed-is-user="computedIsUser"
    :computed-is-counsellor="computedIsCounsellor"
    :computed-is-participant="computedIsParticipant"
    :computed-is-in-session="computedIsInSession"
    :computed-can-participate="computedCanParticipate"
    :user-id="userId"
    :loader="loader"
    :getting="getting"
    :counsellor="counsellor"
    :counsellors="counsellors"
    :pending-request="pendingRequest"
    :request="request"
    :pending-membership-request="pendingMembershipRequest"
    :membership-request="membershipRequest"
    :counsellor-links="therapyLinks.counsellor"
    :member-links="therapyLinks.member"
    :link-invitation="linkInvitation"
    :is-former-member="isFormerMember"
    :former-member-view="preview === 'former_member'"
    :offer-preview="therapyType === 'individual' && preview === 'offer'"
    :pending-session-schedule-proposal="pendingSessionScheduleProposal"
    :schedule-proposal-request="scheduleProposalRequest"
    @clicked-assistance-request="() => showModal('request assistance')"
    @handle-session-topic-update="handleSessionTopicUpdate"
    @handle-session-topic-delete="handleSessionTopicDelete"
    @get-discussions="getDiscussions"

    @clicked-response="clickedResponse"
    @clicked-join-group="clickedJoinGroup"
    @clicked-membership-response="clickedMembershipResponse"
    @clicked-leave-group="clickedLeaveGroup"
    @create-link="createTherapyLink"
    @get-links="getTherapyLinks"
    @link-updated="linkUpdated"
    @link-deleted="linkDeleted"
    @clicked-report="clickedReport"
    @clicked-create-session="clickedCreateSession"
    @clicked-create-discussion="clickedCreateDiscussion"
    @clicked-end-therapy="clickedEndTherapy"
    @clicked-update="clickedUpdate"
    @clicked-delete="clickedDelete"
    @clicked-propose-schedule="clickedProposeSchedule"
    @clicked-schedule-response="clickedScheduleResponse"
    @clicked-schedule-counter-offer="clickedScheduleCounterOffer"
    @clicked-go-to-chat="clickedGoToChat"
  >
    <!-- SCRUM-514: the active session's bar (participants only, as its presence channel), then a counsellor's active
         discussion's -- each its own clock and menu. -->
    <template #status>
      <SessionStatusBar
        v-if="activeSession && computedIsParticipant"
        class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 mt-2"
        :item="activeSession"
        :participants="onlineParticipants"
        :group="therapyType === 'group'"
        :primary="sessionBar.primary"
        :primary-busy="!!sessionActionRunning"
        :actions="sessionBar.menu"
        :feedback="sessionActionRunning"
        :note="sessionGates.abandonClosedAtHalfway ? t('therapy.status_bar.abandon_closed_halfway') : ''"
        @action="sessionBarAction"
      />
      <SessionStatusBar
        v-if="activeDiscussion"
        kind="discussion"
        class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8"
        :item="activeDiscussion"
        :sticky="false"
        :primary="{ key: 'chat', label: t('therapy.status_bar.actions.open_chat') }"
        :actions="[{ key: 'details', label: t('therapy.status_bar.actions.discussion_details') }]"
        @action="(key) => (key === 'chat' ? clickedGoToDiscussionChat() : showModal('have discussion'))"
      />
    </template>

    <template #therapy-component>
      <div class="flex justify-center p-2">
        <PrimaryButton @click="clickedGoToChat">{{ t('therapy.page.actions.open_chat') }}</PrimaryButton>
      </div>
    </template>

    <template v-if="therapyType === 'individual' && preview === 'offer'" #offer-preview>
      <TherapyOfferPreview :therapy="computedTherapy" />
    </template>

    <!-- SCRUM-501: a minor client's active guardian -- while the therapy is still waiting for a counsellor. -->
    <template v-if="therapyType === 'individual' && computedTherapy?.offersViewer === 'guardian' && !computedTherapy.counsellor && computedTherapy.status !== 'ENDED'" #offers>
      <GuardianOffersPanel :therapy="computedTherapy" />
    </template>

    <template v-if="therapyType === 'individual' && sessionRecordings.length" #recordings>
      <SessionRecordingsCard
        :recordings="sessionRecordings"
        :play-url="(recording) => route('recordings.play', recording.id)"
      />
    </template>

    <template #modals>
      <!-- Assistance Request Modal -->
      <MiniModal
        :show="modalData.show && modalData.type == 'request assistance'"
        size="lg"
        :title="therapyActionTitle"
        @close="closeModal"
      >
        <div class="select-none">
          <template v-if="modalData.type == 'request assistance'">
            <div class="relative">
              <FormLoader
                :text="
                  loader.type == 'assistance'
                    ? computedIsUser
                      ? t('therapy.assistance.sending_request')
                      : t('therapy.assistance.sending_offer')
                    : t('therapy.assistance.loading_counsellors')
                "
                :show="loader.show && ['assistance', 'counsellors'].includes(loader.type)"
              />

              <div v-if="computedIsUser">
                <div class="w-[90%] mx-auto text-sm text-center text-gray-600 my-2">
                  {{ t('therapy.assistance.help') }}
                </div>
                <div class="my-2 mx-auto w-[90%]">
                  <TextInput
                    v-model="counsellorSearch"
                    :placeholder="t('therapy.assistance.search')"
                    class="w-full"
                  />
                </div>

                <div
                  class="p-2 flex items-center space-x-4 justify-start overflow-hidden overflow-x-auto"
                >
                  <template v-if="searchedCounsellors.length">
                    <CounsellorComponent
                      v-for="(counsellor, idx) in searchedCounsellors"
                      :counsellor="counsellor"
                      :key="idx"
                      :has-view="false"
                      :visit-page="false"
                      :for-request="true"
                      @select="addToSelected(counsellor)"
                      class="shrink-0"
                    />
                    <button
                      v-if="page !== 0 && searchedCounsellors.length"
                      type="button"
                      class="shrink-0 p-2 text-sm text-gray-600 hover:text-gray-900"
                      @click="debouncedGetCounsellors"
                    >
                      {{ t('therapy.assistance.more') }}
                    </button>
                  </template>

                  <div v-else class="my-2 text-center text-sm w-full text-gray-600">
                    {{ t('therapy.assistance.no_results') }}
                  </div>
                </div>

                <div class="text-sm text-gray-600 font-semibold mb-2 mt-4">
                  {{ t('therapy.assistance.selected') }}
                </div>

                <div
                  class="p-2 flex items-center justify-start overflow-hidden overflow-x-auto"
                >
                  <template v-if="selectedCounsellors.length">
                    <CounsellorComponent
                      v-for="(counsellor, idx) in selectedCounsellors"
                      :counsellor="counsellor"
                      :key="idx"
                      :has-view="false"
                      class="bg-stone-200"
                      @click="removeFromSelected(counsellor)"
                    />
                  </template>
                  <div v-else class="my-2 text-center text-sm w-full text-gray-600">
                    {{ t('therapy.assistance.none_selected') }}
                  </div>
                </div>
              </div>

              <div v-else>
                <UserComponent :user="computedTherapy.addedby" v-if="therapyType === 'group' && computedTherapy.addedby.isUser" />
                <CounsellorComponent :counsellor="computedTherapy.addedby" v-else-if="therapyType === 'group'" />
                <UserComponent :user="computedTherapy.user" v-else />

                <div class="w-[90%] mx-auto text-sm text-center text-gray-600">
                  {{ therapyType === 'group' ? t('therapy.assistance.offer_note_group') : t('therapy.assistance.offer_note') }}
                </div>
              </div>

              <div class="flex justify-end mt-4">
                <PrimaryButton
                  :disabled="
                    !(computedIsUser && selectedCounsellors.length) &&
                    !$page.props.auth.user?.counsellor
                  "
                  @click="sendAssistanceRequest"
                  >{{ computedIsUser ? t('therapy.assistance.send_request') : t('therapy.assistance.send_offer') }}</PrimaryButton
                >
              </div>
            </div>
          </template>

        </div>
      </MiniModal>

      <!-- SCRUM-515: deleting the therapy (from "More"), on the shared confirmation; the recordings choice stays. -->
      <ConfirmDialog
        :show="modalData.show && modalData.type == 'delete'"
        :title="therapyType === 'group' ? t('therapy.page.delete_dialog.group_title') : t('therapy.page.delete_dialog.title')"
        :message="t('therapy.page.delete_dialog.message')"
        :confirm-label="therapyType === 'group' ? t('therapy.page.actions.delete_group') : t('therapy.page.actions.delete')"
        :busy="loader.show && loader.type == 'delete'"
        :error="therapyDialogError"
        :error-code="therapyDialogErrorCode"
        @confirm="deleteTherapy"
        @cancel="closeModal"
      >
        <label
          v-if="computedCanDeleteRecordingsNow"
          class="mt-4 flex items-start gap-2 p-3 rounded-md border border-gray-200 bg-white text-sm text-gray-700"
        >
          <Checkbox v-model:checked="deleteForm.deleteRecordingsNow" class="mt-0.5 shrink-0" />
          <span>
            <span class="block font-semibold">{{ t('therapy.delete.recordings_now') }}</span>
            <span class="block text-xs text-gray-500">{{ t('therapy.delete.recordings_now_hint') }}</span>
          </span>
        </label>
      </ConfirmDialog>

      <!-- SCRUM-513: ending the therapy -->
      <ConfirmDialog
        :show="modalData.show && modalData.type == 'end'"
        :title="therapyType === 'group' ? t('therapy.end_dialog.group_title') : t('therapy.end_dialog.title')"
        :message="therapyType === 'group' ? t('therapy.end_dialog.group_message') : t('therapy.end_dialog.message')"
        :confirm-label="t('therapy.end_dialog.confirm')"
        :busy="loader.show"
        :error="therapyDialogError"
        :error-code="therapyDialogErrorCode"
        @confirm="endTherapy"
        @cancel="closeModal"
      />

      <ConfirmDialog v-bind="confirmDialog" @confirm="confirm" @cancel="cancel" />

      <!-- Join Group Therapy Modal (SCRUM-392: the shared one) -->
      <JoinGroupTherapyModal
        v-if="therapyType === 'group'"
        :show="modalData.show && modalData.type == 'join group'"
        :group="computedTherapy"
        :needs-approval="joinNeedsApproval"
        :invitation="joinInvitation"
        @close="() => { closeModal(); joinInvitation = null }"
        @done="joinedGroup"
      />

      <!-- Leaving a group (SCRUM-73), from "More" -- SCRUM-515: on the shared confirmation. -->
      <ConfirmDialog
        v-if="therapyType === 'group'"
        :show="modalData.show && modalData.type == 'leave group'"
        :title="t('therapy.page.leave_dialog.title')"
        :message="t('therapy.page.leave_dialog.message', { name: computedTherapy.name })"
        :confirm-label="t('therapy.page.actions.leave')"
        :busy="loader.show && loader.type == 'leave group'"
        :error="therapyDialogError"
        :error-code="therapyDialogErrorCode"
        @confirm="leaveGroupTherapy"
        @cancel="closeModal"
      >
        <div class="mt-2 space-y-2 text-sm text-gray-700">
          <p>{{ t('therapy.page.leave_dialog.history') }} {{ computedTherapy.public ? t('therapy.page.leave_dialog.history_public') : t('therapy.page.leave_dialog.history_private') }}</p>
          <p>{{ t('therapy.page.leave_dialog.refund') }}</p>
          <p>{{ t('therapy.page.leave_dialog.rejoin') }}</p>
        </div>
      </ConfirmDialog>

      <!-- Session Actions Modal -->
      <MiniModal
        :show="modalData.show && ['have session'].includes(modalData.type)"
        :title="t('therapy.session_dialog.title')"
        @close="closeModal"
      >
        <div class="select-none">
          <div class="relative">
            <div
              class="space-y-3 flex flex-col justify-center items-center"
              v-if="activeSession"
            >
              <template v-if="!sessionActionRunning">
                <div
                  v-if="computedTherapy?.paymentData?.per === 'PER_SESSION' && activeSession?.paymentType == 'PAID' && isOrgRetainerCovered(activeSession)"
                  class="text-sm text-gray-600 text-center"
                >
                  <!-- SCRUM-180: the organisation is named only to the client, or on a public, non-anonymous therapy. -->
                  {{ computedTherapy.orgRetainerCoverage?.organizationName
                    ? t('therapy.session_dialog.covered_named', { organization: computedTherapy.orgRetainerCoverage.organizationName })
                    : t('therapy.session_dialog.covered') }}
                </div>
                <!-- SCRUM-594/595: a group session's place can't be paid for until a counsellor would share the payment. -->
                <p
                  v-else-if="paymentWaitsForCounsellor() && computedIsParticipant && !computedIsCounsellor && activeSession?.paymentType == 'PAID' && viewerScopedPaymentStatus(activeSession) !== 'SUCCESS'"
                  class="text-sm text-gray-700 text-center"
                >{{ t('payments.errors.group_no_counsellor') }}</p>
                <div
                  v-else-if="canPayForSession(activeSession, computedIsParticipant, computedIsCounsellor)"
                  class="flex flex-col items-center gap-2"
                >
                  <!-- SCRUM-564 (SCRUM-561): this therapy's payments are simulated -- the session's price, marked free,
                       and the button reads "Continue" (nothing is charged). -->
                  <p v-if="computedTherapy?.paymentsSimulated" class="text-sm text-gray-700">{{ sessionPriceText }}</p>
                  <!-- SCRUM-616: why their organisation doesn't pay for this session (e.g. its price is above the cap). -->
                  <p v-if="sessionCoverRefusal" class="max-w-xs text-center text-sm text-gray-700">{{ sessionCoverRefusal }}</p>
                  <!-- SCRUM-595: their organisation would pay for their place -- they choose who pays. SCRUM-616: for a group
                       paid per session, offered only for a session within the organisation's cap. -->
                  <OrganisationPaysChoice
                    v-if="sessionOrganisationCover.payers.length"
                    :payers="sessionOrganisationCover.payers"
                    :busy="payInitiating"
                    :label="sessionPayLabel"
                    :retry="isRetryStatus(viewerScopedPaymentStatus(activeSession))"
                    id-prefix="session-org-pays"
                    @pay="clickedPaySession"
                  />
                  <component
                    v-else
                    :is="isRetryStatus(viewerScopedPaymentStatus(activeSession)) ? WarningButton : PrimaryButton"
                    :busy="payInitiating"
                    @click="clickedPaySession"
                    class="shrink-0"
                    >{{ sessionPayLabel }}</component
                  >
                </div>
                <!-- TT-7.7e/SCRUM-253: mirrors TherapyPaymentDetails.vue's identical "Refunded"
                     override -- activeSession.paymentStatus itself never flips off SUCCESS on
                     refund. TT-7.4d-b/SCRUM-259: viewerScopedPaymentStatus() reads MY OWN status
                     for a group therapy session instead of activeSession.paymentStatus's "paid by
                     ANY member". -->
                <div v-else-if="activeSession?.paymentType == 'PAID' && viewerScopedPaymentStatus(activeSession) == 'SUCCESS'" class="text-sm font-semibold" :class="activeSession?.refundStatus === 'SUCCESS' ? 'text-gray-600' : 'text-green-700'">
                  {{ activeSession?.refundStatus === 'SUCCESS' ? t('therapy.session_dialog.refunded') : t('therapy.session_dialog.paid') }}
                  <!-- SCRUM-568 (SCRUM-561 M6): a simulated payment's refund moved no money. -->
                  <p v-if="activeSession?.refundIsSimulated && activeSession?.refundStatus === 'SUCCESS'" class="mt-1 text-xs font-normal text-violet-900">{{ t('payments.simulated.refund_done') }}</p>
                </div>
                <div
                  v-else-if="therapyType !== 'group' && activeSession?.paymentType == 'PAID' && computedIsCounsellor"
                  class="text-sm font-semibold"
                  :class="[activeSession?.paymentStatus === 'FAILED' ? 'text-red-600' : 'text-gray-600']"
                >
                  {{ paymentStatusLabel(activeSession?.paymentStatus) }}
                </div>
                <!-- TT-7.7b/SCRUM-250: deliberately OUTSIDE the payment-status v-if/else-if chain
                     above (a sibling, not spliced into it) -- a client can be both "paid" and
                     (independently) mid-refund-request, and this must never affect whether the
                     counsellor's own status label above renders.
                     TT-7.4d-c/SCRUM-260: no longer individual-Therapy-only -- canRequestRefund()/
                     activeSession.refundRequestStatus are both viewer-scoped for a GroupTherapy
                     session too now. -->
                <div v-if="canRequestRefund(activeSession, computedIsParticipant, computedIsCounsellor) || ['PENDING', 'REJECTED'].includes(activeSession?.refundRequestStatus)" class="w-full max-w-xs">
                  <div v-if="activeSession?.refundRequestStatus === 'PENDING'" class="text-sm text-amber-700 font-semibold text-center">
                    {{ t('therapy.session_dialog.refund_pending') }}
                  </div>
                  <template v-else>
                    <div v-if="activeSession?.refundRequestStatus === 'REJECTED'" class="text-sm text-gray-500 mb-2 text-center">
                      {{ t('therapy.session_dialog.refund_declined') }}
                    </div>
                    <!-- SCRUM-568 (SCRUM-561 M6): a simulated payment's refund runs every step, but no money goes back. From
                         the viewer's own payment, never the switch. -->
                    <p v-if="activeSession?.paymentIsSimulated" class="mb-2 text-center text-xs text-violet-900">{{ t('payments.simulated.refund_note') }}</p>
                    <SecondaryButton v-if="!showSessionRefundForm" @click="showSessionRefundForm = true" class="mx-auto">{{ t('therapy.session_dialog.refund_request') }}</SecondaryButton>
                    <div v-else class="relative">
                      <FormLoader class="mx-auto" :show="requestingRefund" :text="t('therapy.session_dialog.refund_submitting')" />
                      <InputLabel for="session_refund_reason" :value="t('therapy.session_dialog.refund_reason')" />
                      <TextBox id="session_refund_reason" v-model="sessionRefundReason" class="mt-1 block w-full" rows="3" />
                      <InputError :message="sessionRefundReasonError" class="mt-1" />
                      <div class="mt-2 flex gap-2 justify-center">
                        <PrimaryButton :disabled="requestingRefund" @click="clickedRequestSessionRefund">{{ t('therapy.session_dialog.refund_submit') }}</PrimaryButton>
                        <SecondaryButton :disabled="requestingRefund" @click="cancelSessionRefundRequest">{{ t('therapy.session_dialog.refund_cancel') }}</SecondaryButton>
                      </div>
                    </div>
                  </template>
                </div>
                <PrimaryButton
                  v-if="sessionGates.canStart"
                  @click="clickedStartSession"
                  class="shrink-0"
                  >{{ t('therapy.status_bar.actions.start') }}</PrimaryButton
                >
                <PrimaryButton
                  v-if="activeSession.type == 'ONLINE'"
                  @click="clickedGoToChat"
                  class="shrink-0"
                  >{{ t('therapy.status_bar.actions.open_chat') }}</PrimaryButton
                >
                <PrimaryButton
                  v-if="sessionGates.canAbandon"
                  @click="askAbandonSession"
                  class="shrink-0"
                  >{{ t('therapy.status_bar.actions.abandon') }}</PrimaryButton
                >
                <p v-else-if="sessionGates.abandonClosedAtHalfway" class="text-xs text-gray-600">{{ t('therapy.status_bar.abandon_closed_halfway') }}</p>
                <PrimaryButton
                  v-if="sessionGates.canEnd"
                  @click="askEndSession"
                  class="shrink-0"
                  >{{ t('therapy.status_bar.actions.end') }}</PrimaryButton
                >
                <!-- SCRUM-446: an in-person session's attendance -- its counsellor marks it, a client or member sees their own. -->
                <SessionAttendanceSection
                  v-if="activeSession.type === 'IN_PERSON'"
                  :session="activeSession"
                  class="w-full"
                  @updated="(session) => { if (session) updateSessionOrTopic(session) }"
                />
              </template>
              <div v-else class="text-sm text-gray-600 my-2 w-full text-center">
                {{ t('therapy.session_dialog.running') }}
              </div>
            </div>
            <div v-else class="text-sm text-gray-600 my-4 text-center">
              {{ t('therapy.session_dialog.nothing') }}
            </div>
          </div>
        </div>
      </MiniModal>

      <!-- Update Therapy Modal -->
      <IndividualTherapyFormModal
        v-if="therapyType === 'individual'"
        mode="edit"
        :show="modalData.show && modalData.type == 'update'"
        :therapy="computedTherapy"
        @close="closeModal"
      />
      
      <GroupTherapyFormModal
        v-else
        mode="edit"
        :show="modalData.show && modalData.type == 'update'"
        :therapy="computedTherapy"
        @close="closeModal"
      />

      <!-- Create Session Modal -->
      <SessionFormModal
        mode="create"
        :show="modalData.show && modalData.type == 'create session'"
        :therapy="computedTherapy"
        :therapy-type="therapyType"
        @close="closeModal"
        @saved="(data) => { if (data) newSession = data }"
      />

      <!-- Create Discussion Modal -->
      <DiscussionFormModal
        mode="create"
        :show="modalData.show && modalData.type == 'create discussion'"
        :therapy="computedTherapy"
        :forType="therapyType === 'individual' ? 'Therapy' : 'GroupTherapy'"
        :loadedSessions="recentSessions"
        @close="closeModal"
        @saved="(data) => { if (data) discussions.data = [data, ...discussions.data] }"
      />

      <!-- Create Report Modal -->
      <CreateReportModal
        :show="modalData.show && modalData.type == 'report'"
        :item="computedTherapy"
        :type="therapyType === 'individual' ? 'Therapy' : 'GroupTherapy'"
        @close-modal="closeModal"
        @on-success="reportCreated"
      />

      <!-- Discussion Modal -->
      <DiscussionModal
        :discussion="activeDiscussion"
        :show="modalData.type == 'have discussion' && modalData.show"
        @close="closeModal"
        @changeStatus="(status) => (activeDiscussion.status = status)"
        v-if="activeDiscussion"
      />

      <!-- Propose Session Time Modal -->
      <ProposeSessionScheduleModal
        v-if="therapyType === 'individual'"
        :show="modalData.show && modalData.type == 'propose schedule'"
        :therapy="computedTherapy"
        @close="closeModal"
        @sent="scheduleProposalSent"
        @alert="handleScheduleModalAlert"
      />

      <!-- Counter-Offer Session Time Modal -->
      <SessionScheduleCounterOfferModal
        v-if="therapyType === 'individual'"
        :request="scheduleCounterOfferRequest"
        @close="() => scheduleCounterOfferRequest = null"
        @sent="scheduleCounterOfferSent"
        @alert="handleScheduleModalAlert"
      />

      <!-- SCRUM-521: the session this page was linked to from the calendar -->
      <SessionModal
        v-if="linkedSession"
        :session="linkedSession"
        :show="!!linkedSession"
        @close="closeLinkedSession"
        @updated="(updated) => { if (updated) { linkedSession = updated; updateSessionOrTopic(updated) } }"
      />

      <!-- Alert -->
      <Alert
        :show="alertData.show"
        :type="alertData.type"
        :code="alertData.code"
        :message="alertData.message"
        :time="alertData.time"
        @close="clearAlertData"
      />
    </template>
  </BaseTherapyLayout>
</template>