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
const { fellBack, i18nOptions, pageGroupLoader, replaceOnce } = await import('../../resources/js/Support/localeMessages.js')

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

// SCRUM-487: page groups (`legal`) through the real library, wired as i18n.js wires them: the first page's groups
// queued before the library exists, configure() with the locale, start() on the first onLoad (the app mounts when it
// resolves), reapply() on each onLoad that lands on the locale.
describe('page groups through laravel-vue-i18n', () => {
    const LEGAL = {
        en: { 'legal.privacy.title': 'Privacy policy', 'legal.privacy.back': 'Back' },
        tw: { 'legal.privacy.title': 'Kokoam nhyehyɛe' },
    }
    const REVIEWED = [{ code: 'en', safetyReviewed: true, legalReviewed: true }, { code: 'tw', safetyReviewed: false, legalReviewed: true }]
    const legalFor = async (group, code) => LEGAL[code] ?? {}

    // `mainLate`: the locale's main chunk arrives (120 ms) after the library's 30 ms wait, so it mounts in English and
    // swaps. `onLate` / `onLoad` as in i18n.js.
    async function bootWithGroups(locale, { supportedLocales = SUPPORTED, groupLinesFor = legalFor, linesFor, timeoutMs, startTimeoutMs, onProblem, mainLate = false, queue = [] } = {}) {
        I18n.loaded = []
        const ownLines = {}
        const pageLines = {}
        const groups = pageGroupLoader({ groupLinesFor, ownLines, pageLines, timeoutMs, startTimeoutMs, onProblem })
        queue.forEach((group) => groups.load(group))
        groups.configure({ locale, supportedLocales })

        let i18n
        let started = false
        await new Promise((mounted) => {
            i18n = new I18n(i18nOptions({
                locale,
                supportedLocales,
                ownLines,
                pageLines,
                timeoutMs: 30,
                linesFor: linesFor ?? (async (code) => (code === locale && mainLate ? wait(120).then(() => FILES[code] ?? {}) : FILES[code] ?? {})),
                onLoad: (lang) => {
                    if (lang === locale) groups.reapply()
                    if (started) return
                    started = true
                    groups.start(i18n).then(mounted)
                },
                onLate: (code) => i18n.loadLanguageAsync(code),
            }))
        })

        return { i18n, ownLines, pageLines, loadGroup: groups.load }
    }

    it('the first page\'s groups are in before it mounts', async () => {
        const { i18n, ownLines } = await bootWithGroups('en', { queue: ['legal'] })
        assert.equal(i18n.trans('legal.privacy.title'), 'Privacy policy')
        assert.equal(fellBack('legal.privacy.title', 'en', ownLines.en), false)
    })

    it('a later page: its keys aren\'t there until loadGroup, then English shows them', async () => {
        const { i18n, ownLines, loadGroup } = await bootWithGroups('en')
        assert.equal(Object.hasOwn(ownLines.en, 'legal.privacy.title'), false)
        await loadGroup('legal')
        assert.equal(i18n.trans('legal.privacy.title'), 'Privacy policy')
        assert.equal(i18n.trans('common.locale.label'), 'Language')
    })

    it('a locale not legal_reviewed keeps legal.* English through loadGroup, marked as fallen back', async () => {
        const { i18n, ownLines, loadGroup } = await bootWithGroups('tw')
        await loadGroup('legal')
        assert.equal(i18n.trans('legal.privacy.title'), 'Privacy policy')
        assert.equal(fellBack('legal.privacy.title', 'tw', ownLines.tw), true)
        assert.equal(i18n.trans('common.locale.label'), 'Kasa')
    })

    it('once legal_reviewed, the locale\'s own legal lines show, English filling what it lacks', async () => {
        const { i18n, ownLines, loadGroup } = await bootWithGroups('tw', { supportedLocales: REVIEWED, queue: ['legal'] })
        await loadGroup('legal')
        assert.equal(i18n.trans('legal.privacy.title'), 'Kokoam nhyehyɛe')
        assert.equal(fellBack('legal.privacy.title', 'tw', ownLines.tw), false)
        assert.equal(i18n.trans('legal.privacy.back'), 'Back')
        assert.equal(fellBack('legal.privacy.back', 'tw', ownLines.tw), true)
    })

    it('the locale\'s group chunk failing leaves English, never a raw key', async () => {
        const { i18n, loadGroup } = await bootWithGroups('tw', {
            supportedLocales: REVIEWED,
            groupLinesFor: async (group, code) => (code === 'tw' ? Promise.reject(new Error('chunk failed')) : LEGAL.en),
        })
        await loadGroup('legal')
        assert.equal(i18n.trans('legal.privacy.title'), 'Privacy policy')
    })

    it('English failing rejects (the caller never renders raw keys), and the next call tries again', async () => {
        let fail = true
        const { i18n, loadGroup } = await bootWithGroups('en', {
            groupLinesFor: async (group, code) => {
                if (fail) throw new Error('chunk failed')

                return LEGAL[code]
            },
        })
        await assert.rejects(loadGroup('legal'))
        fail = false
        await loadGroup('legal')
        assert.equal(i18n.trans('legal.privacy.title'), 'Privacy policy')
    })

    it('the first page mounts anyway if its group fails or hangs -- reported, never an unhandled rejection', async () => {
        const problems = []
        const failing = await bootWithGroups('en', { queue: ['legal'], onProblem: (what) => problems.push(what), groupLinesFor: async () => { throw new Error('chunk failed') } })
        assert.equal(failing.i18n.trans('common.locale.label'), 'Language')

        const started = Date.now()
        await bootWithGroups('en', { queue: ['legal'], startTimeoutMs: 50, onProblem: (what) => problems.push(what), groupLinesFor: () => new Promise(() => {}) })
        assert.ok(Date.now() - started < 1000)
        assert.deepEqual(problems, ['failed to load', 'took too long'])
    })

    it('fetches a group once per locale, the locale\'s before the library has loaded', async () => {
        const calls = []
        const { loadGroup } = await bootWithGroups('tw', {
            queue: ['legal'],
            groupLinesFor: async (group, code) => { calls.push(code); return LEGAL[code] },
            linesFor: async (code) => { calls.push(`main ${code}`); return wait(20).then(() => FILES[code] ?? {}) },
        })
        await Promise.all([loadGroup('legal'), loadGroup('legal')])
        await loadGroup('legal')
        assert.deepEqual(calls.filter((call) => !call.startsWith('main')).sort(), ['en', 'tw'])
        // Not a waterfall: Twi's legal lines were asked for before the library's first load finished.
        assert.ok(calls.indexOf('tw') < calls.indexOf('main tw'), calls.join(', '))
    })

    it('a slow locale group chunk while the locale shows: English at the timeout, its lines swap in when they arrive', async () => {
        const { i18n, loadGroup } = await bootWithGroups('tw', {
            supportedLocales: REVIEWED,
            timeoutMs: 30,
            groupLinesFor: async (group, code) => (code === 'tw' ? wait(120).then(() => LEGAL.tw) : LEGAL.en),
        })
        await loadGroup('legal')
        const title = i18n.wTrans('legal.privacy.title')
        assert.equal(title.value, 'Privacy policy')
        await wait(200)
        assert.equal(title.value, 'Kokoam nhyehyɛe')
    })

    // Security review: the gate holds whichever way the lines arrive.
    it('unreviewed Twi with a slow group chunk: legal.* still English (and fallen back) once the lines arrive -- main chunk on time or late', async () => {
        for (const mainLate of [false, true]) {
            const { i18n, ownLines, loadGroup } = await bootWithGroups('tw', {
                mainLate,
                timeoutMs: 30,
                groupLinesFor: async (group, code) => (code === 'tw' ? wait(80).then(() => LEGAL.tw) : LEGAL.en),
            })
            await loadGroup('legal')
            await wait(250)
            assert.equal(i18n.trans('common.locale.label'), 'Kasa', `mainLate ${mainLate}`)
            assert.equal(i18n.trans('legal.privacy.title'), 'Privacy policy', `mainLate ${mainLate}`)
            assert.equal(fellBack('legal.privacy.title', 'tw', ownLines.tw), true, `mainLate ${mainLate}`)
        }
    })

    // Code review: while a late locale still shows English its group lines can't show, so nothing waits for them.
    it('main Twi late + its group slow: loadGroup resolves at once, and the gated lines arrive with the swap', async () => {
        for (const [supportedLocales, title] of [[REVIEWED, 'Kokoam nhyehyɛe'], [SUPPORTED, 'Privacy policy']]) {
            for (const groupDelay of [50, 200]) {
                const { i18n, ownLines, loadGroup } = await bootWithGroups('tw', {
                    supportedLocales,
                    mainLate: true,
                    timeoutMs: 1000,
                    groupLinesFor: async (group, code) => (code === 'tw' ? wait(groupDelay).then(() => LEGAL.tw) : LEGAL.en),
                })
                const started = Date.now()
                await loadGroup('legal')
                assert.ok(Date.now() - started < 100, `waited ${Date.now() - started} ms`)
                // Still English (the main Twi chunk is late), and not claimed as Twi.
                assert.equal(i18n.trans('legal.privacy.title'), 'Privacy policy')
                assert.equal(fellBack('legal.privacy.title', 'tw', ownLines.tw), true)

                await wait(300)
                assert.equal(i18n.trans('common.locale.label'), 'Kasa')
                assert.equal(i18n.trans('legal.privacy.title'), title, `${title} after ${groupDelay} ms`)
                assert.equal(fellBack('legal.privacy.title', 'tw', ownLines.tw), title === 'Privacy policy')
                assert.equal(i18n.trans('legal.privacy.back'), 'Back')
            }
        }
    })

    it('group lines arriving just as the late locale swaps in still show (reapply)', async () => {
        let release
        const groupArrives = new Promise((resolve) => { release = resolve })
        const { i18n, ownLines, loadGroup } = await bootWithGroups('tw', {
            supportedLocales: REVIEWED,
            mainLate: true,
            groupLinesFor: async (group, code) => (code === 'tw' ? groupArrives : LEGAL.en),
        })
        await loadGroup('legal')
        // The library has Twi's lines (gated, with the page lines so far -- none) and is about to switch: the group's
        // lines arrive in between.
        const setLanguage = i18n.setLanguage
        i18n.setLanguage = function (data) {
            if (data.lang !== 'tw') return setLanguage.call(this, data)
            release(LEGAL.tw)

            return wait(20).then(() => setLanguage.call(this, data))
        }
        await wait(250)
        assert.equal(i18n.trans('common.locale.label'), 'Kasa')
        assert.equal(i18n.trans('legal.privacy.title'), 'Kokoam nhyehyɛe')
        assert.equal(fellBack('legal.privacy.title', 'tw', ownLines.tw), false)
    })

    it('keeps the library\'s cached copy of each language in step', async () => {
        const { loadGroup } = await bootWithGroups('tw', { supportedLocales: REVIEWED })
        await loadGroup('legal')
        assert.equal(I18n.loaded.find((row) => row.lang === 'en').messages['legal.privacy.title'], 'Privacy policy')
        assert.equal(I18n.loaded.find((row) => row.lang === 'tw').messages['legal.privacy.title'], 'Kokoam nhyehyɛe')
    })
})
