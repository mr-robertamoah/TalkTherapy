// SCRUM-554: applies an admin list's filters with an Inertia visit to the current page, so the page and filters live in
// the URL (reload, Back and a shared link keep them) -- the one URL-state system for admin lists (SCRUM-555 moves the
// pages still on useAdminSearch.searchPage() here). `prefix` names the list when a page has several
// (Support/adminListFilters.js); the other lists' pages and filters are kept in the URL.
//
// `only` (the list's prop names) makes the visit a partial reload: the server computes just those lists, the rest of
// the page stays as it is (validation errors always come back).
//
//   const history = useAdminListFilters('history', { only: ['payoutHistory'] })
//   history.apply({ status: 'FAILED' })                 // -> ?history_status=FAILED (back to its page 1)
//   history.apply({ search: 'ama' }, { replace: true }) // typing: replaces the history entry
//   history.clear(['status', 'search'])
//   pageWide.apply({ search: term }, { resetPages: ['', 'failed'] }) // a page-wide filter: back to page 1 on both lists
//   <Pagination :meta="payoutHistory.meta" @navigate="history.goToPage" />  // only the link's history_page is used
//
// <AdminFilterBar> uses it; a page only needs it directly for a control of its own.
import { router, usePage } from '@inertiajs/vue3'
import { clearedListQuery, createPendingQuery, listKey, listQuery, pageQuery, pathOf } from '@/Support/adminListFilters'

// preserveState keeps what else is open on the page (a form being filled in, a search being typed).
const VISIT = { preserveScroll: true, preserveState: true }

// Shared by every list on the page (Support/adminListFilters.js: createPendingQuery).
const pending = createPendingQuery()

const partial = (only) => (only?.length ? { only } : {})

export default function useAdminListFilters(prefix = '', { only = [] } = {}) {
    const page = usePage()

    function visit(query, replace) {
        const ticket = pending.asked(page.url, query)

        router.get(pathOf(page.url), query, {
            ...VISIT,
            ...partial(only),
            replace,
            onFinish: () => pending.finished(ticket),
        })
    }

    return {
        key: (name) => listKey(prefix, name),
        apply: (changes, { replace = false, resetPages = [] } = {}) => visit(listQuery(pending.base(page.url), prefix, changes, resetPages), replace),
        clear: (names, { replace = false, resetPages = [] } = {}) => visit(clearedListQuery(pending.base(page.url), prefix, names, resetPages), replace),
        // A paginator link: only this list's page is taken from it (its `pageName`, AdminListFilters::toProp() -- the
        // same as `{prefix}_page`), merged into the current query, never followed as it is (Support: pageQuery()).
        goToPage: (url) => {
            if (url) visit(pageQuery(pending.base(page.url), listKey(prefix, 'page'), url), false)
        },
    }
}
