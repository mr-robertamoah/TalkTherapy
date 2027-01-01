// SCRUM-519: what an organisation's dashboard shows for each affiliation and membership, which actions an owner or
// admin gets on it, and what the compensation-terms form sends.
import { describe, it } from 'node:test'
import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'
import { formatMoneyOrDash } from '../../resources/js/Support/format.js'
import { affiliationState, billingMode, compensationPayload, hasReconciliationFilters, INVOICE_STATUS_CODES, invoiceStatus, membershipState, compensationTermsSummary, PAYOUT_STATUS_CODES, payoutStatus, reconciliationFiltersQuery, revenueShareBps, revenueSharePercent, TRANSACTION_STATUS_CODES, transactionStatus } from '../../resources/js/Support/organizationStatus.js'

describe('affiliationState', () => {
    it('a pending affiliation with no negotiation: terms can be set, and it can be ended', () => {
        assert.deepEqual(affiliationState({ status: 'PENDING', pendingTerms: null }), { status: 'pending', negotiation: null, canSetTerms: true, canEnd: true })
    })

    it('terms the organisation proposed wait on the counsellor -- no second proposal meanwhile', () => {
        assert.deepEqual(affiliationState({ status: 'PENDING', pendingTerms: { awaiting: 'COUNSELLOR' } }), { status: 'pending', negotiation: 'awaiting_counsellor', canSetTerms: false, canEnd: true })
    })

    it('a counter-offer waits on the organisation (answered under Requests)', () => {
        assert.deepEqual(affiliationState({ status: 'ACTIVE', pendingTerms: { awaiting: 'ORGANIZATION' } }), { status: 'active', negotiation: 'awaiting_organization', canSetTerms: false, canEnd: true })
    })

    it('an active affiliation can be renegotiated', () => {
        assert.equal(affiliationState({ status: 'ACTIVE' }).canSetTerms, true)
    })

    it('an ended one offers nothing, and shows no negotiation', () => {
        assert.deepEqual(affiliationState({ status: 'ENDED', pendingTerms: { awaiting: 'COUNSELLOR' } }), { status: 'ended', negotiation: null, canSetTerms: false, canEnd: false })
    })

    it('anything unknown or missing is treated as ended -- never offered an action', () => {
        assert.equal(affiliationState({ status: 'SOMETHING' }).canEnd, false)
        assert.equal(affiliationState().canSetTerms, false)
        assert.equal(affiliationState(null).status, 'ended')
    })
})

describe('membershipState', () => {
    it('an active membership: billing editable, can be ended', () => {
        assert.deepEqual(membershipState({ status: 'ACTIVE' }), { status: 'active', canEditBilling: true, canEnd: true })
    })

    it('an ended (or unknown) one: neither', () => {
        assert.deepEqual(membershipState({ status: 'ENDED' }), { status: 'ended', canEditBilling: false, canEnd: false })
        assert.equal(membershipState(undefined).canEnd, false)
    })
})

// SCRUM-541 (P8-1): the organisation's share of the counsellor's personal earnings -- typed as %, sent as basis points.
describe('revenueShareBps', () => {
    it('nothing typed is no share', () => {
        assert.equal(revenueShareBps(''), null)
        assert.equal(revenueShareBps('  '), null)
        assert.equal(revenueShareBps(null), null)
        assert.equal(revenueShareBps(undefined), null)
    })

    it('a percentage with up to two decimals becomes basis points', () => {
        assert.equal(revenueShareBps('15'), 1500)
        assert.equal(revenueShareBps(15), 1500)
        assert.equal(revenueShareBps('12.5'), 1250)
        assert.equal(revenueShareBps('0.25'), 25)
        assert.equal(revenueShareBps('33.33'), 3333)
        assert.equal(revenueShareBps('0'), 0)
        assert.equal(revenueShareBps('100'), 10000)
        assert.equal(revenueShareBps('.5'), 50)
        assert.equal(revenueShareBps('0.05'), 5)
    })

    it('anything else is unreadable: over 100, negative, three decimals, not a number', () => {
        for (const bad of ['100.01', '101', '-5', '12.345', 'abc', '1e2', '15%', '.', '5.', '.123', '1000']) {
            assert.ok(Number.isNaN(revenueShareBps(bad)), bad)
        }
    })
})

