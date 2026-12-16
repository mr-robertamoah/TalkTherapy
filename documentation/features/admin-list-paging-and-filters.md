# Admin lists: shared paging and filters (SCRUM-554)

Part 1 of 2. Every list on **Admin → Payouts** (`/administrator/payouts`) and **Admin → Refund requests**
(`/administrator/refund-requests`) is now paged and filtered the same way, with pieces SCRUM-555 (part 2) reuses for
the remaining admin lists.

## The standard

- **Numbered pages of 20** (`App\Support\AdminListFilters::PER_PAGE`) -- one constant for every admin list.
- **Page, search and filters live in the URL**, applied with an Inertia `router.get` to the same page
  (`preserveScroll`, `preserveState`; typing and date entry `replace` the history entry, option clicks and paging push
  one). Reload, Back and a shared link keep the state.
- **Partial reloads**: a filter or page change on one list reloads only that list's prop (`only: [prop]`; the
  controller gives each list as a closure, so the others aren't computed). The URL still carries every list's
  parameters.
- **Filters where they apply**: allowlisted options (status, and in part 2 type, role ...), the list's search
  (AdminSearch rules), a name box only where no search already matches the same names (the search IS the name filter
  then), and a from/to date range on lists that keep growing. No currency filter, no CSV.
- **Dates are UTC days**: the range runs from the start of `from` up to (not including) the start of the day after
  `to`, in the app timezone (UTC), and the filtered lists show their dates in UTC/GMT (`formatUtc`, the convention
  commission-free periods already used). The filter bar says so under the date inputs.
- **A page with several lists** gives each one a prefix, so each has its own page and filters
  (`history_page`, `history_status`, `org_payouts_from` ...). A page's only list has none (`page`, `status`, ...).
  **A page-wide parameter (e.g. one search over several lists) must not share a name with an unprefixed list's keys.**
- **Bad filter values are ignored**, never an error: an impossible or out-of-range date (years 2000-2100), a `to` before
  `from` (the `to` is dropped), a choice not on its list, a name shorter than 2 or longer than 100 characters, an
  array. The list shows without it and the filters echoed back leave it out. The search keeps its existing rule from
  `AdminSearch::term()` (more than 100 characters is refused, as on every admin page); it reads the query string only.
- **No silent caps**: the "showing the oldest 50 of N" / "latest 50 of N" notes are gone; every list pages.
- Admin pages stay English-only (SCRUM-525); the shared component lives under `Components/Admin/`.

## The shared pieces (how to use them in part 2)

### Backend -- `app/Support/AdminListFilters.php`

```php
$list = AdminListFilters::fromRequest($request, 'history', statuses: CounsellorPayoutStatusEnum::values(), search: true);

return Inertia::render('Admin/Payouts', [
    // A closure: a partial reload of another list doesn't compute this one.
    'payoutHistory' => fn () => $list->toProp(AdminCounsellorPayoutResource::collection($list->paginate(
        $list->whereDateBetween(
            CounsellorPayout::query()->when($list->status, fn ($q, $s) => $q->where('status', $s))->latest(),
            'created_at',
        )
    ))),
]);
```

- `fromRequest(Request, string $prefix = '', array $options = [], array $statuses = [], bool $search = false)`:
  - `$options`: the allowlisted choices, `['role' => ['admin' => 'Administrator', ...], 'type' => ['A', 'B']]` (a plain
    list is labelled with its values in lower case). An option can't be named `page`, `name`, `from`, `to` or `search`.
  - `$statuses`: shorthand for `$options['status']`.
  - `$search`: read `{prefix}_search` with `AdminSearch::term()`.
  - Public read-only properties: `from` (start of the day), `to` (start of the last day), `name`, `search`, `status`,
    `chosen` (every option in force); `option('role')` reads one.
- `whereDateBetween(Builder, column)` -- `>= from` and `< to + 1 day`.
- `paginate(Builder)` -- `paginate(20, ['*'], '{prefix}_page')->withQueryString()`, so its links keep every other list's
  page and filters.
