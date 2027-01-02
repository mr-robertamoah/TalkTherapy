import { computed, ref } from 'vue'
import { usePage } from '@inertiajs/vue3'
import axios from 'axios'
import { t } from '@/Support/i18n'
import { coveredBeforeOptOut, sessionOrganisationCover } from '@/Support/organisationPays.js'

const STATUS_MESSAGES = {
    SUCCESS: 'Your payment was successful.',
    FAILED: 'Your payment failed. Please try again.',
    // Neither the backend nor this banner ever treats ABANDONED/PENDING as a permanent failure --
    // an async webhook can still resolve it to SUCCESS after the user lands back here.
    ABANDONED: 'We have not yet confirmed your payment. If you completed checkout, this may update shortly -- otherwise, feel free to try again.',
    PENDING: 'We have not yet confirmed your payment. If you completed checkout, this may update shortly -- otherwise, feel free to try again.',
}

// SCRUM-612: paid after the price changed -- not accepted, refunded automatically. A function, so the words are read
// when shown (literal key: tests/js/i18n.test.mjs).
const PRICE_CHANGED_MESSAGE = () => t('payments.price_changed_refund.banner')
// SCRUM-595: paid after the place was already paid for -- not accepted, refunded; the place stays paid (not a failure).
const ALREADY_PAID_MESSAGE = () => t('payments.already_paid_refund.banner')

// Read-only wording for the counsellor-facing status indicator (never terminal-failure-sounding
// for ABANDONED/PENDING, matching the client-facing banner's wording above).
const STATUS_LABELS = {
    SUCCESS: 'Paid',
    FAILED: 'Payment failed',
}

function paymentStatusLabel(status) {
    return STATUS_LABELS[status] ?? 'Awaiting payment'
}

// SCRUM-222/TT-7.4-retry: FAILED and ABANDONED are both non-terminal (STATUS_MESSAGES above
// already treats them as recoverable) -- a client whose last attempt landed in either status
// should see distinct "try payment again" copy on the pay button, not the same generic "pay now"
// wording shown before any attempt at all. Shared here (like paymentStatusLabel above) since both
// TherapyPaymentDetails.vue and UnifiedTherapy.vue's session-actions modal need the identical check.
// SCRUM-612: PRICE_CHANGED too -- that payment was refunded, and the new price is still to pay.
function isRetryStatus(status) {
    return status === 'FAILED' || status === 'ABANDONED' || status === 'PRICE_CHANGED'
}

