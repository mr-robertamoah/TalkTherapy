// SCRUM-517: the rules the individual and group therapy forms share, in create and edit (formerly
// Composables/useTherapyFormValidation.js for edit, and a copy inline in each create form). Free of Vue so the Node
// tests can run them. Values mirror useEnums()' PaymentTypeEnum / SessionTypeEnum.

const PAID = 'PAID'
const FREE = 'FREE'
const ONCE = 'ONCE'
const PERIODIC = 'PERIODIC'

// The first problem with the form's values, as a code -- 'name', 'payment_details', 'free_public', 'once_per_therapy',
// 'periodic_max' or 'sponsored_members' (the forms word it: therapy_forms.shared.problems.*) -- or null when there is
// none. The server checks all of these again (EnsureTherapyDataIsValidAction); this only saves a round trip.
// SCRUM-595: `sponsoredMembersRequired` -- a new group's form while organisations are on: a paid group's creator must
// choose whether it accepts members whose organisation pays for them (acceptsSponsoredMembers true or false).
export function therapyFormError(form, { sponsoredMembersRequired = false } = {}) {
    if (!form.name) return 'name'

    if (form.paymentType == PAID && !(form.amount && form.currency && form.per)) return 'payment_details'

    if (form.paymentType == FREE && !form.public) return 'free_public'

    if (form.paymentType == PAID && form.sessionType == ONCE && form.per !== 'PER_THERAPY') return 'once_per_therapy'

    if (form.sessionType == PERIODIC && (!form.maxSessions || form.maxSessions < 2)) return 'periodic_max'

    if (sponsoredMembersRequired && form.paymentType == PAID && typeof form.acceptsSponsoredMembers !== 'boolean') return 'sponsored_members'

    return null
}

// What an edit form hides once a session has been held -- unchanged from the old Update*TherapyFormModal: the session
// type, the maximum sessions and the payment details (per, currency, amount, in-person amount). The payment type
// select itself stays (the server refuses changing it: EnsureTherapyDataIsValidAction). A create form locks nothing.
// SCRUM-592: the payment details also lock once someone has paid (`priceLocked`, from the server -- which refuses the
// change itself: EnsureTherapyPriceCanChangeAction).
export function lockedAfterFirstSession({ editing, sessionsHeld, priceLocked = false }) {
    const locked = !!editing && !!sessionsHeld

    return {
        sessionType: locked,
        maxSessions: locked,
        paymentDetails: locked || (!!editing && !!priceLocked),
    }
}

// SCRUM-592 (review): whether a FREE session of this public therapy is readable by anyone signed in -- the session
// form's warning. Only where a free session is actually open: no strict payment gate at all, or a strict gate per
// session (SCRUM-597: a free session of a per-session therapy is never gated). Under a strict per-therapy gate one
// payment covers every session and a free one stays closed.
export function freeSessionIsPublic(therapy) {
    if (!therapy?.public) return false

    const data = therapy.paymentData ?? {}

    return !data.strictPaymentGate || data.per === 'PER_SESSION'
}
