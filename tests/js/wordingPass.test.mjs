// SCRUM-525 (UI-16): the wording and translation pass -- the empty lists' next steps (Support/therapyActions.js
// emptyListActions), the shared money/date formatting that replaced the pages' own copies (Support/format.js
// formatMoneyOrDash, formatTime), and no console.log left in resources/js. Run with `npm run test:js`.
import { describe, it } from 'node:test'
import assert from 'node:assert/strict'
import { readdirSync, readFileSync, statSync } from 'node:fs'
import { join, relative } from 'node:path'
import { emptyListActions, therapyActions } from '../../resources/js/Support/therapyActions.js'
import { formatDate, formatDateTime, formatMoney, formatMoneyOrDash, formatTime, NO_VALUE } from '../../resources/js/Support/format.js'

const ROOT = new URL('../../', import.meta.url).pathname

describe('emptyListActions: an empty card offers only what the header does', () => {
    const running = { status: 'IN_SESSION', maxSessions: 5, sessionsHeld: 1 }
    const DR = { id: 1 }

    it('a counsellor of the therapy: create a session, open the chat, create a discussion', () => {
        const actions = therapyActions({ therapyType: 'individual', therapy: running, isCounsellor: true, isParticipant: true, signedIn: true, viewerIsCounsellor: true, counsellor: DR })
        assert.deepEqual(emptyListActions(actions), { session: 'create_session', topic: 'open_chat', discussion: 'create_discussion' })
    })

    it('a client with a counsellor: propose a time and open the chat, no discussion', () => {
        const actions = therapyActions({ therapyType: 'individual', therapy: running, isUser: true, isParticipant: true, signedIn: true, counsellor: DR })
        assert.deepEqual(emptyListActions(actions), { session: 'propose_time', topic: 'open_chat', discussion: null })
    })

    it('a client still waiting for a counsellor: nothing to do with sessions yet', () => {
        const actions = therapyActions({ therapyType: 'individual', therapy: { ...running, status: 'PENDING', sessionsHeld: 0 }, isUser: true, isParticipant: true, signedIn: true })
        assert.equal(emptyListActions(actions).session, null)
    })

    it('an ended therapy, a visitor and an administrator are offered nothing', () => {
        const ended = therapyActions({ therapyType: 'individual', therapy: { ...running, status: 'ENDED' }, isCounsellor: true, isParticipant: true, signedIn: true, counsellor: DR })
        assert.deepEqual(emptyListActions(ended), { session: null, topic: 'open_chat', discussion: null })
        const visitor = therapyActions({ therapyType: 'individual', therapy: running, signedIn: true, counsellor: DR })
        assert.deepEqual(emptyListActions(visitor), { session: null, topic: null, discussion: null })
        const admin = therapyActions({ therapyType: 'individual', therapy: running, isAdminViewer: true, signedIn: true, counsellor: DR })
        assert.deepEqual(emptyListActions(admin), { session: null, topic: null, discussion: null })
    })

    it('copes with nothing at all', () => {
        assert.deepEqual(emptyListActions(), { session: null, topic: null, discussion: null })
    })
})

// The copies Support/format.js replaced, as each page had them -- plus SCRUM-591's thousands grouping (`GHS 1,234.56`).
const GROUPED = { minimumFractionDigits: 2, maximumFractionDigits: 2 }
const oldMoneyOrDash = (minorUnitsAmount, currency) => {
    if (minorUnitsAmount == null || !currency) return '--'

    return `${currency} ${(minorUnitsAmount / 100).toLocaleString('en-US', GROUPED)}`
}
const oldMoney = (currency, minorUnits) => `${currency} ${(minorUnits / 100).toLocaleString('en-US', GROUPED)}`
const oldDateOrDash = (value) => (value ? new Date(value).toLocaleDateString() : '--')
const oldDateTimeOrDash = (value) => (value ? new Date(value).toLocaleString() : '--')
const WHEN = { weekday: 'short', day: 'numeric', month: 'short', hour: '2-digit', minute: '2-digit' }
const oldWhen = (value) => (value ? new Date(value).toLocaleString(undefined, WHEN) : '')
const oldTime = (value) => (value ? new Date(value).toLocaleTimeString(undefined, { hour: '2-digit', minute: '2-digit' }) : '')
const DAY = { year: 'numeric', month: 'long', day: 'numeric', timeZone: 'UTC' }
const oldDay = (value) => (value ? new Date(`${value}T00:00:00Z`).toLocaleDateString(undefined, DAY) : '')

