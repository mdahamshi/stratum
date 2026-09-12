# AGENTS.md

Instructions for AI coding agents (opencode, Claude Code, etc.) working on this repo.

## What this is

A storage-aware backup and recovery SaaS. It classifies Docker volumes and Proxmox VM/LXC
disks *before* backup (so restic/vzdump/PBS never see disposable data), and verifies
restores with a Recovery Score. Full spec lives in `docs/`:

```
docs/architecture.md            frozen domain model, execution abstraction, non-goals
docs/classification-model.md    the core IP — tiers, data_nature, rule resolution order
docs/backup-model.md            policy resolution, plan diffing
docs/verification-model.md      Recovery Score formula
docs/roadmap.md                 phase-by-phase build order
```

**For codebase questions, the knowledge graph is the first stop** — `graphify query "<question>"`
returns a scoped subgraph instead of a raw grep (see §graphify at the end of this file).
Prefer it over reading files blindly.

**Read the relevant doc before touching code in that area.** If a task seems to require
a design decision not covered in `docs/`, stop and ask rather than inventing one — these
docs are the product's actual IP and inconsistency between code and spec is the main risk
on a solo project like this.

## Working process (master/worker pipeline)

Work is driven from `docs/build-order.md` (an index; per-phase detail lives in
`docs/build-order/<phase>.md`) through a file-based master/worker protocol that
lives **outside this repo** in `~/opencode`. Read `~/opencode/README.md` — it is the source
of truth for the protocol, state machine, and escalation rules. `.ai/rules/index.md` maps
the rule files whose globs cover the paths in scope; read those before editing anything.

- **Plan.** Pick the next item. Run `~/opencode/bin/next-task.sh` (or `orch_next`) for the
  READY atomic tasks — do **not** explore by hand (no `cat tasks.json`, no `grep` over
  `~/opencode`, no `sed` ranges over build-order). If an item is bigger than one session,
  decompose it into atomic taskwarrior tasks using the **`taskwarrior-atomic`** skill
  (`project:stratum.<phase>`, `+atomic` + exactly one of `+mechanical`/`+judgment` +
  `+gf<NN>` umbrella [+ `+gf<NN><x>`]); read only the current `docs/build-order/<phase>.md`.
  **Never** hand a worker a "go implement §X"-shaped task. Record each task's uuid in the
  worker's `prompt.md` as a `task_uuid:` header line and a `str: str-<n>` annotation.
- **Execute.** Launch a headless worker with `~/opencode/bin/launch-worker.sh <task-id>`.
  It returns immediately; the supervised `run-worker.sh` owns the run and sends one Telegram
  message per terminal state (REPORTED / STUCK / CRASHED / BLOCKED). Check on it with
  `orch_status` (never poll-sleep in a loop) — there is no `watch-task.sh`. Workers read only
  `~/opencode/tasks/<id>/prompt.md` (plus `gaps.md` on a revision round), write `report.md`,
  and **never commit until `gaps.md` explicitly says to**.
