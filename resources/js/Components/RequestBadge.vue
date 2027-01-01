<script setup>
import { Link, usePage, router } from '@inertiajs/vue3';
import { computed, ref, watchEffect } from 'vue';
import PrimaryButton from './PrimaryButton.vue';
import DangerButton from './DangerButton.vue';
import useAlert from '@/Composables/useAlert';
import Alert from './Alert.vue';
import FormLoader from './FormLoader.vue';
import useEnums from '@/Composables/useEnums';
import SafeguardingExceptionApprovalForm from './SafeguardingExceptionApprovalForm.vue';
import ConfirmDialog from './ConfirmDialog.vue';
import useConfirm from '@/Composables/useConfirm';
import useFormat from '@/Composables/useFormat';
import CompensationTermsSummary from './CompensationTermsSummary.vue';
import { revenueSharePercent } from '@/Support/organizationStatus';
import { t } from '@/Support/i18n';
import { sponsoredMembersText } from '@/Support/organisationPays.js';


const { alertData, clearAlertData, setFailedAlertData, setSuccessAlertData } = useAlert()

const props = defineProps({
    request: {
        default: null
    },
})

const emits = defineEmits(['onData', 'alert', 'refused'])

const { RequestStatusEnum, RequestTypeEnum } = useEnums()
const { formatDateString, formatDateTime, formatMoney } = useFormat()
const userId = usePage().props.auth.user?.id;

const responding = ref(false)
const status = ref(null)

watchEffect(() => {
    if (props.request.status)
        status.value = props.request.status
})