- `toProp(AnonymousResourceCollection|LengthAwarePaginator)` -- the list's prop: `{ data, links, meta, pageName, filters,
  options }` (`pageName`: the list's page parameter, e.g. `history_page`).
  `filters` is what's in force (plain names); `options` is `{ status: [{ value, label }], ... }` -- the allowed choices
  travel with the list, so no separate "statuses" props. A paginator whose rows are already arrays (`->through(...)`)
  is passed as it is.
- `key(prefix, name)` / `pageName()` -- the parameter names.

### Frontend

- **`resources/js/Components/Admin/AdminFilterBar.vue`** -- one bar per list:

  ```vue
  <AdminFilterBar
      prefix="history"                    <!-- the list's URL prefix ('' for a page's only list) -->
      prop="payoutHistory"                <!-- the prop a change reloads (partial reload) -->
      :list="payoutHistory"               <!-- { filters, options } come from the list -->
      options-as="pills"                  <!-- or "select" -->
      :option-labels="{ status: 'Status' }"
      dates date-label="Made"             <!-- "Made from" / "Made to", UTC days -->
      search-label="Search by the counsellor's name or username, or the reference"
      label="Payout history filters"      <!-- the group's accessible name -->
  />
  <!-- const history = useAdminListFilters('history', { only: ['payoutHistory'] }) -->
  <Pagination :meta="payoutHistory.meta" label="Payout history pages" @navigate="history.goToPage" />
  ```

  - Every option the list allows is a group of pills (`aria-pressed`, "All" first) or a select.
  - `name-label` adds a name box -- only for a list with no search over the same names.
  - Name and search boxes are `AdminSearchBox` (a 300 ms pause, at least 2 characters).
  - Dates are sent after a short pause and only once they are a whole day (a date input reports partial years while
    one is typed).
  - "Clear filters" appears while any of the bar's own filters is set and clears only those; it first drops anything
    typed but not yet sent (the date inputs, and `AdminSearchBox.reset()`), so nothing is re-applied after it.
  - It stacks on a phone (each control full width, the two dates side by side) and lines up from `lg`.
- **`resources/js/Composables/useAdminListFilters.js`** -- `useAdminListFilters(prefix, { only })` returns
  `{ apply(changes, { replace, resetPages }), clear(names, { replace, resetPages }), key(name) }` for a control of a
  page's own. A change drops that list's page (back to 1) and keeps every other list's parameters; `resetPages`
  (prefixes, `''` for the unprefixed list) sends other lists back to page 1 too -- e.g. Refund requests' page-wide search:
  `apply({ search }, { replace: true, resetPages: ['failed'] })`. `goToPage(url)` (on the same object) turns a paginator click into a visit: **only that list's page number is taken
  from the link** (its `pageName`, sent in the list prop) and merged into the current query -- a list reloaded on its
  own keeps links the server built from an older URL, so following them as they are would drop or roll back the other
  lists' pages and filters (found in browser QA).
- **`resources/js/Support/adminListFilters.js`** -- the pure helpers (`listKey`, `listQuery`, `clearedListQuery`,
  `hasListFilters`, `isSendableDate`, `queryOf`, `pathOf`, `pageQuery` (a paginator link -> only its page, merged), and `createPendingQuery()`: a change made while an earlier
  visit is still on its way builds on that one instead of losing it), tested in `tests/js/adminListFilters.test.mjs`.
- **`AdminSearchBox`** now exposes `reset()` (drops a pending pause and empties the box without searching).

- **`resources/js/Components/Admin/AdminTabs.vue`** -- the admin area's tabs (RequestModal.vue's accessible pattern):
  `role` tablist/tab/tabpanel, `aria-selected`, `aria-controls`, a roving tabindex, Arrow keys / Home / End move between
  and select tabs. A solid segment control; on a narrow screen the row scrolls sideways instead of wrapping.

  ```vue
  <AdminTabs :tabs="tabs" :active="selectedTab" label="Payout sections" @change="selectTab">
      <!-- the active tab's content (the slot is the tabpanel) -->
  </AdminTabs>
  ```

  Props: `tabs` -- `[{ key, label, count?, countLabel? }]` (`count` is a badge, `0` shown, null/absent hidden;
  `countLabel` is what a screen reader hears after it), `active` (the key), `label` (the tablist's name). Emits
  `change(key)`; the page decides what that does.
- **`useAdminTabs(defaultKey, onlyByTab, { param = 'tab', always })`** (in `useAdminListFilters.js`) -- keeps the tab in
  the URL (`?tab=`, the default left out; `tabQuery()` in Support) with every list's parameters, and switches with a
  partial reload of that tab's props plus `always`. Same pending-query base as the lists, so quick clicks don't lose each
  other.

### SCRUM-555 (part 2) moves the rest onto this

- One URL-state system: the 28 `useAdminSearch.searchPage()` call sites move to `useAdminListFilters`, and
  `searchPage` is removed.
- The duplicated `paginatedResource()` helpers in the admin controllers are replaced by `AdminListFilters::toProp()`.
- One counsellor's own commission-free periods (the recognition page's JSON, `PlatformFeeWaiverService::LIST_LIMIT`)
  are still capped at 50 -- for part 2 to judge.

## What changed on the two pages

### Admin → Payouts (`AdminPayoutController`, `Pages/Admin/Payouts.vue`)

**Tabs** (`?tab=`; `AdminPayoutController::TABS`), so the page isn't one long scroll:

| Tab (`tab=`) | Shows | Notes |
|---|---|---|
| Counsellor payouts (`counsellors`, the default -- no `tab` in the URL) | Trigger a payout; Payout history | |
| Organisation payouts (`organisations`) | Organisations to pay out; Organisation payout history | only while the organisation revenue share is on |
| Payout accounts (`accounts`) | Organisation payout accounts waiting for review | badge: how many wait (one count query); only while the revenue share is on |
| Commission-free periods (`waivers`) | Commission-free periods | |

- Only the active tab's lists are computed; the others come back `null` (closures not run). An unknown `tab`, or an
  organisation tab while the revenue share is off, shows the default tab.
- The `tabs` prop is `[{ key, label, props, count? }]` -- `props` are the lists the tab shows, so the page knows what to
  reload when switching (that tab's props, plus `tab` and `tabs` for the badge). Switching keeps every list's page and
  filters in the URL; the tab shows at once with "Loading…" until its lists arrive.

| List (prop) | URL parameters | Filters | Before |
|---|---|---|---|
| Commission-free periods (`feeWaivers`) | `waivers_page`, `waivers_status` | status: upcoming / active / ended / cancelled (`PlatformFeeWaiver::scopeInStatus`, the same rules as `status()`) | first 50 |
| Organisation payout accounts waiting for review (`organizationPayoutAccounts`) | `accounts_page` | -- (oldest first) | oldest 50 + "showing X of Y" |
| Organisations to pay out (`payableOrganizations`) | `payable_page`, `payable_name` | organisation name | first 50 by id, computed in memory |
| Organisation payout history (`organizationPayouts`) | `org_payouts_page`, `org_payouts_status`, `org_payouts_name`, `org_payouts_from`, `org_payouts_to` | status, organisation name, date made | latest 20 ("Recent organisation payouts") |
| Payout history, counsellors (`payoutHistory`) | `history_page`, `history_status`, `history_from`, `history_to`, `history_search` | status, date made, search (counsellor name/username or reference -- the name filter) | 10 a page over a JSON API |

- The payout history is paged on the page itself; the JSON route `GET /api/administrator/payouts` (`admin.payouts`) is
  gone -- Payouts.vue was its only caller. This also fixes the search box that started empty (the page sent `search`
  but never showed it).
- `organizationPayouts` used to hold both organisation lists; they are now two props (`payableOrganizations`,
  `organizationPayouts`), each null while the revenue share is off, so each reloads on its own.
- "Organisations to pay out" pages organisations in SQL (`whereIn('id', GetOrganizationPayableBalancesAction::payable()
  ->select('organization_id'))`) and reads the balances of that page only. The hold column and the pay-out button are
  unchanged.
- The payout dates are shown in UTC/GMT. The "Trigger a payout" typeahead is unchanged; a payout just triggered shows
  on the page the server sends back.

### Admin → Refund requests (`AdminRefundRequestController`, `Pages/Admin/RefundRequests.vue`)

| List (prop) | URL parameters | Filters |
|---|---|---|
| Waiting for a decision (`refundRequests`) | `page`, `from`, `to` | date asked |
| Failed refunds (`failedRefunds`) | `failed_page`, `failed_from`, `failed_to` | date failed (the failed status change; its last update when none was recorded -- as the row shows it; a refund that failed more than once can match on an earlier failure) |

- The page's search (`search`: the payer's names or username, or a reference) applies to both lists and is their name
  filter; a new search reloads both and sends both back to page 1.
- Bug fixed: the waiting list's pager fetched the Inertia page route with `axios` and never showed page 2.
- The failed list was the latest 50 with a "showing X of Y" note; it now pages. It shows no more of the client than
  before (name and username). Both lists show their dates in UTC/GMT (the waiting list keeps "x days ago" under it).

## How to try it

### Test data

Seeded by `AdminListPagingDemoSeeder` (see `documentation/seeded-data.md`, "Admin list paging and filters"): every list
on both pages has a second page. Log in as the super admin **`mr_robertamoah`**. For the organisation lists, set
`PAYMENTS_ORGANIZATION_REVENUE_SHARE_ENABLED=true` in `.env.docker` and recreate the php container.

On an existing local database: `docker compose exec -u www-data php php artisan db:seed --class=AdminListPagingDemoSeeder`.

### Steps

1. Open `http://localhost:8000/administrator/payouts`. It opens on **Counsellor payouts**; the other tabs are
   **Organisation payouts**, **Payout accounts** (badge: 21) and **Commission-free periods**. Arrow keys move between
   tabs; the URL gets `?tab=…` (none for the first); reload and Back keep the tab. Each list shows 20 rows and a numbered pager under it, named for
   the list ("Payout history pages" ...).
