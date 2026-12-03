// SCRUM-485 (TT-9.3g): resources/js/Support/localeOffer.js -- when the one-time "use the app in your browser's
// language?" offer shows, and remembering that this device answered. Run with `npm run test:js`.
import { describe, it } from 'node:test'
import assert from 'node:assert/strict'
import {
    OFFER_COOKIE,
    answeredCookie,
    hasAnswered,
    hasLocaleChoice,
    isNoOfferRoute,
    shouldOfferLocale,
    unansweredCookie,
} from '../../resources/js/Support/localeOffer.js'

const ENGLISH_ONLY = [{ code: 'en', label: 'English' }]
const WITH_FRENCH = [{ code: 'en', label: 'English' }, { code: 'fr', label: 'Français' }]
const OFFER = { locale: 'fr', lang: 'fr', question: 'Voulez-vous… ?', switch: 'Changer', keep: "Garder l'anglais" }

// The offer's normal conditions: a guest (or an account with no language) with a French browser, French enabled,
// never answered, on an ordinary page.
const showing = { suggestedLocale: 'fr', supportedLocales: WITH_FRENCH, offer: OFFER, answered: false, routeName: 'home' }

describe('shouldOfferLocale', () => {
    it('shows when a non-English language is suggested and enabled, worded for it, unanswered, on an ordinary page', () => {
        assert.equal(shouldOfferLocale(showing), true)
    })

    it('hides with no suggestion -- a saved language, an English browser, or nothing the browser asks for is on offer', () => {
        for (const suggestedLocale of [null, undefined, '']) {
            assert.equal(shouldOfferLocale({ ...showing, suggestedLocale }), false)
        }
    })

    it('never offers English', () => {
        assert.equal(shouldOfferLocale({ ...showing, suggestedLocale: 'en', offer: { ...OFFER, locale: 'en' } }), false)
    })

    it('hides once this device has answered, either way', () => {
        assert.equal(shouldOfferLocale({ ...showing, answered: true }), false)
    })

    it('stays hidden while English is the only language enabled', () => {
        assert.equal(shouldOfferLocale({ ...showing, supportedLocales: ENGLISH_ONLY }), false)
        assert.equal(shouldOfferLocale({ ...showing, supportedLocales: [] }), false)
        assert.equal(shouldOfferLocale({ ...showing, supportedLocales: undefined }), false)
    })

    it('hides when the suggested language is not among those enabled', () => {
        assert.equal(shouldOfferLocale({ ...showing, suggestedLocale: 'tw', offer: { ...OFFER, locale: 'tw' } }), false)
    })

    it('hides without the server\'s wording for that language', () => {
        assert.equal(shouldOfferLocale({ ...showing, offer: null }), false)
        assert.equal(shouldOfferLocale({ ...showing, offer: { ...OFFER, locale: 'tw' } }), false)
    })

    it('never shows on the urgent-help pages', () => {
        for (const routeName of ['help.chat', 'administrator.help_requests']) {
            assert.equal(shouldOfferLocale({ ...showing, routeName }), false, routeName)
        }
    })

    it('shows on any other page, including when the route has no name', () => {
        for (const routeName of ['about', 'profile.show', 'login', 'helpful.page', undefined, null]) {
            assert.equal(shouldOfferLocale({ ...showing, routeName }), true, String(routeName))
        }
    })
})

describe('hasLocaleChoice', () => {
    it('only when more than one language is enabled -- the setting, the footer switcher and the offer hide otherwise', () => {
        assert.equal(hasLocaleChoice(WITH_FRENCH), true)
        assert.equal(hasLocaleChoice(ENGLISH_ONLY), false)
        assert.equal(hasLocaleChoice([]), false)
        assert.equal(hasLocaleChoice(undefined), false)
        assert.equal(hasLocaleChoice(null), false)
        assert.equal(hasLocaleChoice({ length: 2 }), false)
    })
})

describe('isNoOfferRoute', () => {
    it('matches the help routes and the urgent-help queue only', () => {
        assert.equal(isNoOfferRoute('help.chat'), true)
        assert.equal(isNoOfferRoute('help.requests.show'), true)
        assert.equal(isNoOfferRoute('administrator.help_requests'), true)
        assert.equal(isNoOfferRoute('administrator'), false)
        assert.equal(isNoOfferRoute('helpful'), false)
        assert.equal(isNoOfferRoute(undefined), false)
    })
})

describe('remembering the answer', () => {
    it('reads the cookie from document.cookie, whatever else is there', () => {
        assert.equal(hasAnswered(''), false)
        assert.equal(hasAnswered(undefined), false)
        assert.equal(hasAnswered('XSRF-TOKEN=abc; tt_locale_offer_other=1'), false)
        assert.equal(hasAnswered(`XSRF-TOKEN=abc; ${OFFER_COOKIE}=1`), true)
        assert.equal(hasAnswered(`${OFFER_COOKIE}=1`), true)
    })

    it('is its own cookie (not tt_locale, which signing out forgets), kept a year, Lax, Secure on https', () => {
        assert.equal(OFFER_COOKIE, 'tt_locale_offer')
        assert.equal(answeredCookie(), 'tt_locale_offer=1; Max-Age=31536000; Path=/; SameSite=Lax')
        assert.equal(answeredCookie({ secure: true }), 'tt_locale_offer=1; Max-Age=31536000; Path=/; SameSite=Lax; Secure')
    })

    it('can be undone (a switch that could not be saved leaves the question open)', () => {
        assert.match(unansweredCookie(), /^tt_locale_offer=; Max-Age=0; Path=\//)
    })
})
