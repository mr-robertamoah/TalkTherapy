# TalkTherapy — Project Rules

TalkTherapy is a Laravel + Inertia/Vue platform connecting people seeking mental health support
with verified counsellors (see `README.md` for the product overview, and
`documentation/implementation_plan.md` for the current backlog).

## Stack & environment

- **Backend**: Laravel 12, Inertia Laravel v2, Sanctum, Laravel Reverb (websockets), Breeze.
- **Frontend**: Vue 3 + Inertia v2 (`@inertiajs/vue3`), Tailwind 3, Vite 6.
- **Tests**: Pest 3 (`pestphp/pest`, `pestphp/pest-plugin-laravel`).
- **DB**: MySQL 8.
- **Dev environment**: Docker Compose (`docker-compose.yml`) — services are `php` (app),
  `vite` (dev server, :5173), `web` (nginx, :8000), `db` (MySQL), `queue` (Supervisor: queue worker + Laravel scheduler), `reverb`
  (websockets, :8081), `mailpit` (SMTP catcher, :8027 UI). `.env.docker` is the env file actually
  used by containers (via `env_file:`, not a bind-mounted `.env`); the plain `.env` is for
  running things directly on the host, outside Docker, and the two are **not** kept in sync
  automatically — check both if something behaves differently in vs. out of Docker.
- See `.claude/memory.md` for architecture notes, known technical debt, and conventions that
  don't belong in this file because they change often.

### Common commands

```bash
docker compose up -d                                    # start the full stack
docker compose logs -f <service>                        # tail a service's logs
docker compose exec php php artisan test                 # run Pest tests
docker compose exec php ./vendor/bin/pint                # format PHP (Laravel Pint)
docker compose exec php php artisan migrate               # run migrations
docker compose exec vite npm run build                    # production frontend build
```
Emails sent in the Docker environment are caught by Mailpit, not actually delivered — view them
at http://localhost:8027.

`docker compose exec php ...` runs as root, so any file it creates under `storage/` (a new day's log,
a cache directory) is root-owned, and the app (www-data) can't write it until the php container
restarts. For one-off artisan commands that write there (`cache:clear`, `tinker`, scheduler runs),
add `-u www-data`: `docker compose exec -u www-data php php artisan ...`. `tinker` also needs a writable
home for its config: `docker compose exec -u www-data -e HOME=/tmp php php artisan tinker`.

`docker/php/entrypoint.sh` is copied into the php image at build time (the queue and reverb
containers use the same image), so after changing it run `docker compose build php queue reverb`
before `docker compose up -d --force-recreate php queue reverb`. Recreating alone keeps the old one.

## Branching & releases

Branch flow: `feature/*` / `bugfix/*` / `hotfix/*` → PR into `develop` → promote `develop` → `testing` →
promote `testing` → `main`. All four branches (`develop`, `testing`, `main`, plus whatever
`feature/bugfix/hotfix` branch you're on) already exist on `origin` — never create a competing
long-lived branch for these roles.

- New work (fixes or features) branches off `develop`, named `feature/<slug>`, `bugfix/<slug>`, or
  `hotfix/<slug>` depending on which of the three buckets in "How much process a task needs"
  applies.
- Every such branch's PR targets `develop`, never `testing` or `main` directly.
- Promotion from `develop` → `testing` → `main` happens as its own PR (`develop` into `testing`,
  then `testing` into `main`) once the accumulated changes are ready — this is what `/release`
  and the `devops-engineer` subagent check readiness for.
- Never merge your own PRs, at any stage of this chain.

## How much process a task needs

Not every change deserves the same ceremony. Match the weight to the work:

- **Bug fixes, chores, config/infra tweaks, small direct requests**: work like you would on any
  other task — investigate, fix, verify, done. No ticket, no subagent sequence required. Use the
  `/bugfix` command as a starting checklist if useful.
- **New user-facing features**: require a Jira ticket with acceptance criteria before
  implementation starts (see below), and go through the fuller review sequence in
  `.claude/workflows/feature-development.md` using the project's subagents (see below). Use the
  `/start-feature` command to kick this off.

If you're not sure which bucket something falls into, ask.

## Autonomous execution

Once a direction is set — a bugfix/chore (no gate needed per above), or a feature/epic that has
already been through the `/start-feature` plan-and-approval gate — proceed through the rest of
that work's full workflow (implement → Pint + Pest → `reviewer`/`security-engineer` (and others
as relevant) → apply fixes → commit → push → PR → Jira comment + transition) without pausing for
a per-step or per-ticket go-ahead. This includes moving on to the next sub-ticket in an
already-approved epic's dependency chain (e.g. an epic's M1 → M2 → M3 milestones, or a chain of
Jira sub-tickets) without waiting to be told to continue.

**Pause and wait for the user only when:**
- A product/design decision is genuinely ambiguous or consequential enough that guessing wrong
  is costly (not just "any reasonable person might phrase this differently" — a real fork).
- A clarifying question is needed because required information is missing or contradictory.
- The next unit of work isn't determined by the current chain — e.g. the dependency chain just
  ended, or there are multiple unrelated valid tickets/epics to pick up next and no obvious
  reason to prefer one.
- Continuing would require branching off a PR that hasn't been merged yet (never stack a new
  branch on top of unmerged work just to keep moving) — open the PR, note that the next ticket
  is blocked on it merging, and wait. Work that's genuinely independent of the unmerged PR can
  still proceed without waiting.

