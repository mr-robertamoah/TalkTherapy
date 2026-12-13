# Admin consistency -- headings, spelling, paging, platform settings, labelled inputs (SCRUM-527, UI-18)

## What was built

- **One page heading everywhere.** Every admin page has exactly one `<h1>` (Read log, Organisation billing, Refund
  requests, Reports, a report's page, Safeguarding exceptions, Suspensions and Payouts gained theirs). A Pest test
  (`tests/Feature/AdminConsistencyTest.php`) fails if an admin page has none or two.
- **"Organisation", sentence case.** Admin page text says "Organisation" ("Organisation billing", its column, caption
  and intro), headings are sentence case ("Refund requests", "Trigger a payout", "Payout history").
- **Platform settings** -- Admin > Money > **Platform settings** (`/administrator/platform-settings`,
  `administrator.platform_settings`): the platform fee (%) and the minimum payout per currency, **moved** off the top of
  Payouts. Every input is labelled ("Platform fee (%)", "Minimum payout (GHS)", ...). Saving uses the same routes as
  before; only a **super administrator** can change them -- a normal administrator sees the values read-only, with a
  note. The fee change is still confirmed first. Payouts links to the new page.
- **Pagination** (every admin list and the other places that use `Pagination.vue`): a `nav` landmark ("Pages", or a
  more specific name) with a list, the current page announced (`aria-current="page"`), "Previous"/"Next" in the
  reader's language, each target at least 44x44px, and no HTML from the server (labels are read as text).
- **Users** pages with numbered pages instead of "get more" (search and the table as before).
- **How-tos** is now like the other admin lists: a search box (name or page, in the URL), a table with **Edit** and
  **Delete** in each row, numbered pages (15 a page), and **create how-to** beside the search. The old checkbox filters
  are gone.
- **Organisation billing**: retrying or lifting on one row no longer disables the buttons on every other row.

## How to try it

Test data: the super admin `mr_robertamoah`, and the normal admin `suspension_demo_normal_admin` (password
`password`; see `documentation/seeded-data.md`). The seeded how-tos and organisations are enough; no new seed data.

1. As `mr_robertamoah`, open each admin page from the sidebar -- each has one large heading at the top (a screen
   reader's heading list shows one level-1 heading).
2. Money > **Platform settings**: change the fee -> confirm -> "Platform fee updated."; change a minimum payout ->
   save. Click a label: its input gets focus. Money > Payouts no longer has these, and links to the new page.
3. Sign in as `suspension_demo_normal_admin`: Platform settings shows the values with disabled inputs and "Only a
   super administrator can change them."
4. People > Users: numbered pages under the table (with enough users); page 2 replaces the list; the current page is
   dark and announced as current. With a search, pages stay within the results.
5. Content > How-tos: search "Home" (or a how-to's name); Edit and Delete in a row; create one. With more than 15,
   numbered pages appear.
6. Money > Organisation billing (the seeded billing-suspended organisation): start "Lift suspension" on one row -- the
   other rows' buttons stay enabled.
7. At 390px: the pagination buttons wrap and stay 44px; tables become stacked cards.

## Notes

- Commission-free periods stayed on Payouts (a list with its own actions, not a setting).
- Server refusal messages that say "organization" are unchanged (shared outside the admin area).