// SCRUM-484: each type's line, worded only for this request's type. A waiting request says "You have sent ...", an
// answered one "You sent ..." -- two whole lines (`_pending` and plain), never a word spliced in.
const computedTypeMessage = computed(() => {
    const pending = props.request.status == RequestStatusEnum.pending
    const from = computedIsFrom.value
    const name = props.request.for?.name
    // SCRUM-499: an offer on a therapy that isn't public comes without its name -- the line says "a private therapy".
    const masked = props.request.canViewFor === false
    // The request's own line for `from` / `to`, waiting or answered.
    const line = (fromPending, fromAnswered, toPending, toAnswered) => (from ? (pending ? fromPending : fromAnswered) : (pending ? toPending : toAnswered))()

    return {
        [RequestTypeEnum.discussion]: () => line(
            () => t('requests.badge.discussion.from_pending', { for_type: props.request.for?.forType }),
            () => t('requests.badge.discussion.from', { for_type: props.request.for?.forType }),
            () => t('requests.badge.discussion.to_pending', { for_type: props.request.for?.forType }),
            () => t('requests.badge.discussion.to', { for_type: props.request.for?.forType }),
        ),
        [RequestTypeEnum.guardianship]: () => line(
            () => t('requests.badge.guardianship.from_pending'),
            () => t('requests.badge.guardianship.from'),
            () => t('requests.badge.guardianship.to_pending'),
            () => t('requests.badge.guardianship.to'),
        ),
        [RequestTypeEnum.counsellor]: () => line(
            () => t('requests.badge.counsellor.from_pending'),
            () => t('requests.badge.counsellor.from'),
            () => t('requests.badge.counsellor.to_pending'),
            () => t('requests.badge.counsellor.to'),
        ),
        [RequestTypeEnum.administrator]: () => (from ? '' : t('requests.badge.outcome.accepted_to')),
        [RequestTypeEnum.therapy]: () => (masked ? line(
            () => t('requests.badge.therapy_private.from_pending'),
            () => t('requests.badge.therapy_private.from'),
            () => t('requests.badge.therapy_private.to_pending'),
            () => t('requests.badge.therapy_private.to'),
        ) : line(
            () => t('requests.badge.therapy.from_pending', { name }),
            () => t('requests.badge.therapy.from', { name }),
            () => t('requests.badge.therapy.to_pending', { name }),
            () => t('requests.badge.therapy.to', { name }),
        )),
        // SCRUM-389: a creator's invitation to a counsellor, or a counsellor's own offer to help (to the creator).
        [RequestTypeEnum.groupTherapy]: () => (masked
            ? line(
                () => t('requests.badge.group_therapy.offer_private_from_pending'),
                () => t('requests.badge.group_therapy.offer_private_from'),
                () => t('requests.badge.group_therapy.offer_private_to_pending'),
                () => t('requests.badge.group_therapy.offer_private_to'),
            )
            : props.request.direction === 'offer'
            ? line(
                () => t('requests.badge.group_therapy.offer_from_pending', { name }),
                () => t('requests.badge.group_therapy.offer_from', { name }),
                () => t('requests.badge.group_therapy.offer_to_pending', { name }),
                () => t('requests.badge.group_therapy.offer_to', { name }),
            )
            : line(
                () => t('requests.badge.group_therapy.invite_from_pending', { name }),
                () => t('requests.badge.group_therapy.invite_from', { name }),
                () => t('requests.badge.group_therapy.invite_to_pending', { name }),
                () => t('requests.badge.group_therapy.invite_to', { name }),
            )),
        // SCRUM-175: previously missing entirely (fell through to `undefined`, a blank line) --
        // this is SCRUM-72's join-a-group-therapy request type, distinct from RequestTypeEnum.groupTherapy above.
        [RequestTypeEnum.groupTherapyMembership]: () => line(
            () => t('requests.badge.group_therapy_membership.from_pending', { name }),
            () => t('requests.badge.group_therapy_membership.from', { name }),
            () => t('requests.badge.group_therapy_membership.to_pending', { name }),
            () => t('requests.badge.group_therapy_membership.to', { name }),
        ),
        // SCRUM-167: these org-context types previously fell through to `undefined` here (blank
        // text) -- this generic badge is also where a counsellor/user sees them in their own
        // personal Requests modal, alongside the fuller detail on the dedicated my-organizations
        // dashboard (which additionally supports counter-offering the compensation-change type).
        [RequestTypeEnum.organizationCounsellorInvite]: () => line(
            () => t('requests.badge.organization_counsellor_invite.from_pending'),
            () => t('requests.badge.organization_counsellor_invite.from'),
            () => t('requests.badge.organization_counsellor_invite.to_pending'),
            () => t('requests.badge.organization_counsellor_invite.to'),
        ),
        [RequestTypeEnum.organizationCounsellorApplication]: () => line(
            () => t('requests.badge.organization_counsellor_application.from_pending'),
            () => t('requests.badge.organization_counsellor_application.from'),
            () => t('requests.badge.organization_counsellor_application.to_pending'),
            () => t('requests.badge.organization_counsellor_application.to'),
        ),
        [RequestTypeEnum.organizationMemberInvite]: () => line(
            () => t('requests.badge.organization_member_invite.from_pending'),
            () => t('requests.badge.organization_member_invite.from'),
            () => t('requests.badge.organization_member_invite.to_pending'),
            () => t('requests.badge.organization_member_invite.to'),
        ),
        [RequestTypeEnum.organizationMemberApplication]: () => line(
            () => t('requests.badge.organization_member_application.from_pending'),
            () => t('requests.badge.organization_member_application.from'),
            () => t('requests.badge.organization_member_application.to_pending'),
            () => t('requests.badge.organization_member_application.to'),
        ),
        [RequestTypeEnum.organizationCounsellorCompensationChange]: () => t('requests.badge.organization_compensation_change'),
        // TT-4.10e/SCRUM-294: `for` is the User whose dob is changing -- may or may not be the
        // same person as `from` (an admin can initiate this on someone else's behalf), so this
        // deliberately names `for` explicitly rather than assuming "your own" the way most other
        // types above do.
        [RequestTypeEnum.dobChange]: () => line(
            () => t('requests.badge.dob_change.from_pending', { party: partyLabel(props.request.for) }),
            () => t('requests.badge.dob_change.from', { party: partyLabel(props.request.for) }),
            () => t('requests.badge.dob_change.to_pending', { party: partyLabel(props.request.for) }),
            () => t('requests.badge.dob_change.to', { party: partyLabel(props.request.for) }),
        ),
        // TT-4.11d/SCRUM-305: always a self-submission (from == for), admin-only recipient (no
        // guardian counterpart), so this never needs the "for someone else" framing dobChange's
        // own message above does.
        [RequestTypeEnum.ageVerification]: () => line(
            () => t('requests.badge.age_verification.from_pending'),
            () => t('requests.badge.age_verification.from'),
            () => t('requests.badge.age_verification.to_pending'),
            () => t('requests.badge.age_verification.to'),
        ),
        // SCRUM-387: shown in the admin queue (they were blank before).
        [RequestTypeEnum.organization]: () => {
            if (from) return pending ? t('requests.badge.organization.from_pending') : t('requests.badge.organization.from')

            return name != null ? t('requests.badge.organization.to', { name }) : t('requests.badge.organization.to_unnamed')
        },
        [RequestTypeEnum.refund]: () => {
            if (from) return pending ? t('requests.badge.refund.from_pending') : t('requests.badge.refund.from')

            const party = partyLabel(props.request.from)

            return props.request.for?.amount != null
                ? t('requests.badge.refund.to_amount', { party, amount: formatMoney(props.request.for.amount, props.request.for.currency) })
                : t('requests.badge.refund.to', { party })
        },
        // SCRUM-381: a counsellor asking the super administrator to let a paused minor carry on.
        [RequestTypeEnum.safeguardingException]: () => {
            if (props.request.safeguardingException?.involved) return t('requests.badge.safeguarding_exception.involved')

            const clientName = props.request.safeguardingException?.client?.fullName
            const therapy = name ?? t('requests.badge.safeguarding_exception.a_therapy')
            if (!from) return t('requests.badge.safeguarding_exception.to', { client: clientName ?? t('requests.badge.safeguarding_exception.a_client'), therapy })

            const client = clientName ?? t('requests.badge.safeguarding_exception.your_client')

            return pending
                ? t('requests.badge.safeguarding_exception.from_pending', { client, therapy })
                : t('requests.badge.safeguarding_exception.from', { client, therapy })
        },
        // SCRUM-473: the platform asking a recognised counsellor whether they may be featured.
        [RequestTypeEnum.counsellorRecognition]: () => {
            const month = recognitionMonth(props.request.recognition?.month)

            return month
                ? t('requests.badge.counsellor_recognition_month', { month })
                : t('requests.badge.counsellor_recognition')
        },
    }[props.request?.type]?.()
})
const computedStatus = computed(() => {
    if (props.request.safeguardingException?.involved && status.value == RequestStatusEnum.pending)
        return t('requests.badge.outcome.waiting_review')

    // SCRUM-385: no line for an ordinary pending request -- the Pending chip already says it.
    return {
        [RequestStatusEnum.accepted]: () => (computedIsFrom.value ? t('requests.badge.outcome.accepted_from') : t('requests.badge.outcome.accepted_to')),
        [RequestStatusEnum.rejected]: () => (computedIsFrom.value ? t('requests.badge.outcome.rejected_from') : t('requests.badge.outcome.rejected_to')),
        [RequestStatusEnum.inconsequencial]: () => t('requests.badge.outcome.closed'),
    }[status.value]?.()
})
// SCRUM-298: softer, calmer chip colors -- the previous bg-*-300/text-*-800 pairing was
// jarringly saturated next to the rest of the app's muted palette (e.g. PaymentRequiredBanner's
// bg-blue-50/border-blue-200).
const computedStatusClasses = computed(() => {
    return {
        [RequestStatusEnum.accepted]: 'text-green-700 bg-green-50 border border-green-200',
        [RequestStatusEnum.rejected]: 'text-red-700 bg-red-50 border border-red-200',
        [RequestStatusEnum.pending]: 'text-amber-700 bg-amber-50 border border-amber-200',
        [RequestStatusEnum.inconsequencial]: 'text-gray-700 bg-gray-50 border border-gray-200',
    }[props.request?.status]
})
const computedStatusLabel = computed(() => {
    return {
        [RequestStatusEnum.accepted]: () => t('requests.status.accepted'),
        [RequestStatusEnum.rejected]: () => t('requests.status.rejected'),
        [RequestStatusEnum.pending]: () => t('requests.status.pending'),
        [RequestStatusEnum.inconsequencial]: () => t('requests.status.closed'),
    }[props.request?.status]?.()
})
const computedIsFrom = computed(() => {
    if (!props.request.from) return

    if (props.request.from.isCounsellor)
        return userId == props.request.from.userId 

    return userId == props.request.from.id
})
// Whether the viewer is the one this request waits on -- for every type, the server's own answer
// (RequestResource's `isRespondent`, from EnsureUserCanRespondToRequestAction, SCRUM-387): a dob
// change's current guardians (TT-4.10f/SCRUM-295), any admin for the admin queue's types but never
// on their own age verification (TT-4.11d/SCRUM-305), the super administrator for a safeguarding
// exception (SCRUM-381). Working it out here from `to` is exactly what drifted out of sync before.
// A request from a resource without the field (none today) falls back to matching `to`.
const computedIsTo = computed(() => {
    if (props.request.isRespondent !== undefined) return !!props.request.isRespondent

    if (!props.request.to) return

    if (props.request.to.isCounsellor)
        return userId == props.request.to.userId

    return userId == props.request.to.id
})