describe('the shared formatting gives the same English as the copies it replaced', () => {
    // Minor units (pesewas, cents) -- what every replaced caller passes: payouts, invoices, refunds, credits.
    const amounts = [0, 1, 5, 99, 100, 5000, 12345, 123456789, -250]

    it('formatMoneyOrDash: minor units, and `--` without an amount or a currency', () => {
        for (const amount of amounts) {
            for (const currency of ['GHS', 'USD']) assert.equal(formatMoneyOrDash(amount, currency), oldMoneyOrDash(amount, currency))
        }
        for (const [amount, currency] of [[null, 'GHS'], [undefined, 'GHS'], [5000, null], [5000, ''], [null, null]]) {
            assert.equal(formatMoneyOrDash(amount, currency), oldMoneyOrDash(amount, currency))
            assert.equal(formatMoneyOrDash(amount, currency), NO_VALUE)
        }
    })

    it('formatMoney: Your data\'s totals (always with an amount)', () => {
        for (const amount of amounts) assert.equal(formatMoney(amount, 'GHS'), oldMoney('GHS', amount))
    })

    it('a major-unit amount (a pricing\'s "50.00") is not what these take -- it would show a hundred times too small', () => {
        // Pricing amounts are shown as they come ("GHS 50.00"), never through formatMoney; converted first, they match.
        assert.equal(formatMoney(50, 'GHS'), 'GHS 0.50')
        assert.equal(formatMoney(Math.round(50 * 100), 'GHS'), 'GHS 50.00')
        assert.equal(formatMoney(Math.round(Number('49.99') * 100), 'GHS'), 'GHS 49.99')
    })

    it('dates, date-times, times and calendar days', () => {
        const values = ['2026-12-13T09:05:00Z', '2026-01-01T23:59:59+02:00', '2026-05-01', 1765616700000]
        for (const value of values) {
            assert.equal(formatDate(value) || NO_VALUE, oldDateOrDash(value))
            assert.equal(formatDateTime(value) || NO_VALUE, oldDateTimeOrDash(value))
            assert.equal(formatDateTime(value, WHEN), oldWhen(value))
            assert.equal(formatTime(value, { hour: '2-digit', minute: '2-digit' }), oldTime(value))
        }
        for (const value of [null, undefined, '']) {
            assert.equal(formatDate(value) || NO_VALUE, oldDateOrDash(value))
            assert.equal(formatTime(value), oldTime(value))
        }
        for (const value of ['2026-12-13', '2000-02-29']) assert.equal(formatDate(`${value}T00:00:00Z`, DAY), oldDay(value))
    })

    it('formatTime in another language uses that language', () => {
        const fr = { locale: 'fr', supportedLocales: [{ code: 'fr', label: 'Français', intl: 'fr' }] }
        assert.equal(formatTime('2026-12-13T09:05:00Z', { hour: '2-digit', minute: '2-digit', timeZone: 'UTC' }, fr), '09:05')
    })
})

function sourceFiles(dir) {
    return readdirSync(dir).flatMap((name) => {
        const path = join(dir, name)
        if (statSync(path).isDirectory()) return sourceFiles(path)

        return /\.(vue|js)$/.test(name) ? [path] : []
    })
}

describe('no console.log in resources/js', () => {
    it('logs failures with console.error, and nothing else', () => {
        const found = sourceFiles(join(ROOT, 'resources/js'))
            .flatMap((file) => readFileSync(file, 'utf8').split('\n')
                .map((line, index) => (/\bconsole\.log\(/.test(line) ? `${relative(ROOT, file)}:${index + 1}` : null))
                .filter(Boolean))

        assert.deepEqual(found, [])
    })
})
