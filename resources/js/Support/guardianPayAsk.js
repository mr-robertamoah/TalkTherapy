// SCRUM-624 (SCRUM-593 M6): the ward's "Ask a guardian to pay" (AskGuardianToPay.vue) -- pure, so it runs in Node tests.
// `state` is the server's guardianPayAsk / paymentRequiredGuardianAsk prop (GetGuardianPaymentAskStateAction): null when
// the viewer has no guardian to ask, else { asked: [keys] } -- the places asked for in the last day, as the pay cards'
// keys ("therapy-5", "group_therapy-2", "session-9").

// The route a place is asked for on, per its subject.
export const ASK_ROUTES = {
    therapy: 'therapies.guardian_payment.ask',
    group_therapy: 'group.therapies.guardian_payment.ask',
    session: 'sessions.guardian_payment.ask',
}

export function askRouteFor(subject) {
    return Object.hasOwn(ASK_ROUTES, subject ?? '') ? ASK_ROUTES[subject] : null
}

// A therapy page's own place: its 1:1 therapy, or the viewer's place in the group.
export function payableSubject(therapyType) {
    return therapyType === 'group' ? 'group_therapy' : 'therapy'
}

export function askKey(subject, id) {
    return `${subject}-${id}`
}

// Whether the viewer has a guardian they could ask (the button shows beside their own pay button).
export function canAskGuardian(state, subject, id) {
    return !!state && Array.isArray(state.asked) && !!askRouteFor(subject) && id != null && id !== ''
}

// Whether they asked for this place in the last day (the button reads "Asked your guardian").
export function wasAsked(state, subject, id) {
    return canAskGuardian(state, subject, id) && state.asked.includes(askKey(subject, id))
}

// After a successful ask: adds the place to `state` (the page's own prop object, reactive), so every button on the page
// -- the session dialog switching between sessions, say -- agrees until the next visit brings the server's list. Returns
// the state; does nothing without one.
export function markAsked(state, subject, id) {
    if (!canAskGuardian(state, subject, id)) return state

    const key = askKey(subject, id)
    if (!state.asked.includes(key)) state.asked.push(key)

    return state
}
