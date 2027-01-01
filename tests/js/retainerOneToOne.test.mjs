// SCRUM-616: a retainer covers one-to-one therapy only -- the billing form sends group therapy and the group place cap for
// pay-per-use alone -- and for a group paid per session "Paid by <organisation>" is offered per session, at its price.
import { describe, it } from 'node:test'
import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'
import { coveredBeforeOptOut, sessionCoverRefusalText, sessionOrganisationCover } from '../../resources/js/Support/organisationPays.js'
import { billingPayload } from '../../resources/js/Support/organizationStatus.js'

describe('sessionOrganisationCover', () => {
    const acme = { id: 7, name: 'Acme' }
    const perSession = {
        organizationPayers: [acme],
        sessionOrganizationCover: {
            ONLINE: { payers: [acme], refusal: null },
            IN_PERSON: { payers: [], refusal: 'over_cap' },
        },
    }

    it('offers the organisation for a session within the cap, at that session type', () => {
        assert.deepEqual(sessionOrganisationCover(perSession, { type: 'ONLINE' }), { payers: [acme], refusal: null })
    })

    it('offers nothing, and says why, for an in-person session above the cap', () => {
        assert.deepEqual(sessionOrganisationCover(perSession, { type: 'IN_PERSON' }), { payers: [], refusal: 'over_cap' })
    })

    it("falls back to the group's own answer when no per-session answer was sent (a group paid per therapy)", () => {
        assert.deepEqual(sessionOrganisationCover({ organizationPayers: [acme] }, { type: 'IN_PERSON' }), { payers: [acme], refusal: null })
        assert.deepEqual(sessionOrganisationCover({ organizationPayers: [acme], sessionOrganizationCover: null }, { type: 'ONLINE' }), { payers: [acme], refusal: null })
    })

    it('falls back to the group answer for a session whose type has no entry, and copes with nothing at all', () => {
        assert.deepEqual(sessionOrganisationCover(perSession, { type: 'OTHER' }), { payers: [acme], refusal: null })
        assert.deepEqual(sessionOrganisationCover(perSession, null), { payers: [acme], refusal: null })
        assert.deepEqual(sessionOrganisationCover(null, { type: 'ONLINE' }), { payers: [], refusal: null })
    })
})

describe('sessionCoverRefusalText', () => {
    const t = (key) => `[${key}]`

    it("words over_cap about the session's own price, and the other reasons as the group page does", () => {
        assert.equal(sessionCoverRefusalText('over_cap', t), '[therapy.sponsored_members.not_covered_over_cap_session]')
        assert.equal(sessionCoverRefusalText('own_group', t), '[therapy.sponsored_members.not_covered_own_group]')
        assert.equal(sessionCoverRefusalText('no_cap', t), '[therapy.sponsored_members.not_covered_no_cap]')
        assert.equal(sessionCoverRefusalText(null, t), '')
    })

    it('uses keys that exist in lang/en', () => {
        const english = readFileSync(new URL('../../lang/en/therapy.php', import.meta.url), 'utf8')
        assert.match(english, /'not_covered_over_cap_session' =>/)
    })
})

describe('billingPayload', () => {
    const form = { mode: 'PAY_PER_USE', per: 'PER_SESSION', includeGroupTherapies: true, groupPlaceCap: '50', groupPlaceCapCurrency: 'GHS' }

    it('sends group therapy and the cap for pay-per-use', () => {
        assert.deepEqual(billingPayload(form), { mode: 'PAY_PER_USE', per: 'PER_SESSION', includeGroupTherapies: true, groupPlaceCap: '50', groupPlaceCapCurrency: 'GHS' })
    })

    it('sends no cap without one typed, or with group therapy left out', () => {
        assert.deepEqual(billingPayload({ ...form, groupPlaceCap: '' }), { mode: 'PAY_PER_USE', per: 'PER_SESSION', includeGroupTherapies: true })
        assert.deepEqual(billingPayload({ ...form, includeGroupTherapies: false }), { mode: 'PAY_PER_USE', per: 'PER_SESSION', includeGroupTherapies: false })
    })

    it('sends a retainer with no granularity, but with group therapy and the cap (group places per use, decision A)', () => {
        assert.deepEqual(billingPayload({ ...form, mode: 'RETAINER' }), { mode: 'RETAINER', per: null, includeGroupTherapies: true, groupPlaceCap: '50', groupPlaceCapCurrency: 'GHS' })
        assert.deepEqual(billingPayload({ ...form, mode: 'RETAINER', includeGroupTherapies: false }), { mode: 'RETAINER', per: null, includeGroupTherapies: false })
    })
})

describe('coveredBeforeOptOut', () => {
    const optOut = { declined: true, declinedAt: '2027-01-10T12:00:00Z' }

    it('is a session that started before the opt-out', () => {
        assert.equal(coveredBeforeOptOut(optOut, { startTime: '2027-01-10T11:30:00Z' }), true)
        assert.equal(coveredBeforeOptOut(optOut, { startTime: '2027-01-10T12:00:00Z' }), false)
        assert.equal(coveredBeforeOptOut(optOut, { startTime: '2027-01-11T09:00:00Z' }), false)
    })

    it('is nothing without an opt-out, a date or a session', () => {
        assert.equal(coveredBeforeOptOut(null, { startTime: '2027-01-10T11:30:00Z' }), false)
        assert.equal(coveredBeforeOptOut({ declined: false }, { startTime: '2027-01-10T11:30:00Z' }), false)
        assert.equal(coveredBeforeOptOut(optOut, null), false)
    })
})