// SCRUM-387: the accept/reject buttons -- only while it is pending. computedIsTo alone still
// drives the "from:" line on an answered one.
const computedCanRespond = computed(() => status.value == RequestStatusEnum.pending && !!computedIsTo.value)

// TT-4.11d/SCRUM-305: mirrors RequestResource's own isNullToAdminOnlyType() naming -- a single
// named list a third null-`to`, admin-only type gets added to once, instead of two separate
// array literals (here and in the template below) that could drift apart.
// SCRUM-387: the two verification types too -- their `to` is no longer sent (it was the first
// super administrator, whose details every admin then saw), and any admin reviews them.
const nullToAdminOnlyTypes = [RequestTypeEnum.dobChange, RequestTypeEnum.ageVerification, RequestTypeEnum.safeguardingException, RequestTypeEnum.counsellor, RequestTypeEnum.organization, RequestTypeEnum.refund]

// SCRUM-298: collapses the exact three-way OR the template's wrapping v-if and its inner
// v-if/v-else-if/v-if branches would otherwise have to repeat in sync -- a future edit to one
// inner condition without updating the wrapper could silently render empty spacing with no
// content.
const computedShowsPartyLine = computed(() => {
    return (computedIsFrom.value && props.request.to) ||
        (computedIsFrom.value && !props.request.to && nullToAdminOnlyTypes.includes(props.request.type)) ||
        (computedIsTo.value && props.request.from)
})

