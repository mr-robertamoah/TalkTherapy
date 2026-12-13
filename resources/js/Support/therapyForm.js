// SCRUM-517: the rules the individual and group therapy forms share, in create and edit (formerly
// Composables/useTherapyFormValidation.js for edit, and a copy inline in each create form). Free of Vue so the Node
// tests can run them. Values mirror useEnums()' PaymentTypeEnum / SessionTypeEnum.

const PAID = 'PAID'
const FREE = 'FREE'
const ONCE = 'ONCE'
const PERIODIC = 'PERIODIC'

// The first problem with the form's values, as the message to show, or null when there is none. The server checks
// all of these again (EnsureTherapyDataIsValidAction); this only saves a round trip.
export function therapyFormError(form) {
    if (!form.name) {
        return 'Name is required for a therapy.'
    }

    if (form.paymentType == PAID && !(form.amount && form.currency && form.per)) {
        return 'Amount, currency and per what? All of these are required since you selected PAID payment type.'
    }

    if (form.paymentType == FREE && !form.public) {
        return 'FREE payment types requires that you set public to true.'
    }

    if (form.paymentType == PAID && form.sessionType == ONCE && form.per !== 'PER_THERAPY') {
        return 'Since ONCE and PAID have been selected for session and payment types respectively, you must select per THERAPY.'
    }

    if (form.sessionType == PERIODIC && (!form.maxSessions || form.maxSessions < 2)) {
        return 'Since PERIODIC has been selected for the session type, the maximum number of sessions must be at least 2.'
    }

    return null
}

// What an edit form hides once a session has been held -- unchanged from the old Update*TherapyFormModal: the session
// type, the maximum sessions and the payment details (per, currency, amount, in-person amount). The payment type
// select itself stays (the server refuses changing it: EnsureTherapyDataIsValidAction). A create form locks nothing.
export function lockedAfterFirstSession({ editing, sessionsHeld }) {
    const locked = !!editing && !!sessionsHeld

    return {
        sessionType: locked,
        maxSessions: locked,
        paymentDetails: locked,
    }
}
