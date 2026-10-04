---
paths:
  - '**'
  - .env.example
  - AGENTS.md
---

# General

## Quality-gate binaries: all three gates via herd-lite php (single-machine setup)
This is the consolidated dev machine (as of 2026-09-07); there is one canonical gate invocation for every gate. `/home/mohammad/.config/herd-lite/bin/php` (8.5.0 musl) is the ONLY binary used — it ships pdo_sqlite + pdo_pgsql + mbstring, runs pest (verified 388 passed / 1187 assertions on the current tree), pint, and phpstan (with -d memory_limit=1G to beat php.ini's 128M). `/usr/bin/php` (8.5.4) LACKS pdo_sqlite and mbstring — do NOT use it for anything test/pint related. Working commands:
- pest: `/home/mohammad/.config/herd-lite/bin/php ./vendor/bin/pest --compact`
- pint: `/home/mohammad/.config/herd-lite/bin/php ./vendor/bin/pint --format agent`
- phpstan: `/home/mohammad/.config/herd-lite/bin/php -d memory_limit=1G ./vendor/bin/phpstan analyse`
Verify public/build exists before pest. The OLD note (pest via /usr/bin/php, herd-lite SIGILLs on every pest run) described the previous dev machine — superseded by the consolidation.

## Shared ~/opencode orchestration: master/worker file-based protocol
This repo works via a two-role file-based flow in ~/opencode (outside the repo): a master session writes tasks/<id>/prompt.md, launches a headless worker via bin/launch-worker.sh (opencode run --dir REPO --file prompt.md, continued by session id stored in continuing.md), the worker writes report.md+continuing.md and sets status, the master reviews into gaps.md and calls launch-worker.sh <task-id> --continue. Read ~/opencode/README.md for the full protocol, state machine, and escalation rules. The .ai/rules/general.md binary note now describes THIS consolidated machine (all three gates via herd-lite php) — do not revert it to the old /usr/bin/php pest split.

## Redis + Horizon are required for job dispatch in dev
QUEUE_CONNECTION=redis with no reachable Redis throws RedisException "Connection refused" 500 on the first job dispatch (ServerDiscoveryJob, RunBackupPlanJob). Dev setup: `docker run -d --name stratum-redis -p 6379:6379 redis:alpine` plus a `php artisan horizon` terminal; scans stay CONNECTING until the worker runs. Never set QUEUE_CONNECTION=sync outside tests — the whole point is that workers do the 8+ SSH round trips, not the request cycle.

## Working process: build-order → taskwarrior → worker → tick-in-same-commit
Work is driven from docs/build-order/ (index docs/build-order.md + per-phase docs/build-order/<phase>.md) via the ~/opencode master/worker protocol (source of truth: ~/opencode/README.md; entry point: AGENTS.md "Working process"). (1) Plan: run ~/opencode/bin/next-task.sh (orch_next) for the READY atomic tasks — never explore by hand (no ls/cat tasks.json/grep ~/opencode/sed ranges over build-order). If a build-order item is bigger than one session, decompose via the taskwarrior-atomic skill (project:stratum.<phase>, +atomic plus exactly one of +mechanical/+judgment, plus +gf<NN> umbrella [+ +gf<NN><x>]) — read only the current docs/build-order/<phase>.md; never hand a worker a "go implement §X" task; record each task's uuid as a `task_uuid:` line in the worker's prompt.md and a `str: str-<n>` annotation so the mapping survives a restart. (2) Execute: launch with ~/opencode/bin/launch-worker.sh <task-id>; the supervised run-worker.sh owns the run and sends one Telegram message per terminal state (REPORTED/STUCK/CRASHED/BLOCKED) — inspect with orch_status, never poll-sleep; workers read only tasks/<id>/prompt.md (+gaps.md) and never commit until gaps.md says to. (3) Close: review report.md + diff, run the three gates (via ~/opencode/bin/gates.sh), then close in one validated step with ~/opencode/bin/close-task.sh (orch_close_task) — it verifies the commit exists, records tasks.json, runs `task <uuid> done`, and flags the umbrella tick — and tick the phase umbrella in docs/build-order/<phase>.md only when all its atomic tasks are done (taskwarrior is execution truth; next-task.sh flags it) — no per-item checkbox churn; commit only on explicit user go, never push. Master takeover only for a trivial diff / worker died on a bad spec / obvious fixture bug, and report.md must say so.

## Worker supervision lives in run-worker.sh; no watch-task.sh; free-only models
The ~/opencode master/worker pipeline is supervised end to end by run-worker.sh (launched detached by launch-worker.sh). launch-worker returns immediately and never polls; watch-task.sh was deleted. run-worker owns the opencode process group, heartbeats, captures the session id into continuing.md, detects stall (default 300s) and wall (2700s), writes STUCK/CRASHED + outcome.json, runs task-preflight.sh on REPORTED, self-heals mechanical gaps up to 2 auto-continues, and sends exactly one Telegram message per terminal state — never add a second poller/notifier. Worker models are resolved free-only from ~/opencode/models.json by the prompt's `model_class:` (judgment|mechanical|docs); CRASHED advances the route, substance gaps do not, exhaustion goes BLOCKED (never paid). Use orch_status, not watch-task.

## Testing & quality gates (detail)
Run before marking a task done; in a worker/master session use the detached runner
`~/opencode/bin/gates.sh <task-id>` (results in `rounds/<n>/gates.json`) — the full `pest`
suite is ~156s and a single bash call is capped at 120s. Gates use the herd-lite php (above):
`pint` (fix, don't just report), `phpstan -d memory_limit=1G` (must pass; default 128M
crashes), `pest` (new logic needs new tests, not just green CI).
- A `--filter`ed pest subset is NOT safe from the 120s bash cap by itself — booting the app
  per feature test plus poll loops can push even a single test class past 120s (str-067
  burned an auto-continue on this). Pass an explicit larger `timeout` (ms) to the bash call
  when running any pest subset directly; only `gates.sh` is exempt (it runs detached).
- Never redirect command output to a bare `/tmp/*` path — opencode's permission config
  allows only `/tmp/opencode/<task>/round-<N>/**` as scratch; any other `/tmp` path is
  auto-rejected, and the rejected follow-up (`cat /tmp/test_output.txt`) kills the whole
  session. Run the command directly and read the tool output, or write any captured output
  into the current round's scratch dir (str-081 lost three rounds to this).
- Classification and policy-resolution logic needs unit tests with concrete fixtures (e.g.
  "Jellyfin /cache/transcodes -> DERIVED + CONFIDENT -> EXCLUDE"), not just happy-path
  integration tests; the tier/data_nature matrix in classification-model.md and
  backup-model.md should be testable table-by-table.
- Recovery Score math needs a test for each component and each modifier (staleness cap,
  unknown-data penalty) independently, plus the two worked examples in verification-model.md
  section 5 as regression tests.
- Don't mock ServerExecutor responses with made-up output — base fixtures on real
  `docker inspect` / `lsblk` / `findmnt` output shapes.

## A Pest group excluded from the default suite has ZERO gate coverage
Groups like `e2e-live` are excluded in `phpunit.xml`, so the gates deck never runs them —
a group that is dead at HEAD (fatal in `beforeAll`, namespace/file-path mismatch) survives
a full close with green gates (str-179 shipped its whole Tier B group non-functional; only
p18c's attempt to run it exposed the fatal). Any task that adds or repairs an excluded
group MUST run the group explicitly (`php -d memory_limit=1G ./vendor/bin/pest
--group=<name>`, within the 120s bash cap — boot probes first, see
`tests/Support/E2E/LiveStack::assertResticReachable()`) and paste its output in the report;
skipped-with-reason is fine, silently-never-run is not. When a live harness substitutes a
docker image for the brief's named one, prefer stores that FAIL LOUD: a mock store that
retries a bad request instead of answering 404 converts a config bug into a multi-hour
hang (str-180, s3mock vs `restic init`).

## Never run destructive DB commands against the configured dev database
The Pest suite runs on `sqlite :memory:` (phpunit.xml sets DB_CONNECTION/DB_DATABASE), so **testing never requires touching the dev database** — do not run `migrate:fresh`, `db:wipe`, `db:drop`, or `--force` variants against the DB your `.env` points at. A worker did exactly this (2026-10-03) and wiped the user's account plus all seeded dev state. If a task genuinely needs the dev DB migrated (e.g. a new migration smoke-tested against Postgres), say so in the report and stop — propose it, never execute it unasked; or use an explicitly temporary database (a throwaway DB_* override), never the configured one.

## Commit / PR hygiene
- Small, single-concern commits. This is a solo project but history is how design decisions
  get traced back later.
- If a change touches something documented in `docs/`, update the doc in the same PR — don't
  let code and spec drift.
- Flag (don't silently resolve) any place where implementation reveals the domain model in
  `docs/architecture.md` needs to change. That file is described as "frozen for Phase 0" for a
  reason — changes there should be deliberate, not incidental.

## Run pest/phpstan through the gates runner, or with `php -d memory_limit=1G`
The full suite and even some single page tests exceed the PHP CLI's 128M default — a crash at ~128M in a hand-run pest is a memory artifact of YOUR invocation, not the code. Full gates are always `~/opencode/bin/gates.sh <task-id>` (it sets the headroom and writes the round's gates.json); any direct targeted run is `timeout 100 php -d memory_limit=1G ./vendor/bin/pest --filter='<name-or-list>'` (str-090 burned a debugging detour on a phantom 128M crash that was really the suite doing legit work).

## pest `--filter` is a SINGLE regex — combine test names with alternation
`--filter` accepts one PCRE pattern, not a comma list: use `--filter='^(first test|second test)$'`. Patterns are anchored (`^...$`) so a name never substring-matches a sibling (str-105: a parent/child path pair matched vacuously unanchored).

## Path assertions: `toContain` on a path prefix is vacuous — anchor positionally
A substring assertion like `->toContain('/srv/data')` can never fail against nested paths (`/srv/data/db` contains `/srv/data`), so the test passes even when the code under test is wrong. Anchor the whole value instead: `->toEndWith('/srv/data')` / `->toStartWith(...)` / full equality (str-106 r4: a nested-path guard test had `toContain('/srv/data')` assertions that were vacuous — every failure mode passed). When a test asserts a failure condition, demonstrate the red state (deliberately break the asserted condition, watch the assertion fail, revert) before trusting it.

## Targeted gates are DEBUG-only evidence — REPORTED needs the full detached run
A scope=target / `--filter` run proves a single test compiles and passes; it is never acceptance evidence. A task REPORTs only on the full detached `bin/gates.sh <task-id>` run (all gates, round's gates.json, `all_passed: true`). Poll the round's `gates.json` — never run the full suite as a foreground command (it exceeds the 120s bash timeout).

## Database-abstract test convention
When testing database-dependent behavior that differs between SQLite (used in CI) and Postgres (production), use falsifiable-on-SQLite patterns:

1. **FK assertions use pre-check + raw-SQL pattern** — Never assert live FK-violation expectations on SQLite. Enabling foreign keys there does not make RESTRICT provable, so such a test asserts nothing real. Instead, pre-check that the constraint exists via `PRAGMA foreign_key_list(table)` or inspect schema via raw SQL, then assert behavior against the schema.

2. **Driver-dependent ordering assertions assert SQL text** — For NULLS FIRST/LAST on DESC or nullable timestamp columns (like `started_at`/`completed_at`), when the ordering behavior is unobservable on SQLite (which defaults to NULLS LAST), assert the generated SQL contains the expected nulls-last clause rather than relying on observable ordering.

Precedent tests demonstrating this convention:
- `tests/Feature/PlanLatestBackupOrderingTest.php` (GF-28a) — SQL-text assertion pattern for latestBackup ordering
- `tests/Feature/Verification/RecoveryScoreNullsLastOrderingTest.php` (GF-28b) — SQL-text assertion pattern for recovery score calculations
