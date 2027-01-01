// SCRUM-591: every amount of money a page shows goes through the one formatter (resources/js/Support/format.js --
// formatMoney, formatMoneyMajor, formatMoneyOrDash, formatMoneyAmount; useFormat() in components), so it reads
// "GHS 1,500.00" everywhere. This stands in for a lint rule (the repo has no ESLint): it fails on the ways a page used to
// print money by hand -- a known money field rendered raw in a template, a currency code glued to a number, or a
// minor-unit amount divided by 100 and toFixed'd. Run with `npm run test:js`.
import { describe, it } from 'node:test'
import assert from 'node:assert/strict'
import { readdirSync, readFileSync, statSync } from 'node:fs'
import { join, relative } from 'node:path'

const ROOT = new URL('../../', import.meta.url).pathname
// The formatter itself builds the string.
const SKIP = new Set(['resources/js/Support/format.js'])

// Fields that hold money wherever they appear.
const MONEY_FIELDS = [
    'amount', 'inPersonAmount', 'paidAmount', 'netAmount', 'grossAmount', 'feeAmount', 'refundedAmount', 'reversedAmount',
    'accruedAmount', 'availableAmount', 'minimumPayoutAmount', 'negotiatedRateAmount', 'price', 'share',
]
// (Not `total`: the counsellor dashboard's request counts are `total` too.)

const RULES = [
    {
        name: 'a money field rendered raw',
        pattern: new RegExp(`\\{\\{\\s*[\\w.?\\[\\]'"]*\\.(?:${MONEY_FIELDS.join('|')})\\s*\\}\\}`, 'g'),
    },
    { name: 'a currency code next to a value in a template', pattern: /[cC]urrency\s*\}\}\s*\{\{|\}\}\s*\{\{\s*[\w.?]*[cC]urrency\s*\}\}/g },
    { name: 'a currency code glued to a value in a string', pattern: /\$\{[^}]*[cC]urrency\}\s\$\{|\$\{[^}]*\}\s\$\{[^}]*[cC]urrency\}/g },
    // (Basis points to a percentage -- `Number(bps) / 100` -- isn't money.)
    { name: 'minor units divided by 100 and toFixed', pattern: /(?<![bB]ps\)?\s*)\/\s*100\s*\)?\s*\.toFixed\(/g },
]

export function moneyOffences(source) {
    return RULES.flatMap(({ name, pattern }) => [...source.matchAll(pattern)].map((match) => ({ rule: name, text: match[0] })))
}

function sourceFiles(dir) {
    return readdirSync(dir).flatMap((name) => {
        const path = join(dir, name)
        if (statSync(path).isDirectory()) return sourceFiles(path)

        return /\.(vue|js)$/.test(name) ? [path] : []
    })
}

describe('raw money rendering (SCRUM-591)', () => {
    it('catches the hand-built shapes', () => {
        assert.equal(moneyOffences('<div>{{ pricing.currency }} {{ pricing.amount }}</div>').length, 2)
        assert.equal(moneyOffences('<dd>{{ row.netAmount }}</dd>').length, 1)
        assert.equal(moneyOffences('return `${data.currency} ${amount}`').length, 1)
        assert.equal(moneyOffences('return `${amount} ${data.currency}`').length, 1)
        assert.equal(moneyOffences('return ((minor ?? 0) / 100).toFixed(2)').length, 1)
    })

    it('lets the formatter through', () => {
        assert.deepEqual(moneyOffences('<dd>{{ formatMoney(row.amount, row.currency) }}</dd>'), [])
        assert.deepEqual(moneyOffences('<dd>{{ formatMoneyMajor(pricing.amount, pricing.currency) }}</dd>'), [])
        assert.deepEqual(moneyOffences('<dd>{{ account.currency }}</dd>'), [])
        assert.deepEqual(moneyOffences('<span>{{ share.percentage }}%</span>'), [])
        assert.deepEqual(moneyOffences('return `${label} (${account.currency})`'), [])
        assert.deepEqual(moneyOffences('return String(Number((Number(bps) / 100).toFixed(2)))'), [])
    })

    it('no page or component in resources/js prints money by hand', () => {
        const offences = sourceFiles(join(ROOT, 'resources/js'))
            .map((path) => relative(ROOT, path))
            .filter((path) => !SKIP.has(path))
            .flatMap((path) => moneyOffences(readFileSync(join(ROOT, path), 'utf8')).map((offence) => `${path}: ${offence.rule}: ${offence.text}`))

        assert.deepEqual(offences, [], `Format money with useFormat()'s formatMoney / formatMoneyMajor:\n${offences.join('\n')}`)
    })
})
