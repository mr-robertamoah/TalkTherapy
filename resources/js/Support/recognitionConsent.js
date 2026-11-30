// TT-7.11f/SCRUM-476: a counsellor's own consent controls for their recognitions (OwnRecognitionsCard on their profile).
// The rows come from OwnCounsellorRecognitionResource. A pending one is answered through its consent request
// (requests.respond: accepted | rejected); afterwards the counsellor withdraws or opts back in through
// counsellor.recognitions.consent (withdraw | restore) -- CounsellorRecognitionConsentEnum's transitions.
//
// SCRUM-484 (TT-9.3f): the wording (the badge, each state, the buttons and what they say when done) is in
// lang/en/counsellors.php (`counsellors.recognition.*`), worded by RecognitionBadge and OwnRecognitionsCard; this file
// keeps the logic, so it still runs in Node tests. Your Data's summary (consentSummary) moves with Your Data's slice.

// What the counsellor can do now. Each: { key, wording, kind: 'respond' | 'consent', value, primary } -- `wording` names
// the button's line (counsellors.recognition.consent.action.*): a pending withdraw reads "Don't feature me", an accepted
// one "Stop featuring me".
export function consentActions(recognition) {
    if (!recognition) return []

    switch (recognition.consent) {
        case 'pending':
            // Answered through its request; without one (it was closed) they can still say no.
            return recognition.consentRequestId
                ? [
                    { key: 'accept', wording: 'agree', kind: 'respond', value: 'accepted', primary: true },
                    { key: 'decline', wording: 'dont_feature', kind: 'respond', value: 'rejected', primary: false },
                ]
                : [{ key: 'withdraw', wording: 'dont_feature', kind: 'consent', value: 'withdraw', primary: false }]
        case 'accepted':
            return [{ key: 'withdraw', wording: 'stop', kind: 'consent', value: 'withdraw', primary: false }]
        case 'declined':
        case 'withdrawn':
            return [{ key: 'restore', wording: 'feature', kind: 'consent', value: 'restore', primary: true }]
        default:
            return []
    }
}

// Your Data's wording for each state (the counsellor's own page of what we hold).
export function consentSummary(consent) {
    return {
        pending: 'waiting for your answer on whether to feature you',
        accepted: 'you agreed to be featured',
        declined: 'you chose not to be featured',
        withdrawn: 'you stopped being featured',
    }[consent] ?? ''
}