2. **Payout history**: click page 2 -- the URL gets `history_page=2`. Click **failed** -- three FAILED payouts of
   Dr. ListPaging Counsellor, URL `history_status=FAILED`, back on page 1. Type `ListPaging` in the search, then pick a
   "Made from" date a week back -- the list narrows; reload the page and the same filters and rows come back.
   **Clear filters** resets the bar.
3. **Independence**: go to page 2 of "Organisation payout history" (Organisation payouts tab), then page 2 of "Payout
   history" (Counsellor payouts tab) -- the URL has both
   `org_payouts_page=2` and `history_page=2`, and each list stays on its page. In the browser's network panel each
   click asks only for its own list (`X-Inertia-Partial-Data`). Back undoes the last one.
4. **Commission-free periods**: click **cancelled** -- the two periods ended early.
5. **Organisations to pay out**: page 2 has "List Paging Demo Clinic 21"; type `Clinic 21` in "Organisation name".
   Each clinic's hold reason and disabled **pay out** button are as before.
6. Open `http://localhost:8000/administrator/refund-requests`. "Waiting for a decision" has 22 rows over two pages --
   page 2 now works. Search `ListPaging` and set **Asked from/to**; both apply. "Failed refunds" pages separately
   (`failed_page`) with its own **Failed from/to**.