- **Close.** Review `report.md` + the diff, run the gates below, and record the commit in
  `~/opencode/tasks.json`. When the atomic task's stated "done when" is met, close it with
  `task <uuid> done` (uuid from the prompt's `task_uuid:` line) — leaving it pending blocks
  its dependents. Tick the phase's umbrella item in `docs/build-order/<phase>.md` **only
  when all its atomic tasks are done** (taskwarrior is execution truth; `next-task.sh`
  flags it) — no per-item checkbox churn, and completed phases stay frozen. Prefer sending
  corrections through `gaps.md`; if you edit `report.md` directly, leave an explicit inline
  marker so the worker's substance stays traceable. Commit only with the user's explicit
  go; never push.
- **Master takeover** is allowed only when the scope collapses to a trivial diff, a worker
  died on a bad spec, or a gate is red from an obvious fixture bug — and `report.md` must
  say so (e.g. str-031). Otherwise keep the worker/master split.

## Stack

PHP 8.5 / Laravel 13 / Livewire 4 / Tailwind / PostgreSQL / Redis / Horizon / Pest /
Larastan / Pint. No frontend framework beyond Livewire + Tailwind — don't introduce Vue,
React, Inertia, or a JS build step unless explicitly asked.

## Non-negotiable architectural rules

These come directly from `docs/architecture.md` and `docs/classification-model.md`.
Violating them isn't a style issue — it breaks the domain model.

1. **All host interaction goes through `ServerExecutor`.** Never shell out to SSH
   directly from a controller, job, or service. Every discovery/classification/backup/
   restore/verification code path calls `ServerExecutor::execute()`. `SshServerExecutor`
   is the only v1 implementation — do not scaffold an agent-based executor speculatively.

2. **Parse on the Laravel side, never on the remote host.** Remote commands return raw
   plain-text POSIX/coreutils output (or `--format '{{json .}}'` for Docker). Never write
   or ship a script that requires `jq`, Python, or Go on the target host — availability
   isn't guaranteed there.

3. **Never SSH as root by default.** Connections use a dedicated non-root user with
   `docker` group membership. Any command needing elevated privilege (`lsblk`,
   `dmidecode` variants) goes through a narrowly scoped sudoers rule, never a blanket
   root session.

4. **`data_nature` and `tier` are separate fields, never merged.** `data_nature`
   (`PERSISTENT` / `REGENERATABLE` / `DERIVED` / `UNRESOLVED`) answers *what* the data is.
   `tier` (`EXPLICIT` / `CONFIDENT` / `LIKELY` / `UNKNOWN`) answers *how sure* the engine
   is. Don't add a shortcut enum that collapses these, and don't rename either back to a
   shared "UNKNOWN" — that collision was deliberately resolved (see `classification-model.md` §0.1).

5. **A confidence number never changes behavior.** It's a display detail inside a tier.
   Only an actual rule match promotes a tier. Don't write logic that branches on the raw
   confidence percentage instead of the tier enum.

6. **Backup policy is a pure function, not a persisted entity.** `policy` on
   `BackupPlanItem` is computed from `(data_nature, tier)` at plan-build time
   (`backup-model.md` §1). Do not create a standalone `BackupRecommendation` model or
   cache the policy anywhere it could drift from the classification it was derived from.

7. **UNKNOWN paths block plan finalization. REGENERATABLE paths don't.** A scheduled
   backup must never silently start excluding or including data no rule has confirmed.
   Don't "fix" a blocked plan by defaulting UNKNOWN to include or exclude.

8. **Curated classification rules live in `config/classification_rules.php`, in-repo,
   version-controlled.** Never build an external rules repo, YAML schema, or community
   PR pipeline for this — explicitly deferred. User-specific corrections are a *separate*
   model, `UserClassificationCorrection`, not an extension of the curated rule table
   (`classification-model.md` §3.1) — don't merge these two concepts.

9. **Restores are never in-place.** Restore always lands in a fresh location alongside
   the original. Don't write a restore path that overwrites live data, even behind a
   confirmation flag.

10. **Disk Layout Advisor output is a reviewable script, never an auto-executed action.**
    Don't wire up live Proxmox API execution — v1 scope is generate + document only.

## Things explicitly out of scope — don't build these unprompted

From `roadmap.md` "Deliberately deferred":

- A Go agent (`AgentServerExecutor`) — SSH only until latency is a *proven* bottleneck
- Community/crowdsourced classification rules
- Teams / RBAC / SSO
- Kubernetes support
- Live Proxmox API integration for disk creation/migration
- A managed/hosted control plane

If a task seems to require one of these, flag it instead of implementing it.

## Laravel/Livewire conventions

- **Livewire 4 syntax only** (`#[Computed]`, `wire:model.live`, etc.) — not Livewire 2 patterns.
- **Form Requests for validation**, not inline `$request->validate()` in controllers, for
  anything beyond a trivial single-field check.
- **Enums for `data_nature`, `tier`, `policy`, `status` fields** — native PHP 8.1+ backed
  enums, not string constants or magic strings.
- **Services over fat models.** Classification, backup planning, and verification logic
  belong in dedicated service classes (`ClassificationEngine`, `BackupPolicyResolver`,
  `RecoveryScoreCalculator`, etc.), not piled into Eloquent model methods.
- **Jobs go through Horizon queues**, not `dispatchSync` outside of tests — backup,
  discovery, and verification runs are inherently long-running.
- **Factories + seeders for every model** added to the domain, so classification/backup
  scenarios are testable without a live SSH connection.

## Testing & quality gates

Run before considering any task done. In a worker/master session run them via the detached
runner (`~/opencode/bin/gates.sh <task-id>`, results in `rounds/<n>/gates.json`) — the full
`pest` suite is ~156s and a single bash call is capped at 120s:

```bash
./vendor/bin/pint              # code style — fix, don't just report
php -d memory_limit=1G ./vendor/bin/phpstan analyse   # Larastan — must pass; default 128M crashes
./vendor/bin/pest              # tests — new logic needs new tests, not just green CI
```

- **Classification and policy-resolution logic needs unit tests with concrete fixtures**
  (e.g. "Jellyfin `/cache/transcodes` path → `DERIVED` + `CONFIDENT` → `EXCLUDE`"), not
  just happy-path integration tests. The tier/data_nature matrix in
  `classification-model.md` and `backup-model.md` should be directly testable table-by-table.
- **Recovery Score math needs a test for each component and each modifier** (staleness
  cap, unknown-data penalty) independently, plus the two worked examples in
  `verification-model.md` §5 as regression tests.
- Don't mock `ServerExecutor` responses with made-up output — base fixtures on real
  `docker inspect` / `lsblk` / `findmnt` output shapes.

## Commit / PR hygiene

- Small, single-concern commits. This is a solo project but history is how design
  decisions get traced back later.
- If a change touches something documented in `docs/`, update the doc in the same PR —
  don't let code and spec drift.
- Flag (don't silently resolve) any place where implementation reveals the domain model
  in `docs/architecture.md` needs to change. That file is described as "frozen for Phase 0"
  for a reason — changes there should be deliberate, not incidental.

<laravel-boost-guidelines>
=== foundation rules ===

# Laravel Boost Guidelines

The Laravel Boost guidelines are specifically curated by Laravel maintainers for this application. These guidelines should be followed closely to ensure the best experience when building Laravel applications.

## Foundational Context

This application is a Laravel application running on PHP 8.5. You are an expert with the Laravel ecosystem. Always use the APIs that match the installed major version of each package — do not assume a version.

Before relying on a package's API, confirm its installed version:
- PHP packages: run `composer show --direct` to list direct dependencies with versions, or `composer show <vendor/package>` for a single package.
- JS packages: check `package.json` for the installed versions.

## Skills Activation

This project has domain-specific skills available in `**/skills/**`. You MUST activate the relevant skill whenever you work in that domain—don't wait until you're stuck.

## Conventions

- You must follow all existing code conventions used in this application. When creating or editing a file, check sibling files for the correct structure, approach, and naming.
- Use descriptive names for variables and methods. For example, `isRegisteredForDiscounts`, not `discount()`.
- Check for existing components to reuse before writing a new one.

## Verification Scripts

- Do not create verification scripts or tinker when tests cover that functionality and prove they work. Unit and feature tests are more important.

## Application Structure & Architecture

- Stick to existing directory structure; don't create new base folders without approval.
- Do not change the application's dependencies without approval.

## Frontend Bundling

- If the user doesn't see a frontend change reflected in the UI, it could mean they need to run `npm run build`, `npm run dev`, or `composer run dev`. Ask them.

## Documentation Files

- You must only create documentation files if explicitly requested by the user.

## Replies

- Be concise in your explanations - focus on what's important rather than explaining obvious details.

=== boost rules ===

# Laravel Boost

## Tools

- Laravel Boost is an MCP server with tools designed specifically for this application. Prefer Boost tools over manual alternatives like shell commands or file reads.
- Use `database-query` to run read-only queries against the database instead of writing raw SQL in tinker.
- Use `database-schema` to inspect table structure before writing migrations or models.
- Use `get-absolute-url` to resolve the correct scheme, domain, and port for project URLs. Always use this before sharing a URL with the user.
- Use `browser-logs` to read browser logs, errors, and exceptions. Only recent logs are useful, ignore old entries.

## Searching Documentation (IMPORTANT)

- Use `search-docs` before changes that depend on Laravel ecosystem APIs, behavior, configuration, or version-specific syntax. Skip it for copy-only edits and other changes where package documentation is irrelevant. Reuse sufficient results already in context instead of searching again.
- Pass a `packages` array to scope results when you know which packages are relevant.
- Use multiple broad, topic-based queries: `['rate limiting', 'routing rate limiting', 'routing']`. Expect the most relevant results first.
- Do not add package names to queries because package info is already shared. Use `test resource table`, not `filament 4 test resource table`.

### Search Syntax

1. Use words for auto-stemmed AND logic: `rate limit` matches both "rate" AND "limit".
2. Use `"quoted phrases"` for exact position matching: `"infinite scroll"` requires adjacent words in order.
3. Combine words and phrases for mixed queries: `middleware "rate limit"`.
4. Use multiple queries for OR logic: `queries=["authentication", "middleware"]`.

## Project Rules

- This project contains committed, area-grouped rules in `.ai/rules` when that directory exists (settled decisions, non-obvious traps, standing constraints). Framework and package guidelines that only apply to specific paths (testing, frontend, components) also live there, under `.ai/rules/boost` — this is not just recorded decisions, it is load-bearing guidance you have not seen inline. Before you enter plan mode or create/edit any file, you MUST first: open @.ai/rules/index.md (it maps file globs to rule files), read every rule file whose globs cover the path(s) in scope, and run `grep -rin 'keyword' .ai/rules` to catch what a path match alone misses. Do not write code until you have read and are following every matching rule. If `.ai/rules` does not exist, continue without it.
- Record durable rules with `record-rule` so the next agent or teammate inherits them instead of working them out again. Pass a `glob` (e.g. `app/Http/Controllers/**`), a short `title`, and a few-line `note`. Always use `record-rule`, never your native memory or notes tool — native memory is personal and session-scoped; only `.ai/rules` is shared with the team and persists in the repo.

## Artisan

- Run Artisan commands directly via the command line (e.g., `php artisan route:list`). Use `php artisan list` to discover available commands and `php artisan [command] --help` to check parameters.
- Inspect routes with `php artisan route:list`. Filter with: `--method=GET`, `--name=users`, `--path=api`, `--except-vendor`, `--only-vendor`.
- Read configuration values using dot notation: `php artisan config:show app.name`, `php artisan config:show database.default`. Or read config files directly from the `config/` directory.

## Tinker

- Execute PHP in app context for debugging and testing code. Do not create models without user approval, prefer tests with factories instead. Prefer existing Artisan commands over custom tinker code.
- Always use single quotes to prevent shell expansion: `php artisan tinker --execute 'Your::code();'`
  - Double quotes for PHP strings inside: `php artisan tinker --execute 'User::where("active", true)->count();'`

=== php rules ===

# PHP

- Always use curly braces for control structures, even for single-line bodies.
- Use PHP 8 constructor property promotion: `public function __construct(public GitHub $github) { }`. Do not leave empty zero-parameter `__construct()` methods unless the constructor is private.
- Use explicit return type declarations and type hints for all method parameters: `function isAccessible(User $user, ?string $path = null): bool`
- Follow existing application Enum naming conventions.
- Prefer PHPDoc blocks over inline comments. Only add inline comments for exceptionally complex logic.
- Use array shape type definitions in PHPDoc blocks.

=== deployments rules ===

# Deployment

- Laravel can be deployed using [Laravel Cloud](https://cloud.laravel.com/), which is the fastest way to deploy and scale production Laravel applications.

=== tests rules ===

# Test Enforcement

- Test every code change by adding or updating a test.
- Run the affected tests and ensure they pass.
- Test the changed behavior and its important failure modes, but do not add tests beyond them.
- Read the `testing-best-practices` skill before writing tests.

=== laravel/core rules ===

# Do Things the Laravel Way

- Use `php artisan make:` commands to create new files (i.e. migrations, controllers, models, etc.). You can list available Artisan commands using `php artisan list` and check their parameters with `php artisan [command] --help`.
- If you're creating a generic PHP class, use `php artisan make:class`.
- Pass `--no-interaction` to all Artisan commands to ensure they work without user input. You should also pass the correct `--options` to ensure correct behavior.

### Model Creation

- When creating new models, create useful factories and seeders for them too. Ask the user if they need any other things, using `php artisan make:model --help` to check the available options.

## APIs & Eloquent Resources

- For APIs, default to using Eloquent API Resources and API versioning unless existing API routes do not, then you should follow existing application convention.

## URL Generation

- When generating links to other pages, prefer named routes and the `route()` function.

## Testing

- When creating models for tests, use the factories for the models. Check if the factory has custom states that can be used before manually setting up the model.
- Faker: Use methods such as `$this->faker->word()` or `fake()->randomDigit()`. Follow existing conventions whether to use `$this->faker` or `fake()`.
- When creating tests, make use of `php artisan make:test [options] {name}` to create a feature test, and pass `--unit` to create a unit test. Most tests should be feature tests.

## Vite Error

- If you receive an "Illuminate\Foundation\ViteException: Unable to locate file in Vite manifest" error, you can run `npm run build` or ask the user to run `npm run dev` or `composer run dev`.

=== livewire/core rules ===

# Livewire

- Livewire allows you to build dynamic, reactive interfaces in PHP without writing JavaScript.
- You can use Alpine.js for client-side interactions instead of JavaScript frameworks.
- Keep state server-side so the UI reflects it. Validate and authorize in actions as you would in HTTP requests.

=== pint/core rules ===

# Laravel Pint Code Formatter

- If you have modified any PHP files, you must run `vendor/bin/pint --dirty --format agent` before finalizing changes to ensure your code matches the project's expected style.
- Do not run `vendor/bin/pint --test --format agent`, simply run `vendor/bin/pint --format agent` to fix any formatting issues.

=== pest/core rules ===

# Pest

- This project uses Pest. Create tests with `php artisan make:test --pest {name}`.
- Do not include the test suite directory in `{name}`. Use `SomeFeatureTest`, not `Feature/SomeFeatureTest`.
- Read the `testing-best-practices` skill for guidance on coverage, naming, structure, dependency isolation, and review.
- Do not delete tests or test files without approval. They are part of the application.

## Running Tests

- Run the narrowest set of tests that covers the change. Pass a file path or `--filter=testName` to `php artisan test --compact`.
- Rerun a test after each change to it.
- Run `vendor/bin/pest` to call the test runner directly. It accepts the same file path and `--filter=testName` arguments.
- After the feature tests pass, ask the user to run the complete suite with `php artisan test --compact`.

</laravel-boost-guidelines>

## Agent skills

### Issue tracker

Gitea issues at `https://git.l` (repo `mdahamshi/stratum`), via REST API token or `tea` CLI; new tickets fall back to `.scratch/` while the git.l API returns 503. See `docs/agents/issue-tracker.md`.

### Triage labels

Default five canonical `mattpocock/skills` labels, names unchanged. See `docs/agents/triage-labels.md`.

### Domain docs

Single-context; `CONTEXT.md` + `docs/adr/` created lazily. Stratum's frozen spec lives in `docs/` (architecture, classification-model, backup-model, verification-model); read the relevant one before touching code. See `docs/agents/domain.md`.

## graphify

This project has a knowledge graph at graphify-out/ with god nodes, community structure, and cross-file relationships.

When the user types `/graphify`, use the installed graphify skill or instructions before doing anything else.

Rules:
- For codebase questions, first run `graphify query "<question>"` when graphify-out/graph.json exists. Use `graphify path "<A>" "<B>"` for relationships and `graphify explain "<concept>"` for focused concepts. These return a scoped subgraph, usually much smaller than GRAPH_REPORT.md or raw grep output.
- Dirty graphify-out/ files are expected after hooks or incremental updates; dirty graph files are not a reason to skip graphify. Only skip graphify if the task is about stale or incorrect graph output, or the user explicitly says not to use it.
- If graphify-out/wiki/index.md exists, use it for broad navigation instead of raw source browsing.
- Read graphify-out/GRAPH_REPORT.md only for broad architecture review or when query/path/explain do not surface enough context.
- After modifying code, run `graphify update .` to keep the graph current (AST-only, no API cost).
- **Committed vs. ignored.** Cache keys can embed absolute paths or local machine state, so
  they are non-portable and only bloat the repo:
  - **Commit** — `graph.json`, `GRAPH_REPORT.md`, `graph.html`, `.graphify_labels.json`: the
    shared source of truth other contributors and CI read without regenerating LLM output.
  - **Ignore** (`.gitignore`d) — `graphify-out/cache/` (content-hash AST + semantic caches),
    `manifest.json` (incremental-detection cache), `cost.json` (local cost logs),
    `.graphify_python` / `.graphify_root` (machine paths), `.graphify_labels.json.sig`,
    `.graphify_chunklist_*.json`, and date-stamped backup dirs.
- The regenerated committed artifacts ship in their **own `chore(graphify)` commit** —
  never mixed into a code change, so code diffs stay reviewable.