describe('compensationTermsSummary', () => {
    it('each type as a code with its values, and the share as a percentage', () => {
        assert.deepEqual(compensationTermsSummary({ type: 'FIXED', amount: 5000, currency: 'GHS', revenueShareBps: 1250 }), { code: 'fixed', amount: 5000, currency: 'GHS', percentage: null, share: '12.5' })
        assert.deepEqual(compensationTermsSummary({ type: 'FREE', revenueShareBps: null }), { code: 'free', amount: null, currency: null, percentage: null, share: null })
        assert.equal(compensationTermsSummary({ type: 'PERCENTAGE', percentage: 40, basis: 'COUNSELLOR_RATE' }).code, 'percentage_of_counsellor_rate')
        assert.equal(compensationTermsSummary({ type: 'PERCENTAGE', percentage: 40, basis: 'NEGOTIATED_RATE' }).code, 'percentage_of_negotiated_rate')
    })

    it('missing or unexpected terms are unknown, with no share', () => {
        assert.deepEqual(compensationTermsSummary(null), { code: 'unknown', amount: null, currency: null, percentage: null, share: null })
        assert.equal(compensationTermsSummary({ type: 'SOMETHING' }).code, 'unknown')
    })
})

describe('revenueSharePercent', () => {
    it('basis points as the percentage people see, no trailing zeros', () => {
        assert.equal(revenueSharePercent(1500), '15')
        assert.equal(revenueSharePercent(1250), '12.5')
        assert.equal(revenueSharePercent(25), '0.25')
        assert.equal(revenueSharePercent(10000), '100')
    })

    it('no share is null', () => {
        assert.equal(revenueSharePercent(null), null)
        assert.equal(revenueSharePercent(undefined), null)
    })
})

describe('compensationPayload', () => {
    const base = { amount: '1500', currency: 'USD', percentage: '40', basis: 'COUNSELLOR_RATE', negotiatedRateAmount: '9000', expiryDays: '' }

    it('fixed: the amount and currency only', () => {
        assert.deepEqual(compensationPayload({ ...base, type: 'FIXED' }), { type: 'FIXED', amount: '1500', currency: 'USD' })
    })

    it('a percentage of the counsellor\'s rate: no negotiated rate', () => {
        assert.deepEqual(compensationPayload({ ...base, type: 'PERCENTAGE' }), { type: 'PERCENTAGE', percentage: '40', basis: 'COUNSELLOR_RATE' })
    })

    it('a percentage of a negotiated rate carries the rate', () => {
        assert.deepEqual(compensationPayload({ ...base, type: 'PERCENTAGE', basis: 'NEGOTIATED_RATE' }), { type: 'PERCENTAGE', percentage: '40', basis: 'NEGOTIATED_RATE', negotiatedRateAmount: '9000' })
    })

    it('a typed revenue share is sent in basis points, with any type; none typed sends none', () => {
        assert.deepEqual(compensationPayload({ ...base, type: 'FREE', revenueSharePercent: '15.5' }), { type: 'FREE', revenueShareBps: 1550 })
        assert.deepEqual(compensationPayload({ ...base, type: 'FIXED', revenueSharePercent: '0' }), { type: 'FIXED', amount: '1500', currency: 'USD', revenueShareBps: 0 })
        assert.deepEqual(compensationPayload({ ...base, type: 'FREE', revenueSharePercent: '' }), { type: 'FREE' })
        // Out of range is never sent -- CompensationCounterOfferModal's send() is what refuses it, with a message.
        assert.deepEqual(compensationPayload({ ...base, type: 'FREE', revenueSharePercent: '150' }), { type: 'FREE' })
    })

    it('free: the type alone, plus an expiry when given', () => {
        assert.deepEqual(compensationPayload({ ...base, type: 'FREE' }), { type: 'FREE' })
        assert.deepEqual(compensationPayload({ ...base, type: 'FREE', expiryDays: '5' }), { type: 'FREE', expiryDays: '5' })
    })
})

// SCRUM-520: the reconciliation page's and members list's statuses as words -- never a raw enum name.
describe('reconciliation statuses', () => {
    it('a charge', () => {
        assert.deepEqual(['PENDING', 'SUCCESS', 'FAILED', 'ABANDONED', 'PRICE_CHANGED', 'ALREADY_PAID', 'WEIRD', undefined].map(transactionStatus), ['pending', 'paid', 'failed', 'abandoned', 'price_changed', 'already_paid', 'unknown', 'unknown'])
    })

    it('the counsellor\'s payout: none yet, each payout state, and mixed', () => {
        assert.deepEqual([null, undefined, 'PENDING', 'PROCESSING', 'SUCCEEDED', 'FAILED', 'MIXED', 'OTHER'].map(payoutStatus),
            ['not_paid_out', 'not_paid_out', 'starting', 'in_progress', 'paid_out', 'failed', 'partly', 'unknown'])
    })

    it('a retainer invoice', () => {
        assert.deepEqual(['OPEN', 'PENDING', 'SETTLED', 'FAILED', null].map(invoiceStatus), ['open', 'charging', 'paid', 'failed', 'unknown'])
    })
})