// SCRUM-168: the from/to party can also be an Organization (org invite/application/compensation
// types) -- falling through to `@${party.username}` for a party with no `username` rendered a
// literal "@undefined" here before this was ever exercised for a plain member. Mirrors
// Organization/Partials/RequestQueueSection.vue's own partyLabel() for the org-scoped queues.
// SCRUM-473: 'October 2026' from '2026-10' (a UTC month), or '' when it is missing. Fixed en-GB, like the server's own
// month labels (SCRUM-481 kept it; see the SCRUM-484 decision-log entry).
function recognitionMonth(month) {
    const match = typeof month === 'string' ? month.match(/^(\d{4})-(\d{2})$/) : null
    if (!match) return ''

    return new Date(Date.UTC(Number(match[1]), Number(match[2]) - 1, 1))
        .toLocaleString('en-GB', { month: 'long', year: 'numeric', timeZone: 'UTC' })
}

function partyLabel(party) {
    if (!party) return '--'
    if (party.deleted) return t('requests.badge.party_deleted')
    if (party.isOrganization) return party.name
    if (party.isCounsellor) return party.name
    // SCRUM-73 QA: a masked (anonymous) party has no username -- name them as the request does,
    // e.g. "Client (Anonymous User)", never "@undefined".
    if (party.username) return `@${party.username}`
    return party.fullName ?? party.name ?? '--'
}

