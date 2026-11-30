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

export function withoutServerOnlyGroups(lines) {
    return Object.fromEntries(Object.entries(lines).filter(([key]) => !SERVER_ONLY_GROUPS.includes(groupOf(key))))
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
export function i18nOptions({ locale, supportedLocales, linesFor, ownLines, onLoad, onLate = () => {}, timeoutMs = LOCALE_LOAD_TIMEOUT }) {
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

            ownLines[code] = code === 'en' ? lines : gateLines(lines, reviewFlags(code, supportedLocales))

            return { default: ownLines[code] }
        },
        onLoad,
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
