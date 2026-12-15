// SCRUM-519: what an organisation's dashboard shows for each affiliation and membership, which actions an owner or
// admin gets on it, and what the compensation-terms form sends.
import { describe, it } from 'node:test'
import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'
import { affiliationState, billingMode, compensationPayload, hasReconciliationFilters, INVOICE_STATUS_CODES, invoiceStatus, membershipState, PAYOUT_STATUS_CODES, payoutStatus, reconciliationFiltersQuery, TRANSACTION_STATUS_CODES, transactionStatus } from '../../resources/js/Support/organizationStatus.js'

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

    it('free: the type alone, plus an expiry when given', () => {
        assert.deepEqual(compensationPayload({ ...base, type: 'FREE' }), { type: 'FREE' })
        assert.deepEqual(compensationPayload({ ...base, type: 'FREE', expiryDays: '5' }), { type: 'FREE', expiryDays: '5' })
    })
})

// SCRUM-520: the reconciliation page's and members list's statuses as words -- never a raw enum name.
describe('reconciliation statuses', () => {
    it('a charge', () => {
        assert.deepEqual(['PENDING', 'SUCCESS', 'FAILED', 'ABANDONED', 'WEIRD', undefined].map(transactionStatus), ['pending', 'paid', 'failed', 'abandoned', 'unknown', 'unknown'])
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
