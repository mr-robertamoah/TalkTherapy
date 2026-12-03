// SCRUM-480 (TT-9.3b): resources/js/Support/localeMessages.js -- the loader gate, fallback detection and what the build
// ships -- and every translation key the frontend uses exists in lang/en. Run with `npm run test:js`.
import { describe, it } from 'node:test'
import assert from 'node:assert/strict'
import { readdirSync, readFileSync, statSync } from 'node:fs'
import { join, relative } from 'node:path'
import { init_loader, parseAll } from 'laravel-vue-i18n/loader'
import { langGroups } from '../../vite.config.js'
import { fellBack, replaceOnce, gateLines, groupsForPage, i18nOptions, mainLines, PAGE_GROUPS, PAGE_GROUPS_BY_PAGE, pageGroupLines, reviewFlags } from '../../resources/js/Support/localeMessages.js'

const ROOT = new URL('../../', import.meta.url).pathname

// Each locale's lines as the build generates them (the same parser laravel-vue-i18n's Vite plugin uses), minus the
// server-only and page groups, as vite.config.js ships them in the main bundle (English) or a locale's chunk.
function allLines() {
    init_loader()

    return Object.fromEntries(parseAll(join(ROOT, 'lang')).map(({ name, translations }) => [name.replace(/^php_|\.json$/g, ''), translations]))
}

function shippedLines() {
    return Object.fromEntries(Object.entries(allLines()).map(([locale, lines]) => [locale, mainLines(lines)]))
}

const SUPPORTED = [
    { code: 'en', label: 'English', safetyReviewed: true, legalReviewed: true },
    { code: 'tw', label: 'Twi', safetyReviewed: false, legalReviewed: false },
    { code: 'fr', label: 'Français', safetyReviewed: true, legalReviewed: false },
]

const LINES = {
    'common.locale.label': 'Kasa',
    'safety.help.call_now': 'Frɛ seesei',
    'legal.terms.title': 'Mmara',
    'safetyish.other.line': 'Not gated: only the `safety` group is',
}

describe('loader gate', () => {
    it('reads each locale\'s reviewed flags from supportedLocales', () => {
        assert.deepEqual(reviewFlags('en', SUPPORTED), { safetyReviewed: true, legalReviewed: true })
        assert.deepEqual(reviewFlags('fr', SUPPORTED), { safetyReviewed: true, legalReviewed: false })
    })

    it('never gates English, the fallback -- even with no (or a wrong) supportedLocales', async () => {
        const english = { 'safety.help.call_now': 'Call now', 'legal.terms.title': 'Terms' }
        for (const supported of [undefined, [], [{ code: 'en', safetyReviewed: false, legalReviewed: false }]]) {
            assert.deepEqual(reviewFlags('en', supported), { safetyReviewed: true, legalReviewed: true })

            // And the loader keeps English lines as they are, for an English page or as another locale's fallback.
            for (const locale of ['en', 'tw']) {
                const options = i18nOptions({ locale, supportedLocales: supported, linesFor: async () => english, ownLines: {} })
                assert.deepEqual((await options.resolve('php_en')).default, english)
            }
        }
    })

    it('fails closed: a locale not listed, or flags missing, is unreviewed', () => {
        assert.deepEqual(reviewFlags('de', SUPPORTED), { safetyReviewed: false, legalReviewed: false })
        assert.deepEqual(reviewFlags('tw', [{ code: 'tw', label: 'Twi' }]), { safetyReviewed: false, legalReviewed: false })
        assert.deepEqual(reviewFlags('tw', undefined), { safetyReviewed: false, legalReviewed: false })
        assert.deepEqual(reviewFlags('tw', [{ code: 'tw', safetyReviewed: 'yes', legalReviewed: 1 }]), { safetyReviewed: false, legalReviewed: false })
    })

    it('drops safety.* and legal.* lines of an unreviewed locale', () => {
        assert.deepEqual(gateLines(LINES, reviewFlags('tw', SUPPORTED)), {
            'common.locale.label': 'Kasa',
            'safetyish.other.line': 'Not gated: only the `safety` group is',
        })
    })

    it('keeps each group once that locale is reviewed for it', () => {
        assert.deepEqual(Object.keys(gateLines(LINES, reviewFlags('fr', SUPPORTED))), ['common.locale.label', 'safety.help.call_now', 'safetyish.other.line'])
        assert.deepEqual(gateLines(LINES, reviewFlags('en', SUPPORTED)), LINES)
    })
})

