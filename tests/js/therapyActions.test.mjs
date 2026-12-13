// SCRUM-515: the therapy page header's action policy (resources/js/Support/therapyActions.js) -- one case per persona in
// documentation/features/therapy-page-layout.md, plus paused, ended, in session, an administrator and an invitation link.
// Run with `npm run test:js`.
import { describe, it } from 'node:test'
import assert from 'node:assert/strict'
import { therapyActions, therapyState } from '../../resources/js/Support/therapyActions.js'

const keys = ({ primary, menu }) => ({ primary: primary.map((a) => a.key), menu: menu.map((a) => a.key) })

const running = { status: 'IN_SESSION', maxSessions: 5, sessionsHeld: 1 }
const fresh = { status: 'PENDING', maxSessions: 5, sessionsHeld: 0 }
const DR = { id: 1 }

const client = (overrides = {}) => ({ therapyType: 'individual', therapy: running, isUser: true, isParticipant: true, signedIn: true, counsellor: DR, ...overrides })
const counsellorOf = (overrides = {}) => ({ therapyType: 'individual', therapy: running, isCounsellor: true, isParticipant: true, signedIn: true, viewerIsCounsellor: true, counsellor: DR, ...overrides })
const groupCreator = (overrides = {}) => ({ therapyType: 'group', therapy: { ...running, canTakeCounsellor: true }, isUser: true, isParticipant: true, signedIn: true, counsellors: [DR], ...overrides })
const groupCounsellor = (overrides = {}) => ({ therapyType: 'group', therapy: running, isCounsellor: true, isParticipant: true, signedIn: true, viewerIsCounsellor: true, counsellors: [DR], ...overrides })
const member = (overrides = {}) => ({ therapyType: 'group', therapy: { ...running, isMember: true }, isParticipant: true, signedIn: true, counsellors: [DR], ...overrides })

describe('therapyActions: the personas', () => {
    it('a 1:1 client with a counsellor: Open chat and Propose a time; the rest in More, destructive last', () => {
        assert.deepEqual(keys(therapyActions(client())), {
            primary: ['open_chat', 'propose_time'],
            menu: ['update', 'report', 'end', 'delete'],
        })
    })

    it('a 1:1 client with no counsellor: Request a counsellor, never Propose a time (review B2)', () => {
        assert.deepEqual(keys(therapyActions(client({ therapy: fresh, counsellor: null }))), {
            primary: ['open_chat', 'request_counsellor'],
            menu: ['update', 'report', 'delete'],
        })
    })

    it('a 1:1 client whose counsellor offer is waiting: no Request (the offer is answered in Participants)', () => {
        assert.deepEqual(keys(therapyActions(client({ therapy: fresh, counsellor: null, pendingRequest: { id: 9 } }))).primary, ['open_chat'])
    })

    it('a 1:1 counsellor: Create session, with Propose a time and Create discussion in More', () => {
        assert.deepEqual(keys(therapyActions(counsellorOf())), {
            primary: ['open_chat', 'create_session'],
            menu: ['propose_time', 'create_discussion', 'report', 'end'],
        })
    })

    it('a group creator with no counsellor: Request a counsellor; edits, ends and deletes from More', () => {
        assert.deepEqual(keys(therapyActions(groupCreator({ counsellors: [] }))), {
            primary: ['open_chat', 'request_counsellor'],
            menu: ['update', 'report', 'end', 'delete'],
        })
    })

    it('a group creator with a counsellor: Open chat only', () => {
        assert.deepEqual(keys(therapyActions(groupCreator())).primary, ['open_chat'])
    })

    it('a group counsellor: Create session; no end (only the creator ends a group)', () => {
        assert.deepEqual(keys(therapyActions(groupCounsellor())), {
            primary: ['open_chat', 'create_session'],
            menu: ['create_discussion', 'report'],
        })
    })

    it('a group member: Open chat; report and leave in More', () => {
        assert.deepEqual(keys(therapyActions(member())), { primary: ['open_chat'], menu: ['report', 'leave'] })
    })

    it('someone not in the group: Join group, nothing else', () => {
        assert.deepEqual(keys(therapyActions({ therapyType: 'group', therapy: running, signedIn: true, counsellors: [DR] })), {
            primary: ['join_group'],
            menu: [],
        })
    })

    it('a counsellor who may offer on a group: Offer to help, ahead of Join (review S4)', () => {
        const viewer = { therapyType: 'group', therapy: { ...running, viewer: { action: 'offer' } }, signedIn: true, viewerIsCounsellor: true }
        assert.deepEqual(keys(therapyActions(viewer)).primary, ['offer_help'])
    })

    it('a counsellor on a public 1:1 with no counsellor: Offer to help; not once their offer waits', () => {
        const viewer = { therapyType: 'individual', therapy: fresh, signedIn: true, viewerIsCounsellor: true }
        assert.deepEqual(keys(therapyActions(viewer)).primary, ['offer_help'])
        assert.deepEqual(keys(therapyActions({ ...viewer, pendingRequest: { id: 3 } })).primary, [])
    })
})