**Unaffected by this — always still apply, autonomy or not:**
- A brand-new epic/feature (not yet covered by an approved plan) still goes through the full
  `/start-feature` sequence and waits for explicit approval before any code is written.
- Never merge your own PRs.
- Never skip or silently ignore a failing test, lint error, or a reviewer/security-engineer
  finding — apply fixes or explicitly flag why one is deferred (with a follow-up ticket).
- All the other hard rules in "General rules" below (no `Co-Authored-By` trailer, no destructive
  git ops without confirmation, etc.) are unchanged.

**Decision log**: every non-trivial decision made without asking first — a scope narrowing, a
design choice where the ticket text was ambiguous, a deviation from what a ticket literally
says, a resolved architectural question — gets a short entry in `documentation/decision-log.md`,
in addition to (not instead of) the usual per-ticket Jira comment. The log is the single place to
see the trail of judgment calls across an epic without digging through every ticket's comments.

## Jira

This project uses Jira for feature-level work, through this repo's own helper script,
`.claude/scripts/jira.py` (Jira REST API with the developer's own API token). Each repo has its own
script and its own `*_JIRA_*` environment variables, so every repo can point at a different Jira
site and account. Setup is in the script's header: `TT_JIRA_SITE`, `TT_JIRA_EMAIL` and
`TT_JIRA_API_TOKEN` in `~/.profile`. Check it with `.claude/scripts/jira.py whoami`.

Common calls: `show KEY --comments`, `search '<JQL>'`, `create <Type> <Summary> --desc-file F`,
`comment KEY --file F`, `transition KEY "In Progress"|"In Review"|Done`, `edit KEY --priority P`,
`link FROM Relates TO`. Descriptions and comments are written in Markdown (write long ones to a
file in the scratchpad and pass `--file` / `--desc-file`). Prefer this over guessing ticket
details. Never invent a ticket's contents; if the script isn't set up or a ticket is ambiguous, ask.

The claude.ai Atlassian connector (`mcp__claude_ai_Atlassian__*`) is no longer the primary route:
it is tied to one account across every repo, and its v1 endpoint stops working on 2027-03-01.

Sprints: until `TT_JIRA_BOARD_ID` is set and real sprints are in use (`boards`, `sprints`,
`sprint-add`), keep the manual `sprint-N` label + priority substitute described in "Sprint
tracking" in `.claude/agents/project-manager.md`.

## Subagents

Project-specific subagents live in `.claude/agents/` and mirror the roles of a small engineering
team. Reach for them the way you'd loop in a specific teammate — not as a mandatory gate on every
task, except where "How much process a task needs" above says a feature requires the full
sequence:

- `product-owner` — turns a request/ticket into acceptance criteria, requirements, risks. Never
  writes code.
- `project-manager` — breaks approved requirements into milestones, dependencies, risks.
- `architect` — reviews design against the existing Laravel/Inertia architecture before or after
  implementation; rejects changes that add unnecessary coupling or duplication.
- `software-engineer` — implements. This is usually you, directly; delegate to the subagent when
  you want an isolated, independent implementation pass (e.g. inside a worktree) instead.
- `reviewer` — code review for maintainability, readability, simplicity, duplicated logic.
- `security-engineer` — auth, authorization, secrets, input validation, dependency risk.
- `qa-engineer` — validates acceptance criteria, runs the Pest suite, checks edge cases and
  regressions, and (for full-ceremony features with a UI component) browser-verifies the golden
  path via Playwright MCP — see `.claude/workflows/playwright-qa.md`.
- `devops-engineer` — Docker/Compose changes, migrations, env vars, rollback, monitoring.

## Feature documentation

After completing a **feature** (not a small bug fix, unless asked), write
`documentation/features/<feature-slug>.md` describing what was built and exactly how to try it
out: steps to reproduce, any sample data/accounts needed, URLs, and what a successful result looks
like. Treat it as a hand-off doc for someone who wasn't in the conversation.

If the feature needs data that doesn't already exist from a normal seed (a new model, a specific
state, an edge case like an anonymous/unverified/expired record), add it to
`database/seeders/DatabaseSeeder.php` (or a dedicated seeder it calls) rather than expecting
manual setup through the UI or `tinker` before the feature can be tried out. Then, in that
feature's `documentation/features/<feature-slug>.md`, include a "Test data" section naming exactly
which seeded account(s)/record(s) to use — see `documentation/seeded-data.md` for the full current
roster of seeded accounts and their credentials, and keep it updated when seed data changes.

## General rules

- If requirements are unclear, ask questions — do not invent requirements.
- Prefer maintainability over cleverness; follow existing architecture and naming conventions.
- Before writing or reviewing any Vue/Tailwind UI, use the `frontend-design` skill
  (`.claude/skills/frontend-design/`) — it catches decorative glassmorphism/blur and other
  generic-AI-template tells this app has drifted into before.
- Keep commits small and focused.
- Do not add a `Co-Authored-By: Claude ...` trailer (or similar) to commit messages.
- Run the formatter, linter, and test suite before calling a feature done; never skip or silently
  ignore a failing test.
- Never merge your own PRs.
- Security is mandatory, not a nice-to-have; performance should not regress.
- For a UI change, "used the feature in a browser" means driving the actual running app with the
  Playwright MCP tools, not just reading the code — see `.claude/workflows/playwright-qa.md` for
  when this is mandatory (full-ceremony features) versus available-on-judgment (bugfixes/chores).
- When wrapping up a feature (full-ceremony work), produce: Summary, Risks, Testing Performed,
  Deployment Notes — the QA/DevOps subagents' outputs cover most of this already.
