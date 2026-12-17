// SCRUM-554: Support/adminListFilters.js -- an admin list's page and filters in the query string (AdminListFilters).
import { describe, it } from 'node:test'
import assert from 'node:assert/strict'
import {
    clearedListQuery,
    createPendingQuery,
    currentOption,
    hasListFilters,
    isSendableDate,
    listKey,
    listQuery,
    optionChoices,
    optionValue,
    pageQuery,
    tabQuery,
    pathOf,
    queryOf,
} from '../../resources/js/Support/adminListFilters.js'

describe('listKey', () => {
    it('prefixes a list on a page with several, and leaves a page\'s only list plain', () => {
        assert.equal(listKey('history', 'page'), 'history_page')
        assert.equal(listKey('org_payouts', 'from'), 'org_payouts_from')
        assert.equal(listKey('', 'status'), 'status')
    })
})

describe('queryOf / pathOf', () => {
    it('reads the page URL Inertia keeps (path and query string)', () => {
        const url = '/administrator/payouts?history_page=2&waivers_status=active#top'

        assert.deepEqual(queryOf(url), { history_page: '2', waivers_status: 'active' })
        assert.equal(pathOf(url), '/administrator/payouts')
        assert.deepEqual(queryOf('/administrator/payouts'), {})
    })
})

describe('listQuery', () => {
    const current = { history_page: '3', history_status: 'FAILED', org_payouts_page: '2', search: 'ama' }

    it('sets a filter, drops the list\'s own page, and keeps every other list\'s page and filters', () => {
        assert.deepEqual(listQuery(current, 'history', { name: ' Kofi ' }), {
            history_status: 'FAILED', history_name: 'Kofi', org_payouts_page: '2', search: 'ama',
        })
    })

    it('removes a filter set to nothing', () => {
        assert.deepEqual(listQuery(current, 'history', { status: '' }), { org_payouts_page: '2', search: 'ama' })
        assert.deepEqual(listQuery(current, 'history', { status: null }), { org_payouts_page: '2', search: 'ama' })
    })

    it('sends other named lists back to page 1 too (a page-wide filter over several)', () => {
        const page = { page: '2', failed_page: '3', history_page: '4', search: 'old' }

        assert.deepEqual(listQuery(page, '', { search: 'new' }, ['failed']), { history_page: '4', search: 'new' })
        assert.deepEqual(clearedListQuery(page, '', ['search'], ['failed', 'history']), {})
    })

    it('works without a prefix (a page\'s only list) and never changes the caller\'s object', () => {
        const plain = { page: '2', from: '2026-12-01', failed_page: '3' }

        assert.deepEqual(listQuery(plain, '', { to: '2026-12-31' }), { from: '2026-12-01', to: '2026-12-31', failed_page: '3' })
        assert.deepEqual(plain, { page: '2', from: '2026-12-01', failed_page: '3' })
    })
})

describe('clearedListQuery', () => {
    it('clears only the named filters of that list', () => {
        const current = { status: 'x', name: 'Ama', search: 'ref', page: '2', failed_name: 'Kofi' }

        assert.deepEqual(clearedListQuery(current, '', ['name', 'from', 'to']), { status: 'x', search: 'ref', failed_name: 'Kofi' })
        assert.deepEqual(clearedListQuery(current, 'failed', ['name']), { status: 'x', name: 'Ama', search: 'ref', page: '2' })
    })
})

describe('hasListFilters', () => {
    it('is true when any named filter the server echoed back is set', () => {
        assert.equal(hasListFilters({}), false)
        assert.equal(hasListFilters({ status: 'FAILED' }), true)
        assert.equal(hasListFilters({ role: 'admin' }, ['status']), false)
        assert.equal(hasListFilters({ search: 'ama' }, ['name', 'from', 'to']), false)
        assert.equal(hasListFilters({ name: '  ' }), false)
        assert.equal(hasListFilters(null), false)
    })
})

describe('isSendableDate', () => {
    it('sends nothing, or a real day the server reads -- not a year still being typed', () => {
        assert.equal(isSendableDate(''), true)
        assert.equal(isSendableDate('2026-12-16'), true)
        assert.equal(isSendableDate('0202-12-16'), false)
        assert.equal(isSendableDate('2101-01-01'), false)
        assert.equal(isSendableDate('2026-02-31'), false)
        assert.equal(isSendableDate('16/12/2026'), false)
    })
})