function visitTherapy() {
    let therapyId
    if (RequestTypeEnum.discussion == props.request.type)
        therapyId = props.request.for.forId
    else
        therapyId = props.request.for.id

    router.get(route('therapies.get', {therapyId}))
}

// SCRUM-381: approving a safeguarding exception request needs the administrator's own end date
// and reason (SafeguardingExceptionApprovalForm, prefilled with what the counsellor proposed).
const approving = ref(false)

// SCRUM-513: rejecting (and approving a refund) is asked first. Whether a reason is required, optional or not asked
// is the server's own rule, sent with the request (rejectReason -- Request::rejectionReasonPolicy()). A failure stays
// in the dialog, with what was typed.
const { dialog: confirmDialog, ask, confirm, cancel } = useConfirm()

function clickedReject() {
    const reason = props.request.rejectReason ?? 'none'
    const refund = props.request.type == RequestTypeEnum.refund

    ask({
        title: t('requests.badge.confirm.reject_title'),
        message: refund
            ? t('requests.badge.confirm.reject_refund')
            : (reason === 'none' ? t('requests.badge.confirm.reject') : t('requests.badge.confirm.reject_with_reason')),
        confirmLabel: t('requests.badge.reject'),
        reason,
        reasonLabel: reason === 'required' ? t('requests.badge.confirm.reason_required') : t('requests.badge.confirm.reason_optional'),
    }, (text) => clickedResponse('rejected', text ? { reason: text } : {}, true))
}

function clickedAccept() {
    if (props.request.type == RequestTypeEnum.safeguardingException) {
        approving.value = true
        return
    }

    // SCRUM-541 (P8-1, security review): compensation terms carrying a revenue share are confirmed first, the share
    // stated -- accepting them gives the organisation part of the counsellor's personal earnings.
    const share = props.request.type == RequestTypeEnum.organizationCounsellorCompensationChange
        ? revenueSharePercent(props.request.proposedTerms?.revenueShareBps)
        : null
    if (share) {
        return ask({
            title: t('organizations.revenue_share.confirm_title'),
            message: props.request.to?.isCounsellor
                ? t('organizations.revenue_share.confirm_message', { percentage: share })
                : t('organizations.revenue_share.confirm_message_organization', { percentage: share }),
            confirmLabel: t('requests.badge.accept'),
        }, () => clickedResponse('accepted', {}, true))
    }

    if (props.request.type != RequestTypeEnum.refund)
        return clickedResponse('accepted')

    ask({
        title: t('requests.badge.confirm.approve_refund_title'),
        message: t('requests.badge.confirm.approve_refund'),
        confirmLabel: t('requests.badge.confirm.approve'),
        reason: 'required',
        reasonLabel: t('requests.badge.confirm.approve_reason'),
    }, (text) => clickedResponse('accepted', { reason: text }, true))
}