describe('fallback detection', () => {
    const own = gateLines(LINES, reviewFlags('tw', SUPPORTED))

    it('a key the locale has is its own', () => {
        assert.equal(fellBack('common.locale.label', 'tw', own), false)
    })

    it('a key it lacks, or a gated one, fell back to English', () => {
        assert.equal(fellBack('common.locale.change_failed', 'tw', own), true)
        assert.equal(fellBack('safety.help.call_now', 'tw', own), true)
        assert.equal(fellBack('common.locale.label', 'tw', undefined), true)
    })

    it('English never falls back', () => {
        assert.equal(fellBack('anything.at.all', 'en', {}), false)
    })
})

describe('what the build ships', () => {
    it('English, with the common group', () => {
        const lines = shippedLines()
        assert.equal(lines.en['common.locale.label'], 'Language')
    })

    it('leaves Laravel\'s server-worded groups out', () => {
        const keys = Object.keys(shippedLines().en)
        assert.equal(keys.some((key) => /^(auth|mail|pagination|passwords|validation)\./.test(key)), false)
    })

    // SCRUM-487: legal ships with Privacy, not with every page.
    it('leaves the page groups out of the main lines -- no legal.* in what every page downloads', () => {
        assert.deepEqual(PAGE_GROUPS, ['legal'])
        const keys = Object.keys(shippedLines().en)
        assert.equal(keys.some((key) => key.startsWith('legal.')), false)
        assert.ok(Object.keys(allLines().en).some((key) => key.startsWith('legal.')), 'lang/en/legal.php has lines')
    })

    it('a page group\'s chunk is that group alone, and only a page group can be asked for', () => {
        const english = allLines().en
        const legal = pageGroupLines(english, 'legal')
        assert.ok(Object.keys(legal).length > 0)
        assert.equal(Object.keys(legal).every((key) => key.startsWith('legal.')), true)
        assert.deepEqual(legal, Object.fromEntries(Object.entries(english).filter(([key]) => key.startsWith('legal.'))))

        // Main + page groups + server-only groups = everything: nothing is lost between the chunks.
        const serverOnly = Object.keys(english).filter((key) => /^(auth|mail|pagination|passwords|validation)\./.test(key))
        assert.equal(Object.keys(mainLines(english)).length + Object.keys(legal).length + serverOnly.length, Object.keys(english).length)

        for (const group of ['auth', 'validation', 'common', 'nope']) assert.throws(() => pageGroupLines(english, group))
    })

    it('every page group is shown by a page, every mapped page exists, and i18n.js has each group\'s glob', () => {
        const i18nSource = readFileSync(join(ROOT, 'resources/js/Support/i18n.js'), 'utf8')
        const mapped = Object.values(PAGE_GROUPS_BY_PAGE).flat()

        for (const group of PAGE_GROUPS) {
            assert.ok(mapped.includes(group), `no page shows ${group}`)
            const glob = new RegExp(`\\b${group}\\s*:\\s*import\\.meta\\.glob\\(\\s*['"]/lang/php_\\*\\.json['"]\\s*,\\s*\\{[^}]*query\\s*:\\s*['"]\\?group=${group}['"]`)
            assert.match(i18nSource, glob, `i18n.js has no glob for ${group}`)
        }
        for (const [page, groups] of Object.entries(PAGE_GROUPS_BY_PAGE)) {
            assert.ok(statSync(join(ROOT, `resources/js/Pages/${page}.vue`)).isFile(), `${page}.vue`)
            groups.forEach((group) => assert.ok(PAGE_GROUPS.includes(group), `${page}: ${group} isn't a page group`))
        }
        assert.deepEqual(groupsForPage('Privacy'), ['legal'])
        assert.deepEqual(groupsForPage('Profile/Show'), [])
    })
})

