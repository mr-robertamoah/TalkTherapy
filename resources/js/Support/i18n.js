// SCRUM-480 (TT-9.3b, SCRUM-53): the frontend's translations, on laravel-vue-i18n -- the same lang/{locale}/*.php files
// the server reads (vite.config.js turns them into lang/php_{locale}.json at build time; generated, gitignored).
//
// English is bundled with the app (every page needs it, as the fallback); any other locale is its own chunk, fetched
// only by those who chose it. app.js mounts the app only once the active locale has loaded (or, if its chunk is slow,
// after LOCALE_LOAD_TIMEOUT in English, its lines swapping in when they arrive), so a raw key never flashes.
// Translations never travel in Inertia props: the page knows its `locale` and the `supportedLocales` (with the reviewed
// flags the loader gate needs), and fetches the lines with its scripts.
//
// Safety wording (crisis lines, emergency help) must live in lang/{locale}/safety.php (or lang/{locale}/safety/), and
// legal text in legal.php / legal/: the loader keeps those groups English until the language is reviewed for them, and
// it can't see safety wording filed under any other group.
//
// This file is the only one that imports laravel-vue-i18n (a Node test enforces it), and its helpers are imported
// under their own names, so the key checks find every use. Nothing may call t() / trans() before installI18n().
//
// Use t() / tChoice() for text, and <LocalizedText> (or :lang="langFor(key)") where a line may have fallen back to
// English, so screen readers and the browser know that bit is English on a page in another language.
//
// SCRUM-487: a page group's lines (localeMessages.js PAGE_GROUPS -- `legal`, which only Privacy shows) aren't bundled:
// each is its own chunk per locale, loaded by loadPageGroups() when app.js resolves a page that shows it.
import axios from 'axios'
import { shallowReactive } from 'vue'
import { I18n, i18nVue, loadLanguageAsync, trans, transChoice } from 'laravel-vue-i18n'
import { fellBack, groupsForPage, i18nOptions, pageGroupLoader, replaceOnce } from './localeMessages'

const BUNDLED = import.meta.glob('/lang/php_en.json', { eager: true, import: 'default' })
const LAZY = import.meta.glob(['/lang/php_*.json', '!/lang/php_en.json'], { import: 'default' })

// One glob per page group, every locale (English too) lazily -- vite.config.js keeps only that group's lines for
// `?group=`. A glob's query must be a literal, so a new page group adds its line here.
const PAGE_GROUP_FILES = {
    legal: import.meta.glob('/lang/php_*.json', { query: '?group=legal', import: 'default' }),
}

let activeLocale = 'en'
// Each loaded locale's own lines, after the gate -- what fellBack() checks against.
// Reactive (code review): after a late locale swap, langFor()/isFallback() recompute even where the text itself is unchanged.
const ownLines = shallowReactive({})
// The page groups' lines loaded so far, per locale (gated), for the library to add whenever it loads a locale.
const pageLines = {}
const warned = new Set()

// Set once the library has loaded (installI18n); page groups asked for before then wait in `queuedGroups`.
let loadGroup = null
const queuedGroups = new Set()

async function linesFor(locale) {
    const file = `/lang/php_${locale}.json`

    return BUNDLED[file] ?? (await LAZY[file]?.()) ?? {}
}

async function groupLinesFor(group, locale) {
    return (await PAGE_GROUP_FILES[group]?.[`/lang/php_${locale}.json`]?.()) ?? {}
}

// The page groups a page shows (localeMessages.js PAGE_GROUPS_BY_PAGE), loaded -- app.js's resolve awaits this before
// the page renders. The first page's resolve runs before installI18n, so its groups are queued and installI18n resolves
// (the app mounts) only once they're in. Rejects if a group's English can't be loaded (see pageGroupLoader).
export function loadPageGroups(page) {
    const groups = groupsForPage(page)
    if (loadGroup) return Promise.all(groups.map((group) => loadGroup(group)))

    groups.forEach((group) => {
        queuedGroups.add(group)
        groupLinesFor(group, 'en').catch(() => {}) // fetched alongside the page's own chunk; loaded properly below
    })

    return Promise.resolve()
}

// Resolves once the active locale (and English, the fallback) has loaded, with the first page's groups -- mount after it.
export function installI18n(app, { locale, supportedLocales }) {
    activeLocale = locale || 'en'
    // The server's <html lang> is the Intl tag (Twi is `ak`); the library sets it to the app code, so it's put back --
    // or set to English while the page is showing English (its locale's chunk is late or failed).
    const htmlLang = document.documentElement.lang

    return new Promise((loaded) => {
        app.use(i18nVue, i18nOptions({
            locale: activeLocale,
            supportedLocales,
            linesFor,
            ownLines,
            pageLines,
            onLoad: (lang) => {
                document.documentElement.lang = lang === activeLocale ? htmlLang : 'en'
                if (loadGroup) return

                // The library's first load is done: page groups can go in now.
                loadGroup = pageGroupLoader({ i18n: I18n.getSharedInstance(), locale: activeLocale, supportedLocales, groupLinesFor, ownLines, pageLines })
                // Mounted even if a group's English failed: the page would show raw keys for it, but "I need help now"
                // (beside every page) must still be there. Client-side visits reject instead and stay on their page.
                Promise.all([...queuedGroups].map((group) => loadGroup(group)))
                    .catch((error) => console.error('[i18n] A page\'s lines failed to load.', error))
                    .finally(loaded)
            },
            onLate: (code) => loadLanguageAsync(code),
        }))
        // The plugin's own $t / $tChoice go through the wrappers too (one-pass replacements, dev warnings).
        app.config.globalProperties.$t = t
        app.config.globalProperties.$tChoice = tChoice
    })
}

export function isFallback(key) {
    return fellBack(key, activeLocale, ownLines[activeLocale])
}

// For any element showing t(key): `lang="en"` when the line fell back to English, nothing otherwise.
export function langFor(key) {
    return isFallback(key) ? 'en' : undefined
}

function warnIfMissing(key) {
    if (!import.meta.env.DEV || warned.has(key)) return

    if (!Object.hasOwn(ownLines.en ?? {}, key)) {
        warned.add(key)
        console.warn(`[i18n] No English line for "${key}" -- add it to lang/en.`)
    } else if (isFallback(key)) {
        warned.add(key)
        console.warn(`[i18n] "${key}" has no ${activeLocale} line; showing English.`)
    }
}

// Replacements are filled here, in one pass (replaceOnce), never by the library. transChoice() with no replacements
// only fills :count, with the number.
export function t(key, replacements = {}) {
    warnIfMissing(key)

    return replaceOnce(trans(key), replacements)
}

export function tChoice(key, count, replacements = {}) {
    warnIfMissing(key)

    return replaceOnce(transChoice(key, count), replacements)
}

// Choosing a language: saved (POST /locale), then a full reload, so every line, <html lang> and the server-rendered
// parts all change together. Resolves false if it couldn't be saved (nothing changes) -- the caller then shows
// common.locale.change_failed.
export async function switchLocale(locale) {
    try {
        await axios.post(route('locale.update'), { locale })
    } catch {
        return false
    }
    window.location.reload()

    return true
}