// From a dialog (`inDialog`), a failure is returned for the dialog to show; otherwise it's an alert. Either way a
// refusal (422) reloads what the parent shows (SCRUM-388).
async function clickedResponse(response, extra = {}, inDialog = false) {
    responding.value = true

    try {
        const res = await axios.post(route('requests.respond', { requestId: props.request.id }), { response, ...extra })

        emits('onData', res.data.request)
        approving.value = false
        status.value = res.data.request.status
        if (res.data.request?.status !== status.value && status.value == RequestStatusEnum.accepted) {
            emits('alert', {
                type: 'success',
                time: 5000,
                message: res.data.request.type == RequestTypeEnum.therapy ? t('requests.badge.responded_therapy') : ''
            })
            return
        }

        emits('alert', {
            type: 'success',
            time: 5000,
            message: t('requests.badge.responded')
        })
    } catch (err) {
        console.error(err)

        // SCRUM-387 (QA): a refusal (422) says why, for every type -- requests.respond's failure
        // shape uses an "error" key (RequestController::respond()).
        const serverMessage = err.response?.status == 422
            ? (err.response?.data?.error ?? err.response?.data?.message)
            : null
        const message = serverMessage || t('common.errors.generic')

        // SCRUM-388: refused (e.g. already answered elsewhere) -- the parent reloads what's shown.
        if (err.response?.status == 422)
            emits('refused')

        if (inDialog) return message

        emits('alert', { type: 'failed', time: 5000, message })
    } finally {
        responding.value = false
    }
}
</script>

