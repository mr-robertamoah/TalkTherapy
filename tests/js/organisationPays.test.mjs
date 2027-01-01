// SCRUM-595: the group page's "organisation-sponsored members" line, the create form's required choice, and what a
// member is told after their organisation's card is charged for their place.
import { describe, it } from 'node:test'
import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'
import { coverRefusalText, organisationChargeAlert, organisationChargeOutcome, sponsoredMembersText } from '../../resources/js/Support/organisationPays.js'
import { therapyFormError } from '../../resources/js/Support/therapyForm.js'

describe('sponsoredMembersText', () => {
    const t = (key) => `[${key}]`

    it('words each state', () => {
        assert.equal(sponsoredMembersText('ACCEPTED', t), '[therapy.sponsored_members.accepted]')
        assert.equal(sponsoredMembersText('NOT_ACCEPTED', t), '[therapy.sponsored_members.not_accepted]')
        assert.equal(sponsoredMembersText('UNDECIDED', t), '[therapy.sponsored_members.undecided]')
    })

    it('shows nothing when the server sent nothing (a free group, or organisations are off)', () => {
        assert.equal(sponsoredMembersText(null, t), '')
        assert.equal(sponsoredMembersText(undefined, t), '')
    })

    it('uses keys that exist in lang/en', () => {
        const english = readFileSync(new URL('../../lang/en/therapy.php', import.meta.url), 'utf8')
        for (const key of ['accepted', 'not_accepted', 'undecided']) assert.match(english, new RegExp(`'${key}' =>`))
    })
})

describe('organisationChargeOutcome', () => {
    it('is done on success, pending while confirming, failed otherwise', () => {
        assert.equal(organisationChargeOutcome('SUCCESS'), 'done')
        assert.equal(organisationChargeOutcome('PENDING'), 'pending')
        assert.equal(organisationChargeOutcome('FAILED'), 'failed')
        assert.equal(organisationChargeOutcome('PRICE_CHANGED'), 'failed')
        assert.equal(organisationChargeOutcome('ALREADY_PAID'), 'already_paid')
        assert.equal(organisationChargeOutcome(undefined), 'failed')
    })
})

describe('therapyFormError and the sponsored-members choice', () => {
    const paidGroup = { name: 'Ours', paymentType: 'PAID', public: false, sessionType: 'ONCE', maxSessions: 1, amount: 10, currency: 'GHS', per: 'PER_THERAPY' }

    it('needs the choice for a paid group while organisations are on', () => {
        assert.equal(therapyFormError({ ...paidGroup, acceptsSponsoredMembers: null }, { sponsoredMembersRequired: true }), 'sponsored_members')
        assert.equal(therapyFormError({ ...paidGroup, acceptsSponsoredMembers: true }, { sponsoredMembersRequired: true }), null)
        assert.equal(therapyFormError({ ...paidGroup, acceptsSponsoredMembers: false }, { sponsoredMembersRequired: true }), null)
    })

    it("doesn't need it for a free group, or while organisations are off", () => {
        assert.equal(therapyFormError({ ...paidGroup, paymentType: 'FREE', public: true, acceptsSponsoredMembers: null }, { sponsoredMembersRequired: true }), null)
        assert.equal(therapyFormError({ ...paidGroup, acceptsSponsoredMembers: null }), null)
    })
})

describe('organisationChargeAlert', () => {
    const t = (key) => `[${key}]`

    it('tells the member how their organisation\'s charge went, as the page\'s alert', () => {
        assert.deepEqual(organisationChargeAlert('SUCCESS', t), { type: 'success', message: '[payments.organisation_pays.done]' })
        assert.deepEqual(organisationChargeAlert('PENDING', t), { type: 'success', message: '[payments.organisation_pays.pending]' })
        assert.deepEqual(organisationChargeAlert('FAILED', t), { type: 'failed', message: '[payments.organisation_pays.failed]' })
        assert.deepEqual(organisationChargeAlert('ALREADY_PAID', t), { type: 'success', message: '[payments.organisation_pays.already_paid]' })
    })
})

describe('coverRefusalText', () => {
    const t = (key) => `[${key}]`

    it('words why the organisation doesn\'t cover the place, or nothing', () => {
        assert.equal(coverRefusalText('own_group', t), '[therapy.sponsored_members.not_covered_own_group]')
        assert.equal(coverRefusalText('no_cap', t), '[therapy.sponsored_members.not_covered_no_cap]')
        assert.equal(coverRefusalText('over_cap', t), '[therapy.sponsored_members.not_covered_over_cap]')
        assert.equal(coverRefusalText(null, t), '')
        assert.equal(coverRefusalText('not_accepted', t), '')
    })

    it('uses keys that exist in lang/en', () => {
        const english = readFileSync(new URL('../../lang/en/therapy.php', import.meta.url), 'utf8')
        for (const key of ['not_covered_own_group', 'not_covered_no_cap', 'not_covered_over_cap']) assert.match(english, new RegExp(`'${key}' =>`))
    })
})
