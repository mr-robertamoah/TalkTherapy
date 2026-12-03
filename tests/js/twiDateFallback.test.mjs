// SCRUM-486 (TT-9.3h groundwork): Twi is `tw` to the app and `ak` to Intl, and not every browser's Intl has Akan data.
// Where Intl.DateTimeFormat.supportedLocalesOf(['ak']) comes back empty, Twi dates (and numbers) are formatted as Ghana's
// English, en-GH -- never the browser's default (US dates, say). Node's full ICU has `ak`, so this stubs it away.
// format.js caches each tag's answer per module, so each scenario below imports its own copy (a query string makes a new
// module) -- otherwise the first scenario's answer would stick for the rest of this file. (Other test files don't
// matter: `node --test` runs each file in its own process.)
import { after, before, describe, it } from 'node:test'
import assert from 'node:assert/strict'

const supportedLocales = [
    { code: 'en', label: 'English', intl: 'en' },
    { code: 'tw', label: 'Twi', intl: 'ak' },
    { code: 'fr', label: 'Français', intl: 'fr' },
]
const tw = { locale: 'tw', supportedLocales }
const fr = { locale: 'fr', supportedLocales }
const iso = '2026-11-27T14:05:00Z'

// A copy of format.js with its own tag cache, for each scenario.
const freshFormat = (tag) => import(`../../resources/js/Support/format.js?${tag}`)

describe('Twi dates where Intl has no Akan', () => {
    const real = Intl.DateTimeFormat.supportedLocalesOf

    before(() => {
        Intl.DateTimeFormat.supportedLocalesOf = (locales, options) =>
            real.call(Intl.DateTimeFormat, locales, options).filter((tag) => !tag.toLowerCase().startsWith('ak'))
    })
    after(() => {
        Intl.DateTimeFormat.supportedLocalesOf = real
    })

    it('formats them as en-GH', async () => {
        const { formatDate, formatDateString, formatDateTime, intlLocale, FALLBACK_INTL_LOCALE } = await freshFormat('no-ak')
        const options = { weekday: 'short', year: 'numeric', month: 'long', day: 'numeric' }

        assert.equal(FALLBACK_INTL_LOCALE, 'en-GH')
        assert.equal(intlLocale(tw), 'en-GH')
        assert.equal(formatDate(iso, options, tw), new Date(iso).toLocaleDateString('en-GH', options))
        assert.equal(formatDateTime(iso, undefined, tw), new Date(iso).toLocaleString('en-GH'))
        assert.equal(
            formatDateString(iso, tw),
            new Date(iso).toLocaleDateString('en-GH', { weekday: 'short', year: 'numeric', month: 'short', day: 'numeric' }),
        )
    })

    it('leaves a language Intl does have (French) alone', async () => {
        const { formatDate, intlLocale } = await freshFormat('no-ak-fr')

        assert.equal(intlLocale(fr), 'fr')
        assert.equal(formatDate(iso, { month: 'long' }, fr), new Date(iso).toLocaleDateString('fr', { month: 'long' }))
    })
})

// Control (format.test.mjs covers it too): without the stub the same Twi dates use `ak`, so the scenario above really
// exercises the fallback rather than an always-en-GH path.
describe('control: Twi dates where Intl has Akan', () => {
    it('uses ak itself', async () => {
        const { formatDate, intlLocale } = await freshFormat('with-ak')

        assert.equal(intlLocale(tw), 'ak')
        assert.equal(formatDate(iso, { month: 'long' }, tw), new Date(iso).toLocaleDateString('ak', { month: 'long' }))
    })
})
