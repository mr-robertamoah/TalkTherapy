// SCRUM-515: what the therapy page's header offers, as a pure function (tested in tests/js/therapyActions.test.mjs).
// TherapyActions.vue turns the keys into words and events. The gates are the old Actions panel's and the participants
// section's, unchanged -- the server still decides every one of them.
//
//   therapyActions(viewer) -> { primary: [{ key }], menu: [{ key, danger? }] }
//
// primary: "open_chat" for every participant, then at most one role action -- the first that applies of
// create_session (a counsellor), request_counsellor (a client, or a group's creator, with no counsellor), propose_time
// (a 1:1 participant with a counsellor), offer_help (a counsellor not on the therapy who may offer), join_group
// (someone not in the group). menu: the rest, the destructive ones (end, leave, delete) last.

export function therapyActions({
    therapyType = 'individual',
    therapy = {},
    isUser = false, // the client, or the group's creator
    isCounsellor = false, // a counsellor of this therapy
    isParticipant = false,
    isAdminViewer = false, // an administrator who takes no part in it (SCRUM-491) -- the server's viewerActsAsAdmin (SCRUM-587)
    isInSession = false,
    signedIn = false,
    viewerIsCounsellor = false, // the viewer has a counsellor profile
    activeSession = null,
    pendingSessionScheduleProposal = null,
    counsellor = null,
    counsellors = [],
    pendingRequest = null,
    pendingMembershipRequest = null,
    linkInvitation = null,
} = {}) {
    const isGroup = therapyType === 'group'
    const ended = therapy?.status === 'ENDED'
    const roomForSessions = therapy?.maxSessions > therapy?.sessionsHeld
    // SCRUM-288: no new sessions, proposals or settings changes while paused for a missing guardian (the viewer's own,
    // or this 1:1's client). Report, end and delete stay.
    const paused = !!(therapy?.viewerAccessPaused || therapy?.clientAccessPaused)
    const hasCounsellor = isGroup ? !!counsellors?.length : !!counsellor
    const acting = !ended && !isAdminViewer

    const canCreateSession = acting && isCounsellor && !paused && roomForSessions
    // A 1:1 only, and only once it has a counsellor to propose to (review B2).
    const canProposeTime = acting && !isGroup && hasCounsellor && isParticipant && !paused && !activeSession
        && !pendingSessionScheduleProposal && roomForSessions
    const canRequestCounsellor = !ended && isUser && !hasCounsellor
        && (isGroup ? !!therapy?.canTakeCounsellor : !pendingRequest)
    // SCRUM-389 / the participants section: a counsellor not on it -- a 1:1 with no counsellor and nothing pending, or a
    // group whose card would offer to help (the server's viewer.action).
    const canOfferHelp = !ended && !isUser && !isParticipant && !isAdminViewer && (isGroup
        ? therapy?.viewer?.action === 'offer'
        : viewerIsCounsellor && !hasCounsellor && !pendingRequest)
    const canJoinGroup = isGroup && signedIn && !isParticipant && !therapy?.isMember
        && (!!linkInvitation || (!pendingMembershipRequest && !ended))

    const notInSession = acting && !isInSession
    // Only the group's creator may end it (EnsureCanUpdateTherapyAction).
    const canEnd = notInSession && (isGroup ? isUser : isParticipant) && !!therapy?.sessionsHeld
    const canUpdate = notInSession && isUser && !paused
    const canDelete = isAdminViewer || (notInSession && isUser)
    // SCRUM-73: an ordinary member may leave while the group runs.
    const canLeave = isGroup && !!therapy?.isMember && !ended

    const role = [
        canCreateSession && 'create_session',
        canRequestCounsellor && 'request_counsellor',
        canProposeTime && 'propose_time',
        canOfferHelp && 'offer_help',
        canJoinGroup && 'join_group',
    ].find(Boolean)

    const primary = [isParticipant && 'open_chat', role].filter(Boolean).map((key) => ({ key }))

    const menu = [
        // A counsellor whose main button is "Create session" can still propose a time.
        canProposeTime && role !== 'propose_time' && { key: 'propose_time' },
        acting && isCounsellor && { key: 'create_discussion' },
        canUpdate && { key: 'update' },
        // SCRUM-347: every participant may report -- no confirmation, it opens the report form.
        isParticipant && !isAdminViewer && { key: 'report' },
        canEnd && { key: 'end', danger: true },
        canLeave && { key: 'leave', danger: true },
        canDelete && { key: 'delete', danger: true },
    ].filter(Boolean)

    return { primary, menu }
}

// The header's status chip: ended, paused (a missing guardian, SCRUM-288), waiting for a counsellor (a therapy not
// started that has none yet -- a group stays PENDING until its first session even with one), or active.
export function therapyState({ therapyType = 'individual', therapy = {}, counsellor = null, counsellors = [] } = {}) {
    if (therapy?.status === 'ENDED') return 'ended'
    if (therapy?.viewerAccessPaused || therapy?.clientAccessPaused) return 'paused'
    const hasCounsellor = therapyType === 'group' ? !!counsellors?.length : !!counsellor
    if (therapy?.status === 'PENDING' && !hasCounsellor) return 'waiting'

    return 'active'
}

// SCRUM-525: what an empty sessions, topics or discussions card offers as its next step -- only what the header already
// offers this viewer (therapyActions' keys), so an empty list never shows a button its viewer can't use:
//   session: 'create_session' | 'propose_time' | null, topic: 'open_chat' | null (topics are added in the chat),
//   discussion: 'create_discussion' | null.
export function emptyListActions({ primary = [], menu = [] } = {}) {
    const keys = new Set([...primary, ...menu].map((item) => item.key))
    const first = (...candidates) => candidates.find((key) => keys.has(key)) ?? null

    return {
        session: first('create_session', 'propose_time'),
        topic: first('open_chat'),
        discussion: first('create_discussion'),
    }
}