<template>
    <div v-bind="$attrs" class="bg-white shadow-sm border border-gray-200 rounded-lg w-full max-w-[440px] p-4 relative">
        <FormLoader v-if="responding" class="relative" :show="responding" :text="t('requests.badge.responding')"/>

        <div class="flex items-start justify-between gap-3">
            <div class="min-w-0 text-sm text-gray-900 leading-snug">{{ computedTypeMessage }}<span
                    v-if="[RequestTypeEnum.discussion, RequestTypeEnum.therapy].includes(request.type) && request.canViewFor !== false"
                    class="ml-1 text-xs text-blue-600 hover:text-blue-800 cursor-pointer whitespace-nowrap"
                    @click="visitTherapy"
                >{{ t('requests.badge.view_therapy') }}</span></div>
            <span
                :class="computedStatusClasses"
                class="shrink-0 px-2.5 py-1 rounded-full text-xs font-medium"
            >{{ computedStatusLabel }}</span>
        </div>

        <!-- SCRUM-595: a counsellor joining a paid group accepts its "organisation-sponsored members" setting -- shown
             on the invitation or offer while it waits. -->
        <p
            v-if="request.type == RequestTypeEnum.groupTherapy && status == RequestStatusEnum.pending && sponsoredMembersText(request.for?.sponsoredMembers, t)"
            class="mt-2 text-xs text-gray-600"
        >{{ t('therapy.sponsored_members.label') }}: {{ sponsoredMembersText(request.for.sponsoredMembers, t) }} {{ t('therapy.sponsored_members.counsellor_note') }}</p>

        <!-- SCRUM-541 (P8-1, security review): what accepting a compensation negotiation agrees to -- the terms and any
             revenue share -- shown before the accept button, not only on My Organizations. -->
        <CompensationTermsSummary
            v-if="request.type == RequestTypeEnum.organizationCounsellorCompensationChange && request.proposedTerms"
            class="mt-2"
            :terms="request.proposedTerms"
        />

        <div
            v-if="request.type == RequestTypeEnum.dobChange"
            class="text-xs text-gray-500 mt-2"
        >{{ t('requests.badge.dob_proposed', {
            proposed: request.dobChange?.newDob ? (formatDateString(request.dobChange.newDob) || '--') : '--',
            current: request.dobChange?.priorDob ? (formatDateString(request.dobChange.priorDob) || '--') : '--',
        }) }}</div>

        <div
            v-if="request.type == RequestTypeEnum.ageVerification"
            class="text-xs text-gray-500 mt-2 space-y-1"
        >
            <div>{{ t('requests.badge.dob_attested', { date: request.ageVerification?.attestedDob ? (formatDateString(request.ageVerification.attestedDob) || '--') : '--' }) }}</div>
            <div v-if="request.ageVerification?.attestation" class="text-gray-700 italic">"{{ request.ageVerification.attestation }}"</div>
            <a
                v-if="request.ageVerification?.documentUrl"
                :href="request.ageVerification.documentUrl"
                target="_blank"
                rel="noopener"
                class="inline-block text-blue-600 hover:text-blue-800 underline"
            >{{ t('requests.badge.view_document') }}</a>
        </div>

        <div
            v-if="request.type == RequestTypeEnum.safeguardingException && !request.safeguardingException?.involved"
            class="text-xs text-gray-500 mt-2 space-y-1"
        >
            <div>{{ t('requests.badge.proposed_end', { date: request.safeguardingException?.proposedEndsAt ? (formatDateTime(request.safeguardingException.proposedEndsAt) || '--') : '--' }) }}</div>
            <div v-if="request.safeguardingException?.reason" class="text-gray-700 italic whitespace-pre-line">"{{ request.safeguardingException.reason }}"</div>
        </div>

        <div
            v-if="computedShowsPartyLine"
            class="flex flex-wrap gap-x-4 text-xs text-gray-500 mt-2"
        >
            <div v-if="computedIsFrom && request.to">{{ t('requests.badge.to_party', { party: partyLabel(request.to) }) }}</div>
            <div v-else-if="computedIsFrom && !request.to && nullToAdminOnlyTypes.includes(request.type)">{{ request.type == RequestTypeEnum.safeguardingException ? t('requests.badge.to_super_admin') : t('requests.badge.to_any_admin') }}</div>
            <div v-if="computedIsTo && request.from">{{ t('requests.badge.from_party', { party: partyLabel(request.from) }) }}</div>
        </div>

        <div v-if="computedStatus" class="text-xs text-gray-500 mt-2">{{ computedStatus }}</div>
        <div v-if="request.rejectionReason" class="text-xs text-gray-700 mt-1 whitespace-pre-line break-words">{{ t('requests.badge.rejection_reason', { reason: request.rejectionReason }) }}</div>

        <SafeguardingExceptionApprovalForm
            v-if="request.status == RequestStatusEnum.pending && request.safeguardingException?.isRespondent && approving"
            :request-id="request.id"
            :safeguarding-exception="request.safeguardingException"
            :responding="responding"
            @cancel="approving = false"
            @submit="(terms) => clickedResponse('accepted', terms)"
        />

        <!-- SCRUM-526: an organisation's verification is decided on its own admin page (legal name, registration number). -->
        <div v-else-if="computedCanRespond && request.type == RequestTypeEnum.organization && request.from?.id" class="flex justify-end mt-3">
            <Link
                :href="route('administrator.organizations.show', { organization: request.from.id })"
                class="inline-flex items-center min-h-[44px] px-4 rounded-md bg-gray-800 text-white text-xs font-semibold uppercase tracking-widest hover:bg-gray-700 focus:outline-none focus:ring-2 focus:ring-indigo-500 focus:ring-offset-2"
            >{{ t('requests.badge.review_organization') }}</Link>
        </div>

        <div v-else-if="computedCanRespond" class="flex justify-end gap-2 mt-3">
            <PrimaryButton :disabled="responding" @click="clickedAccept">{{ t('requests.badge.accept') }}</PrimaryButton>
            <DangerButton :disabled="responding" @click="clickedReject">{{ t('requests.badge.reject') }}</DangerButton>
        </div>
    </div>

    <ConfirmDialog v-bind="confirmDialog" @confirm="confirm" @cancel="cancel" />

    <Alert
        :show="alertData.show"
        :type="alertData.type"
        :message="alertData.message"
        :time="alertData.time"
        @close="clearAlertData"
    />
</template>