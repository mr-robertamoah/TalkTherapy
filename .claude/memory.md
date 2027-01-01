# Project Memory

Living notes for this repo — update as things change. `CLAUDE.md` covers rules/process; this file
covers facts.

## Project Architecture

Laravel monolith serving an Inertia.js v2 + Vue 3 SPA (no separate frontend/backend split — see
the discussion in `documentation/implementation_plan.md` on why full separation isn't recommended
right now). Domain model centers on `Therapy`/`GroupTherapy` (currently being unified in
`resources/js/Pages/UnifiedTherapy.vue`), each containing `Session`s, tied to a `TherapyCase` with
`TherapyTopic`/`TherapyTopicSession` structuring what's discussed. Real-time chat is `Discussion`
+ `Message`, broadcast over Laravel Reverb.

Organisation billing (SCRUM-420): `ComputeOrganizationChargeBreakdownAction` is the one place an organisation's
bill for a one-to-one therapy is worked out from its counsellor's terms -- used by the card charge
(`ChargeOrganizationForModelAction`) and the retainer invoice. Card charges store the split on `transactions.breakdown`
(`$hidden`), and earnings are made from it. `GetTherapyClientsAction` is who a therapy's payment is for.
Group places (SCRUM-594/595): whoever pays -- the member or an organisation's card -- the group's listed price
is split by `SplitGroupPlaceAmongCounsellorsAction` (equal parts, fee per part, nothing left over); no counsellor terms.
An organisation pays for a group place only per use, if the group accepts organisation-sponsored members
(`GroupTherapy::acceptsSponsoredMembers()`, the creator's one-off choice; not chosen = not accepted) and
`GroupPlaceCover::refusal()` allows it (cap checked at the session's price for a per-session group).
SCRUM-616: a **retainer covers one-to-one therapy only** (`GetRetainerCoveringOrganizationAction` answers null for any
group; no invoice line for a group session); a group place is paid per use on either billing mode (its group setting and
cap). A client can decline one therapy's cover (`Therapy::organizationCoverDeclined()`, once only); sessions that started
before it stay the organisation's (`coveredDespiteDecline`). A retainer invoice line for a person's place counts as paid
(`OrganizationInvoiceLine::billedFor`). `SessionService::withSessionLock` locks a 1:1 therapy's row before the session's.
Don't reintroduce group cover through the retainer.

## Coding Standards

- PSR-style PHP, formatted with Laravel Pint (`docker compose exec php ./vendor/bin/pint`).
- Backend tests in Pest (`tests/`), run via `docker compose exec php php artisan test`.
- Vue SFCs under `resources/js/Pages` (route-level) and `resources/js/Components` (shared).
- SCRUM-558: deleting sessions in bulk with the query builder (no model events) must call
  `SessionEndReview::closeOpenFor($sessionId)` for each, or an open session end review is left in the admin queue
  about a session that is gone. `Session`'s `deleting` hook only covers model deletes.
- Follow existing patterns before introducing new ones — this codebase already has parallel
  Therapy/GroupTherapy implementations from before the unification effort; don't add a third.

## Technology Stack

PHP 8.4 · Node 22 LTS (dev image, `vite` service, prod image and CI, SCRUM-507) · Laravel 12 · Inertia Laravel v2 · Vue 3 · Tailwind 3 · Vite 6 · Sanctum · Laravel Reverb ·
Laravel Breeze · Pest 3 · MySQL 8 · Docker Compose · Mailpit (dev-only SMTP catcher) · Mailgun
(real mail provider, configured but commented out in `.env.docker` while Mailpit is active).

## Repository Structure

- `app/Models`, `app/Http/Controllers`, `app/Services`, `app/Jobs` — standard Laravel layout.
- `resources/js/Pages` — Inertia page components; `resources/js/Components` — shared Vue
  components.
- `routes/web.php` (Inertia pages) and `routes/api.php` (JSON endpoints, e.g. `/api/counsellors/
  random`, `/api/posts`) coexist — most of the app is server-rendered-props via Inertia, not a
  pure API.
- `documentation/` — `project_plan.md` and `sprint_plan.md` are the original backlog (kept as
  history); `implementation_plan.md` is the current, reconciled source of truth; `features/` holds
  per-feature try-it-out docs.
- `docker/` — `php/Dockerfile` + `entrypoint.sh`, `nginx/default.conf`, `queue/supervisord.conf`,
  `reverb/supervisord.conf` + `entrypoint.sh` (all dev-only). `docker/prod/` is the production image (SCRUM-505):
  one image, roles web/reverb/worker/scheduler/migrate, never migrates or generates a key on boot -- see its README.

## Common Commands

See "Common commands" in `CLAUDE.md`.

## Naming Conventions

- Migrations: `create_<table>_table.php` / `<verb>_<detail>_<table>.php` for alterations.
- Controllers named after the primary resource (`TherapyController`, `SessionController`), not
  by HTTP verb or page.

## Known Technical Debt

- TT-1.1/SCRUM-14's frontend piece is resolved: `TherapyComponent.vue`'s `getMessageTo()`/
  `getMessageFrom()` now branch on `props.therapyType === 'group'` and read `addedby`/`counsellors`
  instead of assuming a single `therapy.counsellor`/`therapy.user` field (fixed in SCRUM-66, PR #18).
  The backend access-control half (GroupTherapy's `isParticipant`/`isUser`/`isCounsellor` stubs,
  plus `User::isGuardianOfAUserFor()`) was fixed in SCRUM-14/SCRUM-63. The
  `UpdateIndividualTherapyFormModal.vue`/`UpdateGroupTherapyFormModal.vue` validation-logic
  duplication identified in the same scoping pass was also resolved (SCRUM-67 — extracted into
  `resources/js/Composables/useTherapyFormValidation.js`; since SCRUM-517 the create/edit twins are one form each
  with a `mode` prop, and those checks live in `resources/js/Support/therapyForm.js`). TT-1.1 has no known
  outstanding pieces.
- Only the php container migrates and seeds (`docker/php/entrypoint.sh`, under a `flock`), and seeds
  once: the marker is `storage/framework/.seeded` on the bind mount (SCRUM-373). It also sets storage
  permissions (`docker/php/storage-permissions.sh`, SCRUM-376/378). That entrypoint is copied into
  the image at build time, so changing it needs `docker compose build php queue reverb` before a
  recreate.
- `.env` (host) and `.env.docker` (container, via `env_file:`) are two separate files that drift
  — always check which one actually applies before trusting a config value.
- `phpunit.xml` routes test runs to an isolated sqlite DB via matching `<env>`/`<server>` entries
  (SCRUM-60) — `<env>` alone doesn't work here because Laravel's env resolution reads `$_SERVER`
  before `$_ENV`/`getenv()`, and PHPUnit's `<env force="true">` never touches `$_SERVER`. If this
  ever needs re-verifying: confirmed (SCRUM-62) that `php artisan config:cache` is never run
  anywhere in this project's local Docker entrypoint, CI workflows, or the production deploy
  script (`.github/workflows/main.yml` uses `cache:clear`, not `config:cache`) — so the "cached
  config bakes in the real DB connection and phpunit.xml's overrides have nothing left to
  override" failure mode is currently only theoretical. `tests/TestCase.php::setUp()` also throws
  loudly if the resolved DB connection isn't `sqlite`, as an independent safety net regardless of
  which mechanism would otherwise have failed.
- Laravel Reverb 1.10 (composer.lock pins v1.10.0) can't close a user's existing websocket
  subscriptions from the server (SCRUM-386): `terminate_connections` fails with a 500 when the
  user's first channel is a private one, which is always true here because every signed-in user
  subscribes to `users.{id}` first. So someone who leaves a group, or loses access to a therapy,
  keeps the channels they already joined until they disconnect or reload. Exposure is limited to
  the presence roster and the id-only "a message arrived" pings. **Revisit trigger:** when Reverb is upgraded past 1.10,
  re-test `terminate_connections` for a user whose first channel is private and, if it works,
  close a leaver's subscriptions from the server.
- **Conventions from the first release check (SCRUM-413, 2026-11-10):**
  - Never read `env()` outside `config/` (and `bootstrap/` only for what can't wait for config): once config is cached
    it returns null and the setting silently falls back to its default. Input ceilings live in `config/limits.php`;
    trusted proxies in `config('app.trusted_proxies')`, applied in `AppServiceProvider::boot`.
  - Name new migrations with **today's** date (`php artisan make:migration`), never a future one: 14 migrations are
    dated 2026-11-12..21, and one created before those dates sorts ahead of them on a fresh install but runs after them
    on an existing database.
  - A migration's `down()` drops an index before its column (SQLite can't drop an indexed column).
- **Frontend dependency changes and the dev server (SCRUM-406, 2026-11-10):** the `vite` container has its own
  `node_modules` (a volume): the host's `node_modules` is not what the app runs, so check packages inside the container.
  Vite's pre-bundle cache (`node_modules/.vite/deps`) did NOT rebuild after `npm install` changed a package, and the
  dev server (`public/hot` present) kept serving the old version: SCRUM-405's first browser QA ran against Inertia v1.
  After any npm change: `docker compose exec vite rm -rf node_modules/.vite && docker compose restart vite`, then confirm in
  the browser that the new code is what runs before doing browser QA.
- **Inertia history is encrypted (SCRUM-406):** `config/inertia.php` `history.encrypt` (default true) is the switch;
  `HandleInertiaRequestsV2` encrypts per request only where the browser can (https or a localhost host,
  `App\Support\InertiaHistory`) -- asked to without `crypto.subtle`, Inertia v2 breaks navigation. `Inertia::clearHistory()`
  runs on sign-out and account closure (after the session is replaced -- the flag lives in it) and on the login page.
  Signed-in Inertia responses get `Cache-Control: no-store`. In the browser, `history.state.page` is an ArrayBuffer.
  The host's `node_modules` is not the app's: build assets in the `vite` container only (a host build would ship stale packages).
- The Inertia client and server are both v2 since SCRUM-405 (2026-11-10): `@inertiajs/vue3` 2.3.x with
  `inertiajs/inertia-laravel` 2.x. **The admin sidebar's badges stay on their own JSON route on purpose**
  (`GET /administrator/badges`, `useAdminBadges.js`) -- decided in SCRUM-410 (2026-11-10, the user's choice). A
  deferred prop (`Inertia::defer`) loads through a partial reload, and a partial reload runs the page's whole
  controller again (only the props it returns are filtered): each admin navigation would run it twice, the cost
  SCRUM-387's review removed by moving the badges off a partial reload. Don't re-raise it unless every admin page's
  props become lazy closures. v2 behaviour to remember: partial reloads (`router.reload({ only })`) are
  async -- they don't cancel other visits and show no progress bar; `router.replace` is client-side only
  (use `router.get(url, data, { replace: true })` for a server visit).

- **Counsellor verification is current, not historical (SCRUM-31, 2026-11-06).**
  `Counsellor::isVerified()` means verified, not ended (`verification_expires_at`) and not revoked
  (`verification_revoked_at`); `wasEverVerified()` is "has `verified_at`". Every gate on new work
  uses `isVerified()`; taking on a client goes through `EnsureCounsellorMayTakeOnClientsAction`.
  Never write `verified_at` directly to verify someone -- `ApplyCounsellorVerificationAction` sets
  the end date and records it. Tests and seeds that create a verified counsellor by hand need a
  `verification_expires_at` too (the factory sets one; `unverified()`, `lapsed()` and
  `verificationEndingIn()` states exist).

- **Discovery lists and cards (SCRUM-113/114/389, 2026-11-07).** Home/Public lists rank in SQL
  (`App\Support\PreferenceRanking`, `PreferenceMatch`) with a `?seed=` that the client sends back for
  stable paging; never sort them in PHP after paginating. A card's button comes from the server
  (`ResolveTherapyCardStateAction` -> `viewer.action`); don't re-derive it in Vue. An assistance
  request's direction is `Request::isAssistanceOffer()` / `direction`, never guessed from party types.
  Counsellor viewers are never matched on a client's religions (special-category data).

- **Admin search and the counsellor dashboard (SCRUM-390/391/393, 2026-11-07).** Every admin list
  searches through `App\Support\AdminSearch` (`term()`, `person()`, `withoutInvolved()`) and the
  `AdminSearchBox` + `useAdminSearch` frontend; a new admin list should too, and a row a viewer sees only
  as "involved" must be excluded by the same rule its resource masks by (one method, not a copy).
  Counsellor names go through `Counsellor::whereName`. "Free counsellor place" in a query is
  `GroupTherapy::whereCanTakeCounsellor` (kept in step with `canTakeCounsellor()`). The dashboard's
  `Request::scopeAwaitingCounsellor` lists by type -- add a new counsellor-answerable request type
  there too. Cards share `TherapyCardFrame` (kind by colour) and `PreferenceMatchMark`.

- **Group helpers and public lists (SCRUM-392, 2026-11-07).** Use `GroupTherapy::creatorUser()`,
  `isCreatedBy()`, `isFull()`, `hasFreeCounsellorPlace()`/`canTakeCounsellor()` -- never re-derive them
  inline. The Home/Public lists use the `publicForOutsider(?User)` model scope; it hides the viewer's
  own therapies, so it is never an access check. Counsellor offers to help are capped per day
  (`EnsureCounsellorOfferCapAction`). There is one join modal (`JoinGroupTherapyModal`, incl.
  invitation links). Resources send raw `status` plus `statusLabel`.

- **Quick help chat (SCRUM-33, 2026-11-08).** "I need help now" is mounted at the app root
  (`resources/js/app.js` → `HelpNowRoot`), not in a layout. A help chat is a `HelpRequest` plus a
  private, free Therapy + Session flagged `is_help_chat`: **every new therapy/session list, count,
  calendar or stat must call `withoutHelpChats()`**. Help routes are `help.*` and are open to suspended
  accounts (the middleware allowlist) -- keep new help routes under that name and check access in the
  action. Countries come from `resources/data/countries.json` (`App\Support\Countries`,
  `CountrySelect`); regenerate with `npm run countries:generate`, never hand-edit.
  Admin queue (TT-4.4b): who may take or answer a request is decided only by the `Counsellor` scopes
  (`ableToTakeUrgentHelp`, `availableForUrgentHelp`, `mayHelpWith`) and
  `RingAvailableCounsellorsAction::{mayAnswer, ringingFor}`; don't re-derive it. An admin
  "involved" in a request (`HelpRequest::involvesAdmin`) never sees it, and every status change
  calls `HelpBroadcast::queueChanged`.
  After the chat (TT-4.4c): "invite to a regular therapy" is only an invitation; the person goes
  through the normal therapy form/request (`HelpRequest::canInviteToTherapy`). Help chats are deleted a
  year after ending (`PruneHelpChatTranscriptsAction`, held while `HelpRequest::hasOpenReport`). Any
  new place that stores help-chat content (attachments, notes) must also be cleaned up there.
- **Safety flags (SCRUM-32, 2026-11-08).** Behind `SAFETY_FLAGS_ENABLED` (off; `safety_flags` route
  middleware, `features.safetyFlags` prop). Who an admin is "involved" with in a therapy/group is
  `TherapyTrait::involvesInOversight` (shared with reports) -- don't copy it. Group members are referred to
  by `App\Support\GroupMemberKeys` keys, never user ids. Admin pages/routes use `SafetyFlag::public_id`,
  never the sequential id, and the live ping goes only to uninvolved admins' `users.{id}` channels.
  Handling (TT-4.3b/c): "still needs someone" is `SafetyFlag::scopeWhereUnresolved` (incl. withdrawn after
  acknowledgement); notices go through `SendSafetyFlagNoticeAction` only; any new free-text column on a
  flag must be added to `SafetyFlag::FREE_TEXT` so anonymisation clears it.

- **Notification center (SCRUM-39, 2026-11-08).** The rules live in `App\Support\NotificationCenter`
  (who sees what, what's hidden, what the list never marks read); read notifications only through it or the
  guarded `DatabaseNotification`. Every `'database'` notification implements `ShownInNotificationCenter`
  (`present()` from saved data only -- no look-ups, never more than its email), a test enforces it. A class
  sent only to (super) administrators implements `SentOnlyTo(Super)Administrators`. Listeners in
  `app/Listeners` with a typed `handle()` are auto-discovered -- don't also `Event::listen` them (if a deploy
  ever caches events, rebuild the cache). The bell's live ping is `notifications.changed` on `users.{id}`,
  content-free; the older `'broadcast'`-channel toasts in `AuthenticatedLayout.vue` are separate (debt).
  The bell's frontend state is `useNotifications.js` (module-level, cleared by `forUser()` on account change;
  list responses carry a generation). The safety notice's dialog state is `useSafetyNotice.js`, shared with the
  bell -- open it through that, never a second dialog.
  Notifications are pruned nightly (`PruneNotificationsAction`, the owner's `users.notification_retention_days`
  or `NOTIFICATIONS_RETENTION_DAYS`). Nothing may rely on an old notification row still existing -- except an
  unread safety notice, which is never pruned. A new notifiable type needs adding to the prune's passes.
  A new notification that stores a person's name or their own free text must store `WardRef::of($thatPerson)`
  and be added to `AnonymiseClosedAccountAction::NOTICES_NAMING_A_PERSON` (and its key to `NAME_KEYS` or
  `TEXT_KEYS`), or closing that account leaves it behind (SCRUM-384/396).
- **Help reports and push (SCRUM-398/399, 2026-11-09).** A help chat is never reported through the generic report
  endpoint; it is reported as the `HelpRequest` (`help.requests.report`), and every report presenter asks
  `Report::masksReportedIdentity()` -- a new place that shows a report must too. Who asked is revealed only through
  `help_request_identity` (logged). Web push goes through `HelpBroadcast::send` (ring and close events) into
  `SendHelpPushJob` on the `urgent` queue; never push anything about the person. `public/sw.js` must never cache pages.
- **Links and whispers (SCRUM-415/68/418/419, 2026-11-12).** No link acts on GET: opening shows `Links/Confirm`
  via `PreviewLinkAction` (a group member invitation shows the group's page), POST `api.links.join`
  (`LinkService::confirmLink`) acts. A new acting link type needs a `preview()` reading its few fields directly
  (masked names via `displayNameOf()`, not a card's resource), one `COPY` entry in `Confirm.vue`, and checks shared
  with its locked act; `EnsureCanUseLinkAction` holds the per-link checks, the suspended-counsellor
  one included. Mark a
  link used with `Link::markUsed()`, never `deactivate()` -- a used link is never switched back on. Whispers that need
  to know who sent them go on a **presence** channel and read `metadata.user_id` (Reverb stamps it,
  `accept_client_events_from = members`); a name comes from the member list (`handle.member(id)`), never the payload.

## Current Sprint Goals

See `documentation/implementation_plan.md` → "Reconciled Sprint Roadmap". Sprint 1 (Platform
Stability) is the current priority; nothing else should ship ahead of it.

## Frequently Used Jira Labels

Not yet established — define these once the team settles on labels (tickets are filed with
`.claude/scripts/jira.py`), and record the convention here.

## Deployment Environments

- **Local dev**: Docker Compose, as described in `CLAUDE.md`.
- **Production**: AWS EC2, continuously deployed via AWS Systems Manager Run Command (no open SSH
  port) — see `README.md` → "Deployment".
