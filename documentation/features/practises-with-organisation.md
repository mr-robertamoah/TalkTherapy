# Telling clients "Practises with {organisation}" (SCRUM-547, P8-7)

## What was built

When a counsellor's earnings from a client's own payment are shared with a provider organisation (the revenue share
agreed in SCRUM-541 and taken by the split from SCRUM-542), clients are now told which organisation -- by name only:

- **The counsellor's public profile** (`/counsellor/{counsellorId}`), under the profession: "Practises with Revenue
  Share Split Demo Clinic". Shown to everyone who can see the profile, signed out too -- but only while the counsellor
  is verified and not suspended (the profile is one to recommend, the same rule as its "share" link).
- **The payment section of a paid therapy** (`/therapies/{therapyId}`, the "Payment" section, where the client presses
  "pay now" or sees "Paid"): "Dr. RevShareSplit Counsellor practises with Revenue Share Split Demo Clinic."
- **The payment section of a paid group** (`/group-therapies/{groupTherapyId}`): one such line for each active
  counsellor of the group who shares with an organisation (P8-2 splits each group counsellor's earning by their own
  terms). A group in preview (invitation, former member) shows nothing.

Nothing else is said: no share, percentage, amount, compensation type, legal name or registration number is sent to the
browser. The profile gets one prop, `practisesWithOrganization` (the organisation's display name or `null`); a
therapy/group page gets `practisesWith` as a list of `{counsellorName, organizationName}` (empty when there is nothing to
say, and always empty for a free therapy or a group preview; a lazy prop, so a partial reload of `therapy` doesn't
resolve terms again). There is no public organisation page, so the name is plain text. The public profile route is now
throttled (120 a minute, `counsellor.show`), since every view resolves terms.

**Counsellors are told before they agree.** Wherever revenue-share terms are shown to be accepted
(`CompensationTermsSummary.vue` -- the counsellor's and the organisation's request queues and the request badge) a line
under the share says the organisation's name is shown to clients on the counsellor's public profile and where they pay,
never the share; the accept confirmation (both the counsellor's and an organisation admin's, for a counter-offer) says
the same.

### When the line is shown

Exactly when the split would take a share if a client started checkout now (`GetCounsellorPractisesWithAction`, which
calls `ResolveCounsellorRevenueShareTermsAction` with `now()` -- no second copy of the rules):

- `PAYMENTS_ORGANIZATION_REVENUE_SHARE_ENABLED` is on (`payments.organization_revenue_share.enabled`). **Off: nothing
  is shown anywhere**, because no share is taken;
- the counsellor's affiliation is **ACTIVE** (not pending, not ended);
- the organisation is a verified provider and not deleted;
- the terms in effect now carry a share above 0% (newer terms without a share end it).

If a counsellor ever qualified with more than one organisation, the one the split would use is named.

The line is about the counsellor, so it is shown in the payment section whether or not this particular therapy has
been paid, and even when an organisation's retainer covers it (no share is taken from an organisation's own payment,
but the counsellor still practises with that clinic).

## How to try it

1. Turn the flag on in the Docker environment: in `.env.docker` set
   `PAYMENTS_ORGANIZATION_REVENUE_SHARE_ENABLED=true`, then `docker compose up -d --force-recreate php`.
2. Sign in as `revshare_split_demo_client` (password `password`).
3. Open "Revenue Share Split Demo Therapy" from the home page. Open its **Payment** section: under "Payment per
   therapy" it reads **"Dr. RevShareSplit Counsellor practises with Revenue Share Split Demo Clinic."**
4. Click the counsellor's name to open their profile (`/counsellor/{id}`): under the profession it reads
   **"Practises with Revenue Share Split Demo Clinic"**. Sign out and open the same URL -- the line is still there.
5. Open `revshare_demo_agreed_counsellor`'s profile (Dr. RevShare Agreed): **"Practises with Revenue Share Demo
   Clinic"** -- the clinic with the 15% share, not the second clinic they are active with on terms without a share.
6. Profiles of `revshare_demo_pending_counsellor` and `revshare_demo_new_counsellor` (affiliation still PENDING) show
   no line. (Accepting the pending proposal in step 8 makes theirs show it.)
7. Set the flag back to `false` and recreate `php`: every line above disappears.

8. As `revshare_demo_pending_counsellor`, open My Organizations: the clinic's pending proposal (12.5% share) has the
   line "While the share applies, the organization's name is shown to clients ...", and pressing accept asks for
   confirmation with the same notice.

Success: the organisation's name and nothing else -- inspect the page's Inertia props (`data-page` on `#app`) and there
is no `revenueShareBps`, percentage or amount for the agreement.

## Test data

No new seed data; it reuses:

- `OrganizationRevenueShareSplitDemoSeeder`: client `revshare_split_demo_client`, counsellor
  `revshare_split_demo_counsellor` (Dr. RevShareSplit Counsellor), ACTIVE with **"Revenue Share Split Demo Clinic"** at a
  20% share; therapy "Revenue Share Split Demo Therapy" (paid, per therapy).
- `RevenueShareTermsDemoSeeder`: `revshare_demo_agreed_counsellor` (shows "Revenue Share Demo Clinic"),
  `revshare_demo_pending_counsellor` and `revshare_demo_new_counsellor` (show nothing).

All passwords are `password`. The flag `PAYMENTS_ORGANIZATION_REVENUE_SHARE_ENABLED` must be on (it is off by default,
and the seeders only turn it on for themselves while seeding). See `documentation/seeded-data.md`.

## Code

- `app/Actions/Organization/GetCounsellorPractisesWithAction.php` -- `execute(?Counsellor)` returns the name or null;
  `forPayable(Therapy|GroupTherapy)` returns the rows for a payment section.
- `CounsellorController::show` (`practisesWithOrganization`), `TherapyController::getTherapy` and
  `GroupTherapyController::getGroupTherapy` (`practisesWith`, lazy) -- only these pages; no listing computes it, so no N+1.
- `resources/js/Pages/Profile/Counsellor/Show.vue`, `resources/js/Components/TherapyPaymentDetails.vue` (reads the page
  prop with `usePage()`), `resources/js/Components/CompensationTermsSummary.vue` (the notice).
- `ResolveCounsellorRevenueShareTermsAction`: its more-than-one-organisation warning is now written at most once an hour
  per counsellor (`Cache::add("revshare-multi:{id}")`), so page views can't flood the log.
- Copy: `lang/en/counsellors.php` (`profile.practises_with`), `lang/en/payments.php` (`details.practises_with`),
  `lang/en/organizations.php` (`revenue_share.public_notice`, and the two `confirm_message*` lines).
- Tests: `tests/Feature/PractisesWithOrganizationTest.php`.