// SCRUM-487 (code review): vite.config.js's transform of the generated lang files, as the build calls it.
describe('the lang-groups build transform', () => {
    const FILE = JSON.stringify({ 'common.locale.label': 'Language', 'legal.privacy.title': 'Privacy', 'auth.failed': 'Nope' })
    const transform = (id) => {
        const result = langGroups.transform(FILE, id)

        return result && JSON.parse(result.code)
    }

    it('plain: the main lines, without page or server-only groups', () => {
        assert.deepEqual(transform('/app/lang/php_en.json'), { 'common.locale.label': 'Language' })
        assert.deepEqual(transform('C:\\app\\lang\\php_tw.json?import'), { 'common.locale.label': 'Language' })
    })

    it('?group=legal: that group alone, whatever Vite adds to the query', () => {
        for (const id of ['/app/lang/php_en.json?group=legal', '/app/lang/php_en.json?import&group=legal', '/app/lang/php_en.json?group=legal&v=1&t=2']) {
            assert.deepEqual(transform(id), { 'legal.privacy.title': 'Privacy' }, id)
        }
    })

    it('fails the build for a group that isn\'t a page group, or any other query (?url, ?raw would ship the whole file)', () => {
        for (const id of ['/app/lang/php_en.json?group=auth', '/app/lang/php_en.json?group=common', '/app/lang/php_en.json?url', '/app/lang/php_en.json?raw', '/app/lang/php_en.json?inline', '/app/lang/php_en.json?url&group=legal']) {
            assert.throws(() => langGroups.transform(FILE, id), undefined, id)
        }
    })

    it('leaves anything that isn\'t a generated lang file alone', () => {
        assert.equal(langGroups.transform(FILE, '/app/resources/data/php_en.json'), null)
        assert.equal(langGroups.transform(FILE, '/app/lang/en/legal.php'), null)
        assert.equal(langGroups.transform(FILE, '/app/lang/countries.json'), null)
    })
})

// --- every key the frontend uses exists in lang/en ---