describe('therapyActions: states', () => {
    it('paused (a missing guardian): no new sessions, proposals or edits; report, end and delete stay', () => {
        const paused = { ...running, viewerAccessPaused: true }
        assert.deepEqual(keys(therapyActions(client({ therapy: paused }))), { primary: ['open_chat'], menu: ['report', 'end', 'delete'] })
        assert.deepEqual(keys(therapyActions(counsellorOf({ therapy: { ...running, clientAccessPaused: true } }))), {
            primary: ['open_chat'],
            menu: ['create_discussion', 'report', 'end'],
        })
    })

    it('ended: Open chat and Make a report only', () => {
        const ended = { ...running, status: 'ENDED' }
        assert.deepEqual(keys(therapyActions(client({ therapy: ended }))), { primary: ['open_chat'], menu: ['report'] })
        assert.deepEqual(keys(therapyActions(member({ therapy: { ...ended, isMember: true } }))), { primary: ['open_chat'], menu: ['report'] })
        assert.deepEqual(keys(therapyActions({ therapyType: 'group', therapy: ended, signedIn: true })).primary, [])
    })

    it('in session: no end, edit or delete; nothing proposed over an active session', () => {
        assert.deepEqual(keys(therapyActions(client({ isInSession: true, activeSession: { id: 4 } }))), { primary: ['open_chat'], menu: ['report'] })
    })

    it('no sessions left: no Create session or Propose a time', () => {
        const full = { ...running, maxSessions: 1, sessionsHeld: 1 }
        assert.deepEqual(keys(therapyActions(counsellorOf({ therapy: full }))).primary, ['open_chat'])
        assert.deepEqual(keys(therapyActions(client({ therapy: full }))).primary, ['open_chat'])
    })

    it('a waiting proposal: no second Propose a time', () => {
        assert.deepEqual(keys(therapyActions(client({ pendingSessionScheduleProposal: { id: 2 } }))).primary, ['open_chat'])
    })

    it('an administrator outside the therapy: only Delete, in More, whatever its state', () => {
        for (const therapy of [running, { ...running, status: 'ENDED' }]) {
            assert.deepEqual(keys(therapyActions({ therapyType: 'individual', therapy, isAdminViewer: true, signedIn: true, counsellor: DR })), {
                primary: [],
                menu: ['delete'],
            })
        }
    })

    it('an invitation link: Join group, even past a pending request; not once a member', () => {
        const invited = { therapyType: 'group', therapy: running, signedIn: true, linkInvitation: { uuid: 'abc' }, pendingMembershipRequest: { id: 1 } }
        assert.deepEqual(keys(therapyActions(invited)).primary, ['join_group'])
        assert.deepEqual(keys(therapyActions({ ...invited, therapy: { ...running, isMember: true } })).primary, [])
    })

    it('a pending join request (no invitation) or a guest: no Join group', () => {
        assert.deepEqual(keys(therapyActions({ therapyType: 'group', therapy: running, signedIn: true, pendingMembershipRequest: { id: 1 } })).primary, [])
        assert.deepEqual(keys(therapyActions({ therapyType: 'group', therapy: running })).primary, [])
    })

    it('destructive items are flagged danger, the rest not', () => {
        const { menu } = therapyActions(client())
        assert.deepEqual(menu.filter((a) => a.danger).map((a) => a.key), ['end', 'delete'])
    })
})

describe('therapyState', () => {
    it('ended, then paused, then waiting for a counsellor, else active', () => {
        assert.equal(therapyState({ therapy: { status: 'ENDED', viewerAccessPaused: true } }), 'ended')
        assert.equal(therapyState({ therapy: { status: 'IN_SESSION', clientAccessPaused: true }, counsellor: DR }), 'paused')
        assert.equal(therapyState({ therapy: { status: 'PENDING' } }), 'waiting')
        assert.equal(therapyState({ therapy: { status: 'PENDING' }, counsellor: DR }), 'active')
        assert.equal(therapyState({ therapyType: 'group', therapy: { status: 'PENDING' }, counsellors: [DR] }), 'active')
        assert.equal(therapyState({ therapyType: 'group', therapy: { status: 'PENDING' }, counsellors: [] }), 'waiting')
        assert.equal(therapyState({ therapy: { status: 'IN_SESSION' }, counsellor: DR }), 'active')
    })
})
