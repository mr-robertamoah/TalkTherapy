// SCRUM-480 (TT-9.3b, SCRUM-53): the pure part of the frontend translations -- which lines a page may use. No Vue,
// no Vite: the build (vite.config.js), the loader (i18n.js) and the Node checks (tests/js) all share it.
//
// The lines come from Laravel's own lang/{locale}/{group}.php files, flattened by laravel-vue-i18n into
// `group.area.purpose` keys -- one store for PHP and Vue.

// Laravel's own groups, worded by the server (a failed sign-in, a validation error, a paginator), and the emails
// (`mail`, SCRUM-482): never shipped to the browser, so English users don't download them with every page.
export const SERVER_ONLY_GROUPS = ['auth', 'mail', 'pagination', 'passwords', 'validation']

// Lines that stay English until someone has reviewed them in that language (config/locales.php): safety wording by a
// fluent counsellor, legal text by a lawyer.
const GATED_GROUPS = { safety: 'safetyReviewed', legal: 'legalReviewed' }

const groupOf = (key) => key.split('.', 1)[0]

// SCRUM-487: groups only a few pages show -- loaded with those pages (loadPageGroups() in i18n.js), not bundled with
// every page as the rest of English is. Each needs its glob in i18n.js's PAGE_GROUP_FILES (a glob's query must be a
// literal; a Node test checks it's there).
export const PAGE_GROUPS = ['legal']

// The pages (Inertia component names, as app.js resolves them) that show each page group: app.js's resolve awaits the
// page's groups before it renders, on the first visit and on client-side navigation, so no raw key flashes. Only the
// page's own file may use a page group's keys (tests/js/i18n.test.mjs) -- a component shown on other pages too would
// show raw keys there, so its lines belong in a main group.
export const PAGE_GROUPS_BY_PAGE = {
    Privacy: ['legal'],
    // SCRUM-586
    Terms: ['legal'],
}

export function groupsForPage(name) {
    return PAGE_GROUPS_BY_PAGE[name] ?? []
}

// What the app bundles (English) or a locale's chunk carries: every group but the server-only and page ones.
export function mainLines(lines) {
    return Object.fromEntries(Object.entries(lines).filter(([key]) => {
        const group = groupOf(key)

        return !SERVER_ONLY_GROUPS.includes(group) && !PAGE_GROUPS.includes(group)
    }))
}

// One page group's lines, for its own chunk (`lang/php_{locale}.json?group=legal`). Page groups only, so no query can
// get a server-only group shipped.
export function pageGroupLines(lines, group) {
    if (!PAGE_GROUPS.includes(group)) throw new Error(`"${group}" is not a page group (localeMessages.js PAGE_GROUPS)`)

    return Object.fromEntries(Object.entries(lines).filter(([key]) => groupOf(key) === group))
}

// The reviewed flags for one locale, from the shared `supportedLocales` prop. Not listed (or not a boolean true) means
// not reviewed: the gate fails closed. English is the source and the fallback: always reviewed, whatever the prop says.
export function reviewFlags(locale, supportedLocales) {
    if (locale === 'en') return { safetyReviewed: true, legalReviewed: true }

    const entry = (supportedLocales ?? []).find((option) => option.code === locale)

    return {
        safetyReviewed: entry?.safetyReviewed === true,
        legalReviewed: entry?.legalReviewed === true,
    }
}

// The loader gate: a locale's `safety.*` / `legal.*` lines are dropped unless that locale is reviewed for them, so
// those keys fall back to English. It only works if every safety line lives in the `safety` group (and every legal one
// in `legal`) -- tests/js/i18n.test.mjs flags crisis wording anywhere else.
export function gateLines(lines, flags) {
    return Object.fromEntries(Object.entries(lines).filter(([key]) => {
        const flag = GATED_GROUPS[groupOf(key)]

        return !flag || flags[flag] === true
    }))
}

// How long the page waits for a non-English locale's chunk before mounting in English anyway (its lines swap in when
// the chunk arrives -- see onLate below). Milliseconds.
export const LOCALE_LOAD_TIMEOUT = 3000

const TIMED_OUT = Symbol('timed out')