// Literal keys passed to the helpers (resources/js/Support/i18n.js, the plugin's $t) and <LocalizedText k="…">; any
// non-literal first argument is reported as dynamic -- keys must be greppable.
const CALL = /(?<![\w.$'"`])(\$t|\$tChoice|t|tChoice|langFor|isFallback)\(\s*(?:(['"`])([^'"`]*)\2|([^)\s][^,)]*))/g
// Earlier attribute values are skipped whole, so a `>` inside one (`:title="a > b"`) doesn't end the tag.
const COMPONENT = /<LocalizedText\b(?:"[^"]*"|'[^']*'|[^>"'])*?\s(:|v-bind:)?k=(["'])(.*?)\2/g
// Files that define the helpers pass keys through as variables.
const HELPER_FILES = ['resources/js/Support/i18n.js', 'resources/js/Components/LocalizedText.vue']

export function usedKeys(source, { importsHelpers }) {
    const keys = []
    const dynamic = []

    for (const match of source.matchAll(CALL)) {
        const [, fn, quote, literal, expression] = match
        if (!importsHelpers && !fn.startsWith('$')) continue
        if (quote && quote !== '`' || (quote === '`' && !literal.includes('${'))) keys.push(literal)
        else dynamic.push(expression ?? literal)
    }
    for (const [, bound, , value] of source.matchAll(COMPONENT)) {
        const literal = bound ? value.match(/^'([^']*)'$/)?.[1] : value
        if (literal === undefined) dynamic.push(value)
        else keys.push(literal)
    }

    return { keys, dynamic }
}

function sourceFiles(dir) {
    return readdirSync(dir).flatMap((name) => {
        const path = join(dir, name)
        if (statSync(path).isDirectory()) return sourceFiles(path)

        return /\.(vue|js|mjs)$/.test(name) ? [path] : []
    })
}

const importsHelpers = (source) => /from\s+['"](@\/|\.{1,2}\/)(.*\/)?Support\/i18n(\.js)?['"]/.test(source)

describe('translation keys used in resources/js', () => {
    it('finds literal keys and flags dynamic ones', () => {
        const sample = `
            import { t } from '@/Support/i18n'
            const a = t('common.locale.label', { x: 1 })
            const b = t(someKey)
            const c = tChoice("common.items.count", 3)
            const d = format(x) // not a helper
            const e = emit('t(nope)')
            <LocalizedText k="common.locale.change_failed" />
            <LocalizedText :k="'common.bound.literal'" />
            <LocalizedText :k="dynamicKey" />
            <LocalizedText :title="a > b ? 'x' : 'y'" v-bind:k="'common.after.arrow'" />
            <LocalizedText v-bind:k="otherKey" />
            {{ $t('common.plugin.global') }}
        `
        assert.deepEqual(usedKeys(sample, { importsHelpers: true }), {
            keys: ['common.locale.label', 'common.items.count', 'common.plugin.global', 'common.locale.change_failed', 'common.bound.literal', 'common.after.arrow'],
            dynamic: ['someKey', 'dynamicKey', 'otherKey'],
        })
    })

    it('ignores t( in files that don\'t import the helpers', () => {
        assert.deepEqual(usedKeys(`const x = t('not.a.key')`, { importsHelpers: false }), { keys: [], dynamic: [] })
    })

    // SCRUM-487: a page group's keys count only in the page that loads it (PAGE_GROUPS_BY_PAGE) -- anywhere else they'd
    // show raw.
    it('every one exists in lang/en (a page group\'s only in its own page), and none is dynamic', () => {
        const english = shippedLines().en
        const everything = allLines().en
        const missing = []
        const dynamic = []

        for (const file of sourceFiles(join(ROOT, 'resources/js'))) {
            const name = relative(ROOT, file)
            if (HELPER_FILES.includes(name)) continue

            const page = name.match(/^resources\/js\/Pages\/(.+)\.vue$/)?.[1]
            const lines = { ...english, ...Object.assign({}, ...groupsForPage(page).map((group) => pageGroupLines(everything, group))) }
            const has = (key) => Object.hasOwn(lines, key) || Object.hasOwn(lines, `${key}.0`)
            const source = readFileSync(file, 'utf8')
            const found = usedKeys(source, { importsHelpers: importsHelpers(source) })
            found.keys.filter((key) => !has(key)).forEach((key) => missing.push(`${name}: ${key}`))
            found.dynamic.forEach((expression) => dynamic.push(`${name}: ${expression}`))
        }

        assert.deepEqual(missing, [], 'Keys used in resources/js but missing from lang/en (or in a server-only group, or a page group outside its page)')
        assert.deepEqual(dynamic, [], 'Dynamic translation keys -- pass a literal key')
    })
})

// --- no way around the checks ---

// Only i18n.js talks to the library (so every line goes through t()/tChoice(): escaping, dev warnings), and its helpers
// are imported under their own names (an alias -- `t as x` -- or a namespace import would hide uses from the key check).
export function importProblems(source) {
    const problems = []
    if (/from\s+['"]laravel-vue-i18n(\/[^'"]*)?['"]|import\(\s*['"]laravel-vue-i18n/.test(source)) problems.push('imports laravel-vue-i18n')
    for (const [statement, names] of source.matchAll(/import\s+(\{[^}]*\}|[^'";{}]+?)\s+from\s+['"][^'"]*Support\/i18n(?:\.js)?['"]/g)) {
        if (!/^\{[^}]*\}$/.test(names.trim()) || /\bas\b/.test(names)) problems.push(`aliased import: ${statement}`)
    }

    return problems
}

describe('imports of the translation helpers', () => {
    it('flags the library imported directly, and aliased or namespace imports of the helpers', () => {
        assert.deepEqual(importProblems(`import { t, langFor } from '@/Support/i18n'`), [])
        assert.deepEqual(importProblems(`import { trans } from 'laravel-vue-i18n'`), ['imports laravel-vue-i18n'])
        assert.equal(importProblems(`import { t as tr } from '@/Support/i18n'`).length, 1)
        assert.equal(importProblems(`import * as i18n from '../Support/i18n.js'`).length, 1)
    })

    it('no file but resources/js/Support/i18n.js imports laravel-vue-i18n, and none aliases the helpers', () => {
        const problems = sourceFiles(join(ROOT, 'resources/js'))
            .filter((file) => relative(ROOT, file) !== 'resources/js/Support/i18n.js')
            .flatMap((file) => importProblems(readFileSync(file, 'utf8')).map((problem) => `${relative(ROOT, file)}: ${problem}`))

        assert.deepEqual(problems, [])
    })
})

describe('replacement values', () => {
    it('puts a $ in a value in as itself', () => {
        assert.equal(replaceOnce('Hello :name', { name: "$& $1 $'" }), "Hello $& $1 $'")
    })

    it('never fills a placeholder that came in with a value (one pass, like Laravel\'s strtr)', () => {
        const line = ':counsellor has :status your invitation to ":for_name".'
        assert.equal(replaceOnce(line, { counsellor: 'Eve :for_name :STATUS', status: 'declined', for_name: 'X :status :Counsellor' }),
            'Eve :for_name :STATUS has declined your invitation to "X :status :Counsellor".')
    })

    it('gives the same result whichever order same-length keys come in', () => {
        const line = ':for_name (:for_type)'
        assert.equal(replaceOnce(line, { for_name: 'A :for_type', for_type: 'B' }), 'A :for_type (B)')
        assert.equal(replaceOnce(line, { for_type: 'B', for_name: 'A :for_type' }), 'A :for_type (B)')
    })

    it('fills :NAME upper-cased and :Name capitalised, longest token first, numbers too', () => {
        assert.equal(replaceOnce(':NAME / :Name / :name / :names', { name: 'ama', names: 'all' }), 'AMA / Ama / ama / all')
        assert.equal(replaceOnce(':count items', { count: 3 }), '3 items')
        assert.equal(replaceOnce('No placeholders', {}), 'No placeholders')
    })
})

// --- safety wording lives in the safety group ---

// The loader gate keeps `safety.*` English until a language is reviewed; crisis wording under any other key would slip
// past it. A small list on purpose: it catches the obvious, review catches the rest.
// SCRUM-482: two privacy-policy lines are exempt by name -- they describe (not give) urgent help and safety concerns,
// and legal.* is gated too (English until legal_reviewed). Named keys, not all of legal.*: legal is unlocked by a
// legal review, not a counsellor's, so new crisis wording there must still be caught and moved to safety.*.
const CRISIS_TERMS = /crisis|suicid|self-harm|emergenc|hotline|helpline|call now/i
const CRISIS_TERM_EXEMPT = ['legal.privacy.urgent.request', 'legal.privacy.safety_flags.raised']

describe('safety wording', () => {
    it('no English line outside safety.* (bar the named privacy-policy lines) uses crisis terms', () => {
        const misplaced = Object.entries(allLines().en ?? {})
            .filter(([key, line]) => !key.startsWith('safety.') && !CRISIS_TERM_EXEMPT.includes(key) && CRISIS_TERMS.test(line))
            .map(([key]) => key)

        assert.deepEqual(misplaced, [], 'Move these to lang/en/safety.php so the loader gate covers them')
    })
})