describe('createPendingQuery', () => {
    const page = '/administrator/payouts?history_page=2'

    it('builds on the URL when nothing is on its way', () => {
        assert.deepEqual(createPendingQuery().base(page), { history_page: '2' })
    })

    it('builds a second change on the first while the first is on its way (so neither is lost)', () => {
        const pending = createPendingQuery()
        pending.asked(page, { history_status: 'FAILED' })

        assert.deepEqual(pending.base(page), { history_status: 'FAILED' })
    })

    it('uses the URL again once the page has moved on (the visit answered)', () => {
        const pending = createPendingQuery()
        pending.asked(page, { history_status: 'FAILED' })

        assert.deepEqual(pending.base('/administrator/payouts?history_status=FAILED'), { history_status: 'FAILED' })
        assert.deepEqual(pending.base('/administrator/payouts?waivers_page=3'), { waivers_page: '3' })
    })

    it('forgets a visit that failed, so the URL is the truth again', () => {
        const pending = createPendingQuery()
        const ticket = pending.asked(page, { history_status: 'FAILED' })
        pending.finished(ticket)

        assert.deepEqual(pending.base(page), { history_page: '2' })
    })

    it('keeps the newer one when an older visit is cancelled by it', () => {
        const pending = createPendingQuery()
        const older = pending.asked(page, { history_status: 'FAILED' })
        pending.asked(page, { history_status: 'FAILED', history_from: '2026-12-01' })
        pending.finished(older)

        assert.deepEqual(pending.base(page), { history_status: 'FAILED', history_from: '2026-12-01' })
    })

    it('never hands out its own copy to be changed', () => {
        const pending = createPendingQuery()
        pending.asked(page, { a: '1' })
        pending.base(page).a = '2'

        assert.deepEqual(pending.base(page), { a: '1' })
    })
})

describe('pageQuery', () => {
    const current = { history_page: '2', history_status: 'FAILED', org_payouts_name: 'Clinic' }

    it('takes only the list\'s page from a stale link: an old page of another list never overrides the current one', () => {
        const stale = 'http://localhost/administrator/payouts?history_page=5&waivers_page=2&history_status=PENDING'

        assert.deepEqual(pageQuery(current, 'waivers_page', stale), { ...current, waivers_page: '2' })
    })

    it('keeps the other lists\' parameters a link built before them is missing', () => {
        assert.deepEqual(pageQuery(current, 'waivers_page', '/administrator/payouts?waivers_page=3'), { ...current, waivers_page: '3' })
    })

    it('drops the page parameter for page 1, a link without it, or a page that isn\'t a number', () => {
        const onPage3 = { ...current, waivers_page: '3' }

        assert.deepEqual(pageQuery(onPage3, 'waivers_page', '/x?waivers_page=1'), current)
        assert.deepEqual(pageQuery(onPage3, 'waivers_page', '/x?history_page=9'), current)
        assert.deepEqual(pageQuery(onPage3, 'waivers_page', '/x?waivers_page=abc'), current)
    })

    it('works for a page\'s only list (plain `page`)', () => {
        assert.deepEqual(pageQuery({ search: 'ama', failed_page: '2' }, 'page', '/x?page=4&failed_page=1'), { search: 'ama', failed_page: '2', page: '4' })
    })
})

describe('tabQuery', () => {
    const current = { history_page: '2', waivers_status: 'active' }

    it('sets the tab and keeps every list\'s page and filters', () => {
        assert.deepEqual(tabQuery(current, 'waivers', 'counsellors'), { ...current, tab: 'waivers' })
    })

    it('leaves the default tab out of the URL', () => {
        assert.deepEqual(tabQuery({ ...current, tab: 'waivers' }, 'counsellors', 'counsellors'), current)
        assert.deepEqual(tabQuery({ ...current, tab: 'waivers' }, '', 'counsellors'), current)
    })

    it('takes another parameter name, and never changes the caller\'s object', () => {
        const before = { ...current }

        assert.deepEqual(tabQuery(current, 'b', 'a', 'section'), { ...current, section: 'b' })
        assert.deepEqual(current, before)
    })
})

// SCRUM-555: an option with a default (a queue that opens on its pending rows).
describe('option defaults', () => {
    const statuses = [{ value: 'PENDING', label: 'pending' }, { value: 'all', label: 'All' }]

    it('offers "All" first only for an option with no default', () => {
        assert.deepEqual(optionChoices(statuses), [{ value: '', label: 'All' }, ...statuses])
        assert.deepEqual(optionChoices(statuses, ''), [{ value: '', label: 'All' }, ...statuses])
        assert.deepEqual(optionChoices(statuses, 'PENDING'), statuses)
        assert.deepEqual(optionChoices(undefined, 'PENDING'), [])
    })

    it('shows the value asked for, else the default, else "All"', () => {
        assert.equal(currentOption({ status: 'all' }, { status: 'PENDING' }, 'status'), 'all')
        assert.equal(currentOption({}, { status: 'PENDING' }, 'status'), 'PENDING')
        assert.equal(currentOption({}, {}, 'status'), '')
        assert.equal(currentOption(undefined, undefined, 'status'), '')
    })

    it('sends nothing for the default, and any other choice as it is', () => {
        assert.equal(optionValue('PENDING', 'PENDING'), '')
        assert.equal(optionValue('all', 'PENDING'), 'all')
        assert.equal(optionValue('REJECTED'), 'REJECTED')
        assert.equal(optionValue('', null), '')
    })

    it('a default choice clears the parameter from the URL', () => {
        assert.deepEqual(listQuery({ status: 'all', page: '3' }, '', { status: optionValue('PENDING', 'PENDING') }), {})
    })
})
