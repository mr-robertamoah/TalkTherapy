// SCRUM-501 (TT-4.43c): resources/js/Support/openToOffers.js -- run with `npm run test:js`.
import { describe, it } from 'node:test'
import assert from 'node:assert/strict'
import { changedOfferFields, offerSwitchesApply, paymentLines, publicLocked, switchStates } from '../../resources/js/Support/openToOffers.js'

describe('offerSwitchesApply', () => {
    it('shows the switches only for a private therapy waiting for a counsellor', () => {
        assert.equal(offerSwitchesApply({ isPublic: false }), true)
        assert.equal(offerSwitchesApply({ isPublic: true }), false)
        assert.equal(offerSwitchesApply({ isPublic: false, hasCounsellor: true }), false)
        assert.equal(offerSwitchesApply({ isPublic: false, ended: true }), false)
    })
})

describe('switchStates', () => {
    it('lets anything be turned on when not blocked, the story only once open', () => {
        assert.deepEqual(switchStates({ open: false, story: false, blocked: false }), { openDisabled: false, storyDisabled: true })
        assert.deepEqual(switchStates({ open: true, story: false, blocked: false }), { openDisabled: false, storyDisabled: false })
    })

    it('while the guardian\'s block is on, nothing turns on but what is on can turn off', () => {
        assert.deepEqual(switchStates({ open: false, story: false, blocked: true }), { openDisabled: true, storyDisabled: true })
        assert.deepEqual(switchStates({ open: true, story: true, blocked: true }), { openDisabled: false, storyDisabled: false })
        assert.deepEqual(switchStates({ open: true, story: false, blocked: true }), { openDisabled: false, storyDisabled: true })
    })

    it('a story left on after the therapy was closed can still be turned off', () => {
        assert.deepEqual(switchStates({ open: false, story: true, blocked: false }), { openDisabled: false, storyDisabled: false })
    })
})

describe('publicLocked', () => {
    it('locks making it public only while blocked and private', () => {
        assert.equal(publicLocked({ isPublic: false, blocked: true }), true)
        assert.equal(publicLocked({ isPublic: true, blocked: true }), false)
        assert.equal(publicLocked({ isPublic: false, blocked: false }), false)
    })
})

describe('changedOfferFields', () => {
    it('sends nothing when neither setting changed', () => {
        assert.deepEqual(changedOfferFields({ openToOffers: true, offersShowStory: false }, { openToOffers: true, offersShowStory: false }), {})
        assert.deepEqual(changedOfferFields({ openToOffers: undefined }, { openToOffers: false, offersShowStory: false }), {})
    })

    it('sends only what changed, as booleans', () => {
        assert.deepEqual(changedOfferFields({ openToOffers: false, offersShowStory: false }, { openToOffers: true, offersShowStory: false }), { openToOffers: true })
        assert.deepEqual(changedOfferFields({ openToOffers: true, offersShowStory: true }, { openToOffers: 0, offersShowStory: true }), { openToOffers: false })
        assert.deepEqual(changedOfferFields(null, { openToOffers: true, offersShowStory: true }), { openToOffers: true, offersShowStory: true })
    })
})

describe('paymentLines', () => {
    it('words a free therapy, and a paid one without terms as just paid', () => {
        assert.deepEqual(paymentLines({ paymentType: 'FREE' }), [{ kind: 'free' }])
        assert.deepEqual(paymentLines({ paymentType: 'PAID', paymentTerms: {} }), [{ kind: 'paid' }])
        assert.deepEqual(paymentLines({ paymentType: 'PAID', paymentTerms: null }), [{ kind: 'paid' }])
    })

    it('gives the price per therapy or per session, and the in-person price only when allowed', () => {
        assert.deepEqual(paymentLines({ paymentType: 'PAID', paymentTerms: { per: 'PER_THERAPY', amount: 50, currency: 'GHS' } }), [{ kind: 'perTherapy', amount: 50, currency: 'GHS' }])
        const perSession = { per: 'PER_SESSION', amount: 30, currency: 'GHS', inPersonAmount: 60 }
        assert.deepEqual(paymentLines({ paymentType: 'PAID', paymentTerms: perSession, allowInPerson: true }), [
            { kind: 'perSession', amount: 30, currency: 'GHS' },
            { kind: 'inPerson', amount: 60, currency: 'GHS' },
        ])
        assert.deepEqual(paymentLines({ paymentType: 'PAID', paymentTerms: perSession, allowInPerson: false }), [{ kind: 'perSession', amount: 30, currency: 'GHS' }])
        assert.deepEqual(paymentLines({ paymentType: 'PAID', paymentTerms: { ...perSession, inPersonAmount: '' }, allowInPerson: true }), [{ kind: 'perSession', amount: 30, currency: 'GHS' }])
    })
})