// Owns the initiate/redirect/status/dismiss logic shared by TherapyPaymentDetails.vue (PER_THERAPY
// pay action) and UnifiedTherapy.vue's session-actions modal (PER_SESSION pay action), so neither
// embeds this logic itself and the other reuses it.
export default function usePayment(therapy, therapyType = 'individual') {
    const initiating = ref(false)
    const statusDismissed = ref(false)
    const requestingRefund = ref(false)

    const computedTherapy = computed(() => therapy.value?.data ? therapy.value.data : therapy.value)

    const transactionStatus = computed(() => {
        if (statusDismissed.value) return null
        return usePage().props.transactionStatus ?? null
    })

    const statusBannerType = computed(() => ['SUCCESS', 'ALREADY_PAID'].includes(transactionStatus.value) ? 'success' : 'failed')

    const statusBannerMessage = computed(() => {
        if (transactionStatus.value === 'PRICE_CHANGED') return PRICE_CHANGED_MESSAGE()
        if (transactionStatus.value === 'ALREADY_PAID') return ALREADY_PAID_MESSAGE()

        return STATUS_MESSAGES[transactionStatus.value] ?? ''
    })

    function dismissStatus() {
        statusDismissed.value = true
    }

    // SCRUM-242/TT-7.3b-k: a retainer-covered engagement (TT-7.3b-f1) never needs a client
    // payment -- orgRetainerCoverage (TherapyResource) is truthy for exactly that case, at the
    // therapy level, regardless of which session is in context. SCRUM-616: a one-to-one therapy only
    // (GroupTherapyResource never sends it -- a retainer covers no group place).
    // SCRUM-616 (review): and a session that started before the client turned the cover down (per session only).
    function isOrgRetainerCovered(session = null) {
        return !!computedTherapy.value?.orgRetainerCoverage ||
            (computedTherapy.value?.paymentData?.per === 'PER_SESSION' && coveredBeforeOptOut(computedTherapy.value?.orgCoverOptOut, session))
    }

    // TT-7.4d-b/SCRUM-259: an individual Therapy/Session's own `paymentStatus` field is already
    // scoped to the viewer (single-payer model -- see TherapyResource/GroupTherapyResource's own
    // comments on this), but a GroupTherapy/its Sessions' `paymentStatus` is "paid by ANY member".
    // `viewerPaymentStatus` is the per-viewer counterpart TT-7.4d-a/b added for exactly that case --
    // centralized here so every "have I paid" check below reads the right field for both shapes.
    function viewerScopedPaymentStatus(entity) {
        return therapyType === 'group' ? entity?.viewerPaymentStatus : entity?.paymentStatus
    }

    // SCRUM-594/595: a group's place can't be paid for until a counsellor would share the payment (the server refuses it).
    function paymentWaitsForCounsellor() {
        return therapyType === 'group' && !!computedTherapy.value?.paymentWaitsForCounsellor
    }

    function canPayForTherapy(isParticipant, isCounsellor) {
        return !paymentWaitsForCounsellor() &&
            computedTherapy.value?.paymentType === 'PAID' &&
            computedTherapy.value?.paymentData?.per === 'PER_THERAPY' &&
            viewerScopedPaymentStatus(computedTherapy.value) !== 'SUCCESS' &&
            !isOrgRetainerCovered() &&
            isParticipant && !isCounsellor
    }

    function canPayForSession(session, isParticipant, isCounsellor) {
        return !paymentWaitsForCounsellor() &&
            computedTherapy.value?.paymentData?.per === 'PER_SESSION' &&
            session?.paymentType === 'PAID' &&
            viewerScopedPaymentStatus(session) !== 'SUCCESS' &&
            !isOrgRetainerCovered(session) &&
            isParticipant && !isCounsellor
    }

    // SCRUM-595: options.organizationId -- the member's organisation pays for their group place (pay-per-use): its saved
    // card is charged at once, with no checkout page, and the transaction comes back (its status says how it went --
    // organisationChargeAlert). Without one, the member's own checkout, as before. An options object, so a later payer
    // (SCRUM-593: a guardian paying for a ward) is one more key.
    // SCRUM-622: options.wardId -- a guardian paying for their minor ward's place (the Guardian Hub), through their own
    // checkout like a personal payment; never together with an organisation (the server refuses it).
    async function initiate(routeName, routeParam, { organizationId = null, wardId = null } = {}) {
        initiating.value = true

        try {
            const { data } = await axios.post(route(routeName, routeParam), organizationId ? { organizationId } : (wardId ? { wardId } : {}))

            if (organizationId) {
                initiating.value = false

                return data.transaction
            }

            window.location.href = data.authorizationUrl
        } catch (err) {
            initiating.value = false
            const failure = new Error(
                err.response?.data?.message ||
                'Something unfortunate happened while starting your payment. Please try again later.'
            )
            // SCRUM-583: the refusal's code (e.g. `contact_support`), for the caller to show a "Contact support" link.
            failure.code = err.response?.data?.code ?? null
            // SCRUM-622: the HTTP status (409/429 pass on their own; the Guardian Hub reloads its cards on any other).
            failure.status = err.response?.status ?? null
            throw failure
        }
    }

    // TT-7.4d-b/SCRUM-259: a GroupTherapy charge must POST to its own dedicated
    // transactions.initiate.group_therapy route (`/group-therapies/{groupTherapyId}/transactions`)
    // -- TransactionController::getFor() resolves the payable strictly by which route param is
    // present, so posting a GroupTherapy's id to the individual-Therapy route instead would either
    // 404 or, worse, resolve a completely different Therapy record that happens to share the same
    // id. This was unreachable before this ticket lifted usePayment.js's `therapyType !== 'group'`
    // exclusion, so no GroupTherapy id had ever reached this call before.
    function payForTherapy(options = {}) {
        return initiate(
            therapyType === 'group' ? 'transactions.initiate.group_therapy' : 'transactions.initiate.therapy',
            computedTherapy.value.id,
            options
        )
    }

    function payForSession(session, options = {}) {
        return initiate('transactions.initiate.session', session.id, options)
    }

    // SCRUM-595: the organisations that would pay for the viewer's place in a group, per use (GroupTherapyResource's
    // organizationPayers -- only ever the viewer's own, and empty unless the group accepts them).
    const organisationPayers = computed(() => (therapyType === 'group' ? (computedTherapy.value?.organizationPayers ?? []) : []))

    // SCRUM-616: the same for one session of a group paid per session, at that session's price -- { payers, refusal }
    // (Support/organisationPays.js sessionOrganisationCover). Never anything for a one-to-one therapy.
    function organisationCoverFor(session) {
        return therapyType === 'group' ? sessionOrganisationCover(computedTherapy.value, session) : { payers: [], refusal: null }
    }

    // TT-7.7b/SCRUM-250: `entity` is whatever exposes `paymentStatus`/`transactionId`/
    // `refundRequestStatus` -- the Therapy resource itself for PER_THERAPY, or a Session resource
    // for PER_SESSION -- mirrors canPayForTherapy/canPayForSession's own split by taking the
    // already-resolved object rather than re-deriving PER_THERAPY/PER_SESSION here.
    //
    // TT-7.7e/SCRUM-253 (found during Playwright QA): `!entity?.refundStatus` is required here --
    // without it, a transaction that's already been successfully refunded (refundStatus ===
    // 'SUCCESS') still showed "request a refund", since refundRequestStatus only reflects the
    // ASK-time request's own status and is never set for a refund created any other way (e.g. an
    // already-approved one). EnsureTransactionIsRefundEligibleAction already blocks a second
    // refund server-side, but the control shouldn't invite the client to try in the first place.
    //
    // TT-7.4d-c/SCRUM-260: routed through viewerScopedPaymentStatus() (not a raw `entity?.paymentStatus`
    // read) now that a GroupTherapy/its Sessions can reach this too -- otherwise a member's own
    // refund-request eligibility would be judged by a co-member's payment instead of their own.
    // `refundRequestStatus`/`refundStatus` are already viewer-scoped at the resource level for both
    // shapes, so no equivalent branching is needed for those two.
    function canRequestRefund(entity, isParticipant, isCounsellor) {
        return isParticipant && !isCounsellor &&
            viewerScopedPaymentStatus(entity) === 'SUCCESS' &&
            !entity?.refundRequestStatus &&
            !entity?.refundStatus &&
            !!entity?.transactionId &&
            // SCRUM-620 (SCRUM-593): only the person who paid may ask -- not a ward whose guardian paid.
            entity?.viewerIsPayer !== false
    }

    async function requestRefund(transactionId, reason) {
        requestingRefund.value = true

        try {
            const { data } = await axios.post(route('transactions.refund_request.store', transactionId), { reason })
            return data
        } catch (err) {
            throw new Error(
                err.response?.data?.message ||
                'Something unfortunate happened while submitting your refund request. Please try again later.'
            )
        } finally {
            requestingRefund.value = false
        }
    }

    return {
        initiating,
        requestingRefund,
        transactionStatus,
        statusBannerType,
        statusBannerMessage,
        dismissStatus,
        viewerScopedPaymentStatus,
        canPayForTherapy,
        canPayForSession,
        canRequestRefund,
        isOrgRetainerCovered,
        payForTherapy,
        payForSession,
        organisationPayers,
        organisationCoverFor,
        paymentWaitsForCounsellor,
        requestRefund,
        paymentStatusLabel,
        isRetryStatus,
        // SCRUM-221/TT-7.5a: exported directly (not just via payForTherapy/payForSession) for
        // PaymentRequiredBanner.vue -- it only ever has a bare therapy id (never the full
        // resource this composable's other callers pass in), so it calls this the same way
        // payForTherapy()/payForSession() do internally, rather than reimplementing it.
        initiate,
    }
}