describe('billingMode', () => {
    it('none, retainer, and pay per use by therapy or by session', () => {
        assert.equal(billingMode(null), 'none')
        assert.equal(billingMode({}), 'none')
        assert.equal(billingMode({ mode: 'RETAINER', per: 'PER_SESSION' }), 'retainer')
        assert.equal(billingMode({ mode: 'PAY_PER_USE', per: 'PER_THERAPY' }), 'pay_per_use_therapy')
        assert.equal(billingMode({ mode: 'PAY_PER_USE', per: 'PER_SESSION' }), 'pay_per_use_session')
    })

    it('the billing form\'s own fields read the same way (the dialog explains the chosen mode)', () => {
        assert.equal(billingMode({ mode: 'PAY_PER_USE', per: 'PER_SESSION', includeGroupTherapies: true }), 'pay_per_use_session')
    })
})

// SCRUM-533: the reconciliation page's filter query.
describe('reconciliationFiltersQuery', () => {
    it('keeps only the filters that are set, trimmed, with the counsellor id as a string', () => {
        assert.deepEqual(reconciliationFiltersQuery({ from: '2026-11-01', to: ' ', status: 'paid', counsellor: 12, page: 3 }), { from: '2026-11-01', status: 'paid', counsellor: '12' })
    })

    it('is empty for no filters, a blank form or nothing at all', () => {
        assert.deepEqual(reconciliationFiltersQuery({ from: '', to: '', status: '', counsellor: '' }), {})
        assert.deepEqual(reconciliationFiltersQuery(null), {})
        assert.equal(hasReconciliationFilters({}), false)
        assert.equal(hasReconciliationFilters({ counsellor: 4 }), true)
    })
})

// SCRUM-533: the CSV and invoice PDF word statuses on the server (OrganizationReconciliationFormat) -- its maps must stay
// the page's.
describe('the server\'s reconciliation status maps', () => {
    const php = readFileSync(new URL('../../app/Support/OrganizationReconciliationFormat.php', import.meta.url), 'utf8')

    function phpMap(name) {
        const body = php.match(new RegExp(`public const ${name} = \\[([^\\]]*)\\];`))
        assert.ok(body, `${name} not found in OrganizationReconciliationFormat.php`)

        return Object.fromEntries([...body[1].matchAll(/'([A-Z_]+)'\s*=>\s*'([a-z_]+)'/g)].map(([, key, value]) => [key, value]))
    }

    it('equal organizationStatus.js\'s', () => {
        assert.deepEqual(phpMap('TRANSACTION_STATUS'), TRANSACTION_STATUS_CODES)
        assert.deepEqual(phpMap('PAYOUT_STATUS'), PAYOUT_STATUS_CODES)
        assert.deepEqual(phpMap('INVOICE_STATUS'), INVOICE_STATUS_CODES)
    })
})

// SCRUM-607: fixed compensation terms are minor units (pesewas, cents) like every other amount -- 50000 GHS is GHS 500.00,
// never GHS 50,000.00 (the major-unit formatter) -- everywhere they are shown.
describe('compensation terms are shown in minor units (SCRUM-607)', () => {
    it('an amount saved as 50000 reads GHS 500.00', () => {
        assert.equal(formatMoneyOrDash(compensationTermsSummary({ type: 'FIXED', amount: 50000, currency: 'GHS' }).amount, 'GHS'), 'GHS 500.00')
    })

    it('no page that shows compensation terms formats them as major units', () => {
        for (const path of [
            'resources/js/Components/CompensationTermsSummary.vue',
            'resources/js/Pages/Organization/Partials/CounsellorsSection.vue',
            'resources/js/Pages/Organization/Partials/MyAffiliationsSection.vue',
        ]) {
            const source = readFileSync(new URL(`../../${path}`, import.meta.url), 'utf8')
            assert.ok(!source.includes('formatMoneyMajor'), `${path} formats compensation terms as major units`)
            assert.ok(source.includes('formatMoneyOrDash'), `${path} no longer formats compensation terms`)
        }
    })
})
