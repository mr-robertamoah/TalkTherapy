// SCRUM-501 (TT-4.43c): the pure rules behind the "Open to offers" switches and the counsellor's preview. The server
// decides everything that matters (EnsureCanOpenTherapyToOffersAction refuses whatever isn't allowed); these only keep
// the forms from offering what would be refused, and keep an unrelated edit from re-sending the settings.

// The switches show for a private therapy still waiting for a counsellor (a help chat never reaches these forms).
export function offerSwitchesApply({ isPublic, hasCounsellor = false, ended = false }) {
    return !isPublic && !hasCounsellor && !ended
}

// While a minor's guardian has turned offers off (decisions D6/D7), nothing can be turned on -- something already on
// may still be turned off. The story switch needs the therapy open (or is being turned off).
export function switchStates({ open, story, blocked }) {
    return {
        openDisabled: blocked && !open,
        storyDisabled: (blocked && !story) || (!open && !story),
    }
}

// "Share to public" can't be turned on while the guardian's block is on (D7) -- turning it off still can.
export function publicLocked({ isPublic, blocked }) {
    return blocked && !isPublic
}

// SCRUM-500 I2: only the settings that changed are sent, so an unrelated edit never re-runs the turn-on checks or the
// guardian's refusal. A missing initial value counts as off (a new therapy).
export function changedOfferFields(initial, current) {
    const changed = {}

    for (const key of ['openToOffers', 'offersShowStory']) {
        if (!!current[key] !== !!initial?.[key]) changed[key] = !!current[key]
    }

    return changed
}

// The preview's payment lines, by kind (the component words each with a literal key): free, or paid per therapy / per
// session -- with the in-person price only when in-person sessions are allowed and one was given -- or just "paid".
export function paymentLines({ paymentType, paymentTerms = {}, allowInPerson = false }) {
    if (paymentType === 'FREE') return [{ kind: 'free' }]

    const { amount, currency, per, inPersonAmount } = paymentTerms ?? {}
    const given = (value) => value !== undefined && value !== null && value !== ''
    if (!given(amount) || !currency) return [{ kind: 'paid' }]

    const lines = [{ kind: per === 'PER_SESSION' ? 'perSession' : 'perTherapy', amount, currency }]
    if (per === 'PER_SESSION' && allowInPerson && given(inPersonAmount)) lines.push({ kind: 'inPerson', amount: inPersonAmount, currency })

    return lines
}
