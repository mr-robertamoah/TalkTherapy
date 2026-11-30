// SCRUM-480 (TT-9.3b): the loader options (resources/js/Support/localeMessages.js i18nOptions) driven through the real
// laravel-vue-i18n runtime, as the browser runs it: English fills every gap (never a raw key), gated safety lines show
// English, a locale that fails to load still finishes loading (in English), and fellBack() tells which keys fell back.
// Run with `npm run test:js`.
import { describe, it } from 'node:test'
import assert from 'node:assert/strict'

// The library treats `window` being defined as "in a browser"; the Vite build defines the PHP-translations flag. Vue
// itself loads first, before the stand-in document (it would probe it for DOM methods).
await import('vue')
globalThis.window = globalThis
globalThis.document = { documentElement: { lang: 'ak', setAttribute(name, value) { this[name] = value } } }
process.env.LARAVEL_VUE_I18N_HAS_PHP = '1'

const { I18n } = await import('laravel-vue-i18n')
const { fellBack, i18nOptions, replaceOnce } = await import('../../resources/js/Support/localeMessages.js')

const SUPPORTED = [
    { code: 'en', label: 'English', safetyReviewed: true, legalReviewed: true },
    { code: 'tw', label: 'Twi', safetyReviewed: false, legalReviewed: false },
]

const FILES = {
    en: { 'common.locale.label': 'Language', 'common.locale.change_failed': 'Try again.', 'safety.help.call_now': 'Call now', 'common.greeting': 'Hello :name' },
    tw: { 'common.locale.label': 'Kasa', 'safety.help.call_now': 'Frɛ seesei', 'common.greeting': 'Akwaaba :name' },
}

function boot(locale, linesFor = async (code) => FILES[code] ?? {}) {
    I18n.loaded = []
    const ownLines = {}

    return new Promise((loaded) => {
        const i18n = new I18n(i18nOptions({ locale, supportedLocales: SUPPORTED, linesFor, ownLines, onLoad: (lang) => loaded({ i18n, ownLines, lang }) }))
    })
}

const wait = (ms) => new Promise((resolve) => setTimeout(resolve, ms))

describe('the loader through laravel-vue-i18n', () => {
    it('English: its own lines, with placeholders', async () => {
        const { i18n, ownLines } = await boot('en')
        assert.equal(i18n.trans('common.locale.label'), 'Language')
        assert.equal(i18n.trans('common.greeting', { name: 'Ama' }), 'Hello Ama')
        assert.equal(fellBack('common.locale.label', 'en', ownLines.en), false)
    })

    it('Twi: its own lines where it has them, English where it doesn\'t -- never the raw key', async () => {
        const { i18n, ownLines } = await boot('tw')
        assert.equal(i18n.trans('common.locale.label'), 'Kasa')
        assert.equal(i18n.trans('common.locale.change_failed'), 'Try again.')
        assert.equal(fellBack('common.locale.label', 'tw', ownLines.tw), false)
        assert.equal(fellBack('common.locale.change_failed', 'tw', ownLines.tw), true)
    })

    it('Twi isn\'t safety-reviewed: its safety line is dropped and English shows, marked as fallen back', async () => {
        const { i18n, ownLines } = await boot('tw')
        assert.equal(i18n.trans('safety.help.call_now'), 'Call now')
        assert.equal(fellBack('safety.help.call_now', 'tw', ownLines.tw), true)
    })

    it('a locale whose lines fail to load still finishes loading, in English', async () => {
        const { i18n, ownLines } = await boot('tw', async (code) => {
            if (code === 'tw') throw new Error('chunk failed to load')

            return FILES.en
        })
        assert.equal(i18n.trans('common.locale.label'), 'Language')
        assert.equal(fellBack('common.locale.label', 'tw', ownLines.tw), true)
    })

    it('Twi loaded: onLoad is told Twi; a failed load ends on English (for <html lang>)', async () => {
        assert.equal((await boot('tw')).lang, 'tw')
        assert.equal((await boot('tw', async (code) => (code === 'tw' ? Promise.reject(new Error('x')) : FILES.en))).lang, 'en')
    })

    it('a slow Twi chunk: loading finishes in English at the timeout, then Twi swaps in when it arrives', async () => {
        I18n.loaded = []
        const ownLines = {}
        const loads = []
        let i18n
        const firstLoad = new Promise((resolve) => {
            i18n = new I18n(i18nOptions({
                locale: 'tw',
                supportedLocales: SUPPORTED,
                ownLines,
                timeoutMs: 30,
                linesFor: async (code) => (code === 'tw' ? wait(120).then(() => FILES.tw) : FILES.en),
                onLoad: (lang) => { loads.push(lang); resolve() },
                onLate: (code) => i18n.loadLanguageAsync(code),
            }))
        })

        await firstLoad
        assert.deepEqual(loads, ['en'])
        const label = i18n.wTrans('common.locale.label')
        assert.equal(label.value, 'Language')
        assert.equal(fellBack('common.locale.label', 'tw', ownLines.tw), true)

        await wait(200)
        assert.deepEqual(loads, ['en', 'tw'])
        assert.equal(label.value, 'Kasa')
        assert.equal(fellBack('common.locale.label', 'tw', ownLines.tw), false)
        // Still gated after the swap.
        assert.equal(i18n.trans('safety.help.call_now'), 'Call now')
    })

    it('replacements filled by replaceOnce, not the library: a $ or another placeholder in a value stays as typed', async () => {
        const { i18n } = await boot('en')
        assert.equal(replaceOnce(i18n.trans('common.greeting'), { name: '$& $1 :name' }), 'Hello $& $1 :name')
        // Left to the library, the value would be read as a pattern.
        assert.notEqual(i18n.trans('common.greeting', { name: '$&' }), 'Hello $&')
    })
})