7. Bad values in the URL (e.g. `?history_from=yesterday&history_status=NOPE`) show the whole list, with no error.
8. At 390 px wide the tab row scrolls sideways, the filter controls stack full width, the date pair sits side by side, and each row is a card.

A successful result: every list pages 20 at a time, filters and pages survive reload, Back and a copied link, and no
list says "showing X of Y" any more.

## Tests

- `tests/Feature/AdminListPagingTest.php` -- the helper (prefixes, options and their labels, echo, bad values
  ignored), 20 a page and independent page parameters (including `accounts_page`), every filter on both pages, the
  page-wide search with a list's dates, a partial reload computing one list, the Payouts tabs (only the active tab's
  lists computed, each tab, unknown and flag-off fallback, the badge count, a tab switch as a partial reload), the refund page-2 regression, and the
  demo seeder.
- Updated (not removed): `AdminPayoutControllerTest`, `AdminSearchTest`, `OrganizationPayoutAccountTest` (the cap test is
  now a paging test), `OrganizationPayoutTest`, `PlatformFeeWaiverAdminTest`, `AdminToDoCountsTest`,
  `SeederProductionGuardTest`.
- `tests/js/adminListFilters.test.mjs` -- the query helpers, page resets, tab queries, and the in-flight merge (answered, failed,
  cancelled by a newer change).
