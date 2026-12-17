// SCRUM-554: an admin list's page and filters in the query string, as AdminListFilters (PHP) reads them -- pure
// functions, so they run in Node tests (tests/js/adminListFilters.test.mjs). A page with several lists gives each a
// prefix: `history` -> history_page, history_status, history_name, history_from, history_to, history_search; a page's
// only list has none (page, status, ...).

// The fixed filters; a list's options (status, type, role ...) come with it (AdminListFilters::toProp()'s `options`).
export const LIST_FILTERS = ['name', 'from', 'to', 'search']

// Dates the server reads (AdminListFilters::MIN_YEAR / MAX_YEAR); anything else is still being typed, or a typo.
export const MIN_YEAR = 2000
export const MAX_YEAR = 2100

export function listKey(prefix, name) {
    return prefix ? `${prefix}_${name}` : name
}

// The current query string as an object (the last value of a repeated key).
export function queryOf(url) {
    const search = String(url ?? '').split('#')[0].split('?')[1] ?? ''

    return Object.fromEntries(new URLSearchParams(search).entries())
}

export function pathOf(url) {
    return String(url ?? '').split('#')[0].split('?')[0]
}

// The query for new filters on one list: every other list's page and filters kept, this list's page dropped (a change
// starts it from page 1), and each changed filter set -- or removed when empty. `resetPages` names other lists (their
// prefixes, '' for an unprefixed one) the change also sends back to page 1 -- e.g. a page-wide search over several.
// A page-wide parameter must not share a name with an unprefixed list's keys (page, name, from, to, search, options).
export function listQuery(current, prefix, changes = {}, resetPages = []) {
    const query = { ...current }
    for (const list of [prefix, ...resetPages]) delete query[listKey(list, 'page')]

    for (const [name, value] of Object.entries(changes)) {
        const text = value == null ? '' : String(value).trim()
        if (text === '') delete query[listKey(prefix, name)]
        else query[listKey(prefix, name)] = text
    }

    return query
}

// The query for a paginator link on one list: only that list's page is taken from the link (`pageName`, e.g.
// history_page); everything else comes from the current query. A list reloaded on its own (a partial reload) keeps
// links the server built from an older URL -- followed as they are, they would drop or roll back the other lists'
// pages and filters. Page 1 (or none) removes the parameter.
export function pageQuery(current, pageName, url) {
    const query = { ...current }
    const page = Number(queryOf(url)[pageName] ?? 1)

    if (Number.isInteger(page) && page > 1) query[pageName] = String(page)
    else delete query[pageName]

    return query
}

// The query for another tab of a page (SCRUM-554, AdminTabs): every list's page and filters kept, the tab set -- or
// removed for the default tab, so the page's plain URL is its default.
export function tabQuery(current, key, defaultKey, param = 'tab') {
    const query = { ...current }

    if (!key || key === defaultKey) delete query[param]
    else query[param] = key

    return query
}

// The same, with the named filters (those the list's filter bar shows) all removed.
export function clearedListQuery(current, prefix, names = LIST_FILTERS, resetPages = []) {
    return listQuery(current, prefix, Object.fromEntries(names.map((name) => [name, ''])), resetPages)
}

// Whether any of the named filters (all of them when not named) is set in the filters the server echoed back.
export function hasListFilters(filters = {}, names = null) {
    return (names ?? Object.keys(filters ?? {})).some((name) => filters?.[name] != null && String(filters[name]).trim() !== '')
}

// '' (no date) or a Y-m-d day the server will read -- anything else is not sent (a date input reports partial years
// such as 0202-05-01 while one is typed).
export function isSendableDate(value) {
    if (value === '' || value == null) return true

    const match = /^(\d{4})-(\d{2})-(\d{2})$/.exec(String(value))
    if (!match) return false

    const [year, month, day] = match.slice(1).map(Number)
    const date = new Date(Date.UTC(year, month - 1, day))

    return year >= MIN_YEAR && year <= MAX_YEAR && date.getUTCMonth() === month - 1 && date.getUTCDate() === day
}

// The query a new change builds on. A change made while an earlier visit is still on its way (Inertia cancels the older
// GET when a newer one starts) must build on what was asked, not on the URL the page is still showing, or it loses the
// first change. One tracker per page, shared by every list on it:
//   base(url)        -- the query to build on: the one last asked, while the page is still at the URL it was asked from
//   asked(url, query) -- a visit is on its way; returns its ticket
//   finished(ticket) -- it answered, failed or was cancelled: the URL is the truth again, unless a newer one is on its way
export function createPendingQuery() {
    let pending = null

    return {
        base(url) {
            return pending?.from === url ? { ...pending.query } : queryOf(url)
        },
        asked(url, query) {
            pending = { from: url, query }

            return pending
        },
        finished(ticket) {
            if (pending === ticket) pending = null
        },
    }
}

// SCRUM-555: an option with a default (AdminListFilters' `defaults`, e.g. a queue that opens on its pending rows) is in
// force when the URL has none, so it has no separate "All" -- its own choices say what "all" is, where it has one.
// The choices a group offers: "All" ('') first only for an option with no default.
export function optionChoices(choices = [], defaultValue = null) {
    return defaultValue == null || defaultValue === '' ? [{ value: '', label: 'All' }, ...choices] : [...choices]
}

// The option's value in force: the one asked for, else its default, else '' ("All").
export function currentOption(filters = {}, defaults = {}, name = '') {
    return filters?.[name] ?? defaults?.[name] ?? ''
}

// What a choice sends: nothing for the default, so the URL stays clean and the list echoes no filter to clear.
export function optionValue(value, defaultValue = null) {
    return defaultValue != null && value === defaultValue ? '' : value
}
