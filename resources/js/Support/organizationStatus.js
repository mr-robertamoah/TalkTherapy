// SCRUM-519: what an organisation's dashboard shows for each counsellor affiliation and membership, and which actions
// an owner or admin gets on it -- pure functions, so they run in Node tests (tests/js/organizationStatus.test.mjs).
// Display only: the server re-checks every action. The components map the codes to their words (literal t() calls).

// A counsellor's affiliation, as OrganizationCounsellorResource sends it:
//   status      -- pending (affiliated, no agreed terms yet) | active | ended
//   negotiation -- null, or whose turn a compensation negotiation still waiting is: awaiting_counsellor (the
//                  organisation proposed) | awaiting_organization (the counsellor countered: answered under Requests)
//   canSetTerms -- not ended, and no negotiation waiting (only one at a time)
//   canEnd      -- not ended
export function affiliationState(affiliation = {}) {
    const status = { PENDING: 'pending', ACTIVE: 'active' }[affiliation?.status] ?? 'ended'
    const awaiting = affiliation?.pendingTerms?.awaiting
    const negotiation = status === 'ended' || !awaiting
        ? null
        : (awaiting === 'COUNSELLOR' ? 'awaiting_counsellor' : 'awaiting_organization')

    return {
        status,
        negotiation,
        canSetTerms: status !== 'ended' && negotiation === null,
        canEnd: status !== 'ended',
    }
}

// A membership, as OrganizationMemberResource sends it: active | ended; billing is edited and the membership ended
// only while it's active.
export function membershipState(member = {}) {
    const status = member?.status === 'ACTIVE' ? 'active' : 'ended'

    return { status, canEditBilling: status === 'active', canEnd: status === 'active' }
}

// The compensation-terms form's fields -> what the endpoints accept. Only the type's own fields are sent:
// CreateOrganizationCounsellorCompensationRequest cross-validates them ("a fixed compensation cannot carry a
// percentage"), and an empty string would reach the DTO as 0, not null.
export function compensationPayload(form = {}) {
    const payload = { type: form.type }

    if (form.type === 'FIXED') {
        payload.amount = form.amount
        payload.currency = form.currency
    }

    if (form.type === 'PERCENTAGE') {
        payload.percentage = form.percentage
        payload.basis = form.basis
        if (form.basis === 'NEGOTIATED_RATE') payload.negotiatedRateAmount = form.negotiatedRateAmount
    }

    if (form.expiryDays) payload.expiryDays = form.expiryDays

    return payload
}

// SCRUM-520: the reconciliation page's statuses, as words rather than enum names. Each maps the server's value to a
// code the page words (a label and a one-line explanation); anything unexpected is `unknown`, never a raw enum.

// SCRUM-533: the maps are named so the server's copy (app/Support/OrganizationReconciliationFormat.php, used by the
// CSV and the invoice PDF) can be checked against them (tests/js/organizationStatus.test.mjs).

// A pay-per-use charge to the organisation's card (TransactionStatusEnum).
export const TRANSACTION_STATUS_CODES = { PENDING: 'pending', SUCCESS: 'paid', FAILED: 'failed', ABANDONED: 'abandoned' }

export function transactionStatus(status) {
    return TRANSACTION_STATUS_CODES[status] ?? 'unknown'
}

// Where the counsellor's share of a charge is (OrganizationFinancedTransactionResource's payoutStatus: a
// CounsellorPayoutStatusEnum value, MIXED when its counsellors differ, or null when no payout has been made for it yet).
export const PAYOUT_STATUS_CODES = { PENDING: 'starting', PROCESSING: 'in_progress', SUCCEEDED: 'paid_out', FAILED: 'failed', MIXED: 'partly' }

export function payoutStatus(status) {
    if (status == null) return 'not_paid_out'

    return PAYOUT_STATUS_CODES[status] ?? 'unknown'
}

// A retainer invoice (OrganizationInvoiceStatusEnum).
export const INVOICE_STATUS_CODES = { OPEN: 'open', PENDING: 'charging', SETTLED: 'paid', FAILED: 'failed' }

export function invoiceStatus(status) {
    return INVOICE_STATUS_CODES[status] ?? 'unknown'
}

// A member's billing (OrganizationMemberBillingModeEnum, with `per` for pay per use): none | retainer |
// pay_per_use_therapy | pay_per_use_session.
export function billingMode(config) {
    if (!config?.mode) return 'none'
    if (config.mode === 'RETAINER') return 'retainer'

    return config.per === 'PER_SESSION' ? 'pay_per_use_session' : 'pay_per_use_therapy'
}

// SCRUM-533: the reconciliation page's filters as the query string the server takes (OrganizationReconciliationRequest)
// -- only those set: from/to (Y-m-d), a status code (paid | in_progress | failed), a counsellor id.
const RECONCILIATION_FILTERS = ['from', 'to', 'status', 'counsellor']

export function reconciliationFiltersQuery(filters = {}) {
    return Object.fromEntries(RECONCILIATION_FILTERS
        .map((key) => [key, filters?.[key] == null ? '' : String(filters[key]).trim()])
        .filter(([, value]) => value !== ''))
}

export function hasReconciliationFilters(filters = {}) {
    return Object.keys(reconciliationFiltersQuery(filters)).length > 0
}