// laravel-vue-i18n's options: the active locale with English filling every gap, each locale's lines gated as they load
// (kept in `ownLines` for fellBack()). `linesFor(locale)` returns that locale's generated lines (or {}). English is
// never gated -- it's what every gap falls back to.
//
// The active (non-English) locale gets `timeoutMs`: if its lines haven't arrived by then it resolves with none, so the
// library finishes loading in English and the page can mount; `onLate(code)` is called once they do arrive, to load
// them again (taking the lines that arrived, no second wait) and swap them in. `onLoad(lang)` gets the language the library ended on.
//
// `pageLines` (SCRUM-487): the page groups' lines loaded so far, per locale, already gated (pageGroupLoader below) --
// added to a locale's lines whenever the library loads it, so a late locale swap keeps them.
export function i18nOptions({ locale, supportedLocales, linesFor, ownLines, pageLines = {}, onLoad, onLate = () => {}, timeoutMs = LOCALE_LOAD_TIMEOUT }) {
    // The late lines, once they've arrived: onLate's second load takes them as they are, with no second wait.
    let arrived = null

    const load = (code) => {
        if (code === 'en' || code !== locale) return linesFor(code)
        if (arrived) return arrived

        let timer
        const lines = Promise.resolve().then(() => linesFor(code))
        const late = new Promise((resolve) => { timer = setTimeout(() => resolve(TIMED_OUT), timeoutMs) })

        return Promise.race([lines, late]).then((result) => {
            if (result === TIMED_OUT) {
                lines.then((value) => {
                    arrived = value
                    onLate(code)
                }, () => {})
            }

            return result
        }).finally(() => clearTimeout(timer))
    }

    return {
        lang: locale,
        fallbackLang: 'en',
        fallbackMissingTranslations: true,
        // Called with `php_{locale}` (the PHP groups) and `{locale}` (Laravel's JSON lines, which this app doesn't use).
        // A locale that fails to load gives no lines, so the page shows English rather than never mounting.
        resolve: async (name) => {
            if (!name.startsWith('php_')) return { default: {} }

            const code = name.slice(4)
            const lines = await load(code)
            if (lines === TIMED_OUT) return { default: {} }

            // Gated after merging (security review): the page lines are gated as they load, and this keeps it so whatever ends up in them.
            ownLines[code] = code === 'en'
                ? { ...lines, ...pageLines.en }
                : gateLines({ ...lines, ...pageLines[code] }, reviewFlags(code, supportedLocales))

            return { default: ownLines[code] }
        },
        onLoad,
    }
}

// How long the first page waits for its page groups before mounting anyway (see start() below). Milliseconds.
export const PAGE_GROUP_START_TIMEOUT = 10000

const ignore = () => {}

