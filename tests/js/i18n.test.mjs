// SCRUM-480 (TT-9.3b): resources/js/Support/localeMessages.js -- the loader gate, fallback detection and what the build
// ships -- and every translation key the frontend uses exists in lang/en. Run with `npm run test:js`.
import { describe, it } from 'node:test'
import assert from 'node:assert/strict'
import { readdirSync, readFileSync, statSync } from 'node:fs'
import { join, relative } from 'node:path'
import { init_loader, parseAll } from 'laravel-vue-i18n/loader'
import { fellBack, replaceOnce, gateLines, i18nOptions, reviewFlags, withoutServerOnlyGroups } from '../../resources/js/Support/localeMessages.js'

const ROOT = new URL('../../', import.meta.url).pathname

// Each locale's lines as the build generates them (the same parser laravel-vue-i18n's Vite plugin uses), minus the
// server-only groups, as vite.config.js ships them.
function allLines() {
    init_loader()

    return Object.fromEntries(parseAll(join(ROOT, 'lang')).map(({ name, translations }) => [name.replace(/^php_|\.json$/g, ''), translations]))
}

function shippedLines() {
    return Object.fromEntries(Object.entries(allLines()).map(([locale, lines]) => [locale, withoutServerOnlyGroups(lines)]))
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

    it('every one exists in lang/en, and none is dynamic', () => {
        const english = shippedLines().en
        const has = (key) => Object.hasOwn(english, key) || Object.hasOwn(english, `${key}.0`)
        const missing = []
        const dynamic = []

        for (const file of sourceFiles(join(ROOT, 'resources/js'))) {
            const name = relative(ROOT, file)
            if (HELPER_FILES.includes(name)) continue

            const source = readFileSync(file, 'utf8')
            const found = usedKeys(source, { importsHelpers: importsHelpers(source) })
            found.keys.filter((key) => !has(key)).forEach((key) => missing.push(`${name}: ${key}`))
            found.dynamic.forEach((expression) => dynamic.push(`${name}: ${expression}`))
        }

        assert.deepEqual(missing, [], 'Keys used in resources/js but missing from lang/en (or in a server-only group)')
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