// SCRUM-487: page groups (PAGE_GROUPS) into a running laravel-vue-i18n instance -- English plus the active locale's
// lines for each, the locale's through the same review gate as its main lines (so `legal.*` stays English until the
// locale is legal_reviewed). `groupLinesFor(group, locale)` returns that locale's lines for the group (or {}).
//
// In the order i18n.js / app.js call it:
// - load(group) before the library exists (the first page's resolve runs before installI18n): queued, its English
//   fetch started; resolves at once.
// - configure({ locale, supportedLocales }) (installI18n): the queued groups' locale lines start fetching too, so they
//   aren't a waterfall after the library's first load.
// - start(i18n) (the library's first onLoad): loads the queued groups. Resolves once they're in, or after
//   `startTimeoutMs`, and never rejects (`onProblem` is told): the app mounts either way, so "I need help now" (beside
//   every page) is never held up by a page's text. Inertia resolves the first page again once mounted (its initial
//   visit), so a group whose English failed is tried again then and swaps in.
// - load(group) afterwards: resolves once the group is in; a group loads once. English is required: if it fails the
//   promise rejects (and the next call tries again) rather than leave the page's keys raw -- a client-side visit then
//   fails and stays on its page. The locale's lines fail closed (a chunk that fails gives none, so English shows) and
//   get `timeoutMs`, like its main lines: if late, the promise resolves in English and they swap in when they arrive.
//   If the library isn't showing the locale yet (its main chunk is late) there's no waiting at all: they can't show
//   until the locale does, so they're kept in `pageLines` and come in with it (i18nOptions' resolve).
// - reapply() (each onLoad that lands on the locale): puts the locale's page lines back, in case they arrived between
//   the late locale's resolve and the library switching to it.
//
// Merging needs two of the library's (2.9.0, pinned) properties it has no method for: `fallbackMessages`, the English
// every gap shows, and `activeMessages`, what trans() reads (tests/js/i18nRuntime.test.mjs drives the real library).
export function pageGroupLoader({ groupLinesFor, ownLines, pageLines, timeoutMs = LOCALE_LOAD_TIMEOUT, startTimeoutMs = PAGE_GROUP_START_TIMEOUT, onProblem = ignore }) {
    let i18n = null
    let locale = null
    let flags = null
    const queued = new Set()
    const fetched = {}
    const loading = {}

    const fetches = (group) => (fetched[group] ??= {})
    const english = (group) => (fetches(group).english ??= Promise.resolve()
        .then(() => groupLinesFor(group, 'en'))
        .then((lines) => lines ?? {}))
    // Gated as they arrive: lines that aren't reviewed never even reach pageLines.
    const own = (group) => (!locale || locale === 'en' ? null : (fetches(group).own ??= Promise.resolve()
        .then(() => groupLinesFor(group, locale))
        .then((lines) => gateLines(lines ?? {}, flags), () => ({}))))

    const apply = (code, lines) => {
        pageLines[code] = { ...pageLines[code], ...lines }
        const showing = i18n.getActiveLanguage()
        if (code !== 'en' && showing !== code) return

        // The library's cached copy of the language, kept in step, so switching back to it from the cache keeps them.
        const cached = i18n.constructor.loaded?.find((row) => row.lang === code)
        if (cached) Object.assign(cached.messages, lines)

        if (code === 'en') {
            ownLines.en = { ...ownLines.en, ...lines }
            for (const [key, line] of Object.entries(lines)) {
                // Load-bearing, not just tidy: setLanguage() (the late locale swap) nulls every active key that's in
                // neither the new language's lines nor fallbackMessages -- without this, the swap would wipe legal.*.
                i18n.fallbackMessages[key] = line
                if (showing === 'en' || !Object.hasOwn(ownLines[showing] ?? {}, key)) i18n.activeMessages[key] = line
            }

            return
        }

        ownLines[code] = { ...ownLines[code], ...lines }
        for (const [key, line] of Object.entries(lines)) i18n.activeMessages[key] = line
    }

    const run = async (group) => {
        apply('en', await english(group))
        const mine = own(group)
        if (!mine) return

        if (i18n.getActiveLanguage() !== locale) {
            mine.then((lines) => apply(locale, lines))

            return
        }

        let timer
        const late = new Promise((resolve) => { timer = setTimeout(() => resolve(TIMED_OUT), timeoutMs) })
        const result = await Promise.race([mine, late]).finally(() => clearTimeout(timer))

        if (result === TIMED_OUT) mine.then((lines) => apply(locale, lines))
        else apply(locale, result)
    }

    const load = (group) => {
        if (!i18n) {
            queued.add(group)
            english(group).catch(ignore)
            own(group)?.catch(ignore)

            return Promise.resolve()
        }

        return (loading[group] ??= run(group).catch((error) => {
            delete loading[group]
            delete fetches(group).english
            throw error
        }))
    }

    return {
        load,
        configure({ locale: code, supportedLocales }) {
            locale = code
            flags = reviewFlags(code, supportedLocales)
            queued.forEach((group) => own(group)?.catch(ignore))
        },
        start(instance) {
            i18n = instance
            const groups = [...queued]
            queued.clear()

            let timer
            const all = Promise.all(groups.map(load)).then(ignore, (error) => onProblem('failed to load', error))
            const late = new Promise((resolve) => {
                timer = setTimeout(() => {
                    onProblem('took too long')
                    resolve()
                }, startTimeoutMs)
            })

            return Promise.race([all, late]).finally(() => clearTimeout(timer))
        },
        reapply() {
            if (i18n && locale && locale !== 'en' && i18n.getActiveLanguage() === locale && pageLines[locale]) apply(locale, pageLines[locale])
        },
    }
}

// SCRUM-483 (security review): fills a line's placeholders in one pass, as Laravel's strtr() does on the server -- the
// library replaces one key at a time over the whole line, so a value someone typed that contains another placeholder
// (a name like "Eve :status") would be filled in again, and `$&` / `$1` in a value would be read as patterns. Like
// Laravel: `:name`, `:NAME` (value upper-cased) and `:Name` (first letter capitalised); the longest token wins.
const capitalise = (text) => text.charAt(0).toUpperCase() + text.slice(1)
const escapeRegExp = (text) => text.replace(/[.*+?^${}()|[\]\\]/g, '\\$&')

export function replaceOnce(line, replacements = {}) {
    const values = {}
    for (const [name, raw] of Object.entries(replacements ?? {})) {
        const value = String(raw)
        values[`:${name}`] = value
        values[`:${name.toUpperCase()}`] = value.toUpperCase()
        values[`:${capitalise(name)}`] = capitalise(value)
    }
    const tokens = Object.keys(values).sort((a, b) => b.length - a.length)
    if (tokens.length === 0) return String(line)

    return String(line).replace(new RegExp(tokens.map(escapeRegExp).join('|'), 'g'), (token) => values[token])
}

// Whether a key shows English in place of the active locale's own line: the locale isn't English and its (gated) lines
// lack the key.
export function fellBack(key, locale, ownLines) {
    return locale !== 'en' && !Object.hasOwn(ownLines ?? {}, key)
}
