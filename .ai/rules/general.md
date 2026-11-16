---
paths:
  - '**'
  - .env.example
  - AGENTS.md
  - '.foreman/**'
---

# General

## Quality-gate binaries: all three gates via herd-lite php (single-machine setup)
This is the consolidated dev machine (as of 2026-09-07); there is one canonical gate invocation for every gate. `/home/mohammad/.config/herd-lite/bin/php` (8.5.0 musl) is the ONLY binary used — it ships pdo_sqlite + pdo_pgsql + mbstring, runs pest (verified 388 passed / 1187 assertions on the current tree), pint, and phpstan (with -d memory_limit=1G to beat php.ini's 128M). `/usr/bin/php` (8.5.4) LACKS pdo_sqlite and mbstring — do NOT use it for anything test/pint related. Working commands:
- pest: `/home/mohammad/.config/herd-lite/bin/php ./vendor/bin/pest --compact`
- pint: `/home/mohammad/.config/herd-lite/bin/php ./vendor/bin/pint --format agent`
- phpstan: `/home/mohammad/.config/herd-lite/bin/php -d memory_limit=1G ./vendor/bin/phpstan analyse`
Verify public/build exists before pest. The OLD note (pest via /usr/bin/php, herd-lite SIGILLs on every pest run) described the previous dev machine — superseded by the consolidation.

## Redis + Horizon are required for job dispatch in dev

## Testing & quality gates (detail)
Run before marking a task done; the three gates (pint, phpstan, pest) run on every task. Machine-specific gate-binary rules and the domain-testing requirements live in `.ai/rules/general.md`; per-path code conventions (Livewire, Form Requests, enums, services, queues, factories) live in `.ai/rules/laravel.md`, loaded by glob.
- `pint` (fix, don't just report) via `/home/mohammad/.config/herd-lite/bin/php ./vendor/bin/pint --format agent`
- `blade` (fix, then check): `npx blade-formatter --write` on changed Blade templates, then `npx blade-formatter --check-formatted resources/views/` exits 0 — run before marking a task done; the standing checker gate backstops this.
- `phpstan -d memory_limit=1G` (must pass; default 128M crashes)
- `pest` (new logic needs new tests, not just green CI)
- A `--filter`ed pest subset requires explicit timeout when running directly; subsets can exceed the bash cap.
- Never redirect command output to a bare `/tmp/*` path — `/tmp/opencode/**` is the approved scratch; any other `/tmp` path is auto-rejected.
- Classification and policy-resolution logic needs unit tests with concrete fixtures (e.g. "Jellyfin /cache/transcodes -> DERIVED + CONFIDENT -> EXCLUDE"), not just happy-path integration tests; the tier/data_nature matrix in classification-model.md and backup-model.md should be testable table-by-table.
- Recovery Score math needs a test for each component and each modifier (staleness cap, unknown-data penalty) independently, plus the two worked examples in verification-model.md section 5 as regression tests.
- Don't mock ServerExecutor responses with made-up output — base fixtures on real `docker inspect` / `lsblk` / `findmnt` output shapes.

## UI assertions target behavior, not styling
- A page/feature test asserts an app-owned hook (`data-test`), visible text, or an ARIA role/value — never a Tailwind utility string (`animate-spin text-zinc-400`, `bg-amber-400/25`). Three sanctioned exceptions:
  - **Color-mapping pins.** When the behavior under test is an enum's `badgeColor()` mapping (the mapping table in `docs/ui-foundations.md` §"Status/enum color conventions" is the contract), the test may assert the mapped Tailwind color classes, ideally scoped to the app-owned `data-test` hook that owns the badge. The ban still applies to layout/structure/spinner assertions.
  - **Group-row pattern pins.** The documented group-row pattern in `docs/ui-foundations.md` §"Table group-row pattern" makes its classes (`bg-zinc-50`) the pattern's contract, so a test may assert them on the `data-test="*-heading"` row.
  - **Mono-register typography pins.** The mono register documented in `docs/ui-foundations.md` (§"Domain-specific components worth building once" — the classification provenance register sentence landed with task-964, extended to enum labels by task-1004 — and §"Repositories tab (Backup Destinations page)" — the system-mono-for-technical-values brand token) is the design source; tests may pin mono-register classes where the design calls for it. The ban still applies to layout/structure/spinner assertions outside the registered mono usage.
- A page test never asserts a vendor marker (`data-flux-*`). A component-contract test (the component is the test's subject) may assert the markup the component promises its consumers; prefer an app-owned `data-test` hook when adding one.
- Removal test: if deleting the asserted markup leaves every gate green and no other test red, the assertion was a change-detector — delete it. Otherwise keep it and rewrite it to a hook/text/ARIA assertion.

## A Pest group excluded from the default suite has ZERO gate coverage
Groups like `e2e-live` are excluded in `phpunit.xml`, so the default suite never runs them —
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
The Pest suite runs on Postgres (phpunit.xml sets DB_CONNECTION=pgsql, DB_HOST=127.0.0.1, DB_PORT=5432, DB_DATABASE=laravel; bin/ci/test-postgres.sh boots a throwaway postgres:16-alpine container), so **testing never requires touching the dev database** — do not run `migrate:fresh`, `db:wipe`, `db:drop`, or `--force` variants against the DB your `.env` points at. A worker did exactly this (2026-10-03) and wiped the user's account plus all seeded dev state. If a task genuinely needs the dev DB migrated (e.g. a new migration smoke-tested against Postgres), say so in the report and stop — propose it, never execute it unasked; or use an explicitly temporary database (a throwaway DB_* override), never the configured one.

## Commit / PR hygiene
- Small, single-concern commits. This is a solo project but history is how design decisions
  get traced back later.
- If a change touches something documented in `docs/`, update the doc in the same PR — don't
  let code and spec drift.
- Flag (don't silently resolve) any place where implementation reveals the domain model in
  `docs/architecture.md` needs to change. That file is described as "frozen for Phase 0" for a
  reason — changes there should be deliberate, not incidental.

## Run pest/phpstan with `php -d memory_limit=1G`
The full suite and even some single page tests exceed the PHP CLI's 128M default — a crash at ~128M in a hand-run pest is a memory artifact of YOUR invocation, not the code. Any direct targeted run is `timeout 100 php -d memory_limit=1G ./vendor/bin/pest --filter='<name-or-list>'` (str-090 burned a debugging detour on a phantom 128M crash that was really the suite doing legit work).

## pest `--filter` is a SINGLE regex — combine test names with alternation
`--filter` accepts one PCRE pattern, not a comma list: use `--filter='^(first test|second test)$'`. Patterns are anchored (`^...$`) so a name never substring-matches a sibling (str-105: a parent/child path pair matched vacuously unanchored).

Pest prefixes the filtered name with `P\Tests\...::__pest_evaluable_`, so a `^literal name$` anchor can match nothing in this version (task-651, 2026-11-05). For a single test, use a unique unanchored phrase, or include the full prefixed name; keep the one-regex rule.

## Path assertions: `toContain` on a path prefix is vacuous — anchor positionally
A substring assertion like `->toContain('/srv/data')` can never fail against nested paths (`/srv/data/db` contains `/srv/data`), so the test passes even when the code under test is wrong. Anchor the whole value instead: `->toEndWith('/srv/data')` / `->toStartWith(...)` / full equality (str-106 r4: a nested-path guard test had `toContain('/srv/data')` assertions that were vacuous — every failure mode passed). When a test asserts a failure condition, demonstrate the red state (deliberately break the asserted condition, watch the assertion fail, revert) before trusting it.

## Database-abstract test convention
The default test suite runs on Postgres (ADR 0003). FK-violation expectations and NULLS ordering are now directly observable — assert live behavior, not schema text.

1. **FK assertions assert live violation expectations** — Foreign key RESTRICT behavior is provable on Postgres. Create the parent/child rows and assert the expected exception or constraint violation when the FK is breached.

2. **NULLS FIRST/LAST assertions assert observable ordering** — For nullable timestamp columns (like `started_at`/`completed_at`), the `orderByRaw('col desc nulls last')` clause is directly testable: insert rows with NULL and non-NULL values and assert the correct row wins. The SQL-text assertion pattern is retained only for the SQLite probe connection used by `EnumCheckConstraintsTest` and `SchemaHygieneTest`.

Precedent tests demonstrating the Postgres-observable pattern:
- `tests/Feature/PlanLatestBackupOrderingTest.php` (GF-28a) — live ordering assertion + SQL-text assertion for the SQLite probe
- `tests/Feature/Verification/RecoveryScoreNullsLastOrderingTest.php` (GF-28b) — live ordering assertion + SQL-text assertion for the SQLite probe

## Foreman worktrees freeze at first-run base — merge main into the task worktree before retry
Foreman worker worktrees are created at the FIRST run's commit and reused by every retry. Commits made on main after that (config fixes, dependency updates) do not reach a retrying worker. To deliver them: `git merge main --no-edit` inside the task worktree before `foreman retry`. Also: a `.env` read attempt kills worker sessions on opencode's built-in ask-rejection unless opencode.json carries `experimental.continue_loop_on_deny: true` plus explicit `permission.read` deny rules for `.env` (landed 2026-10-10 in the foreman/opencode config). Gate names referenced in task specs must exist in `.foreman/gates.json` before dispatch — pre-seed or fold a dispatch note into the task objective.

## Fast test runs

- herd-lite PHP binary: `/home/mohammad/.config/herd-lite/bin/php` (8.5.0 musl) — the only binary with pdo_sqlite + pdo_pgsql + mbstring.
- Runner: `bin/ci/test-postgres.sh` (exports the 5433 gate DB vars; keep-warm container reused across runs, `POSTGRES_GATE_EPHEMERAL=1` opt-in for a throwaway).
- Serial: `bin/ci/test-postgres.sh --compact` 257.9 s (task-364 proof). Parallel/8: `bin/ci/test-postgres.sh --parallel --processes=8 --compact` 140.5 s (task-364). Parallel/8 after DUMPS outlier fix: `bin/ci/test-postgres.sh --parallel --processes=8 --compact` 36.9 s (task-365 accept).
- phpunit.xml pins: 1 ms poll intervals, BCRYPT_ROUNDS=4 (made effective by config/hashing.php), array cache/session/mail, sync queue.
- Guard test: `tests/Unit/Environment/TestingEnvironmentGuardTest.php`.
- Rejected (recorded non-change): Postgres schema dump. Measured 1.192 s without vs 1.220 s with; pg_dump reverses FK creation order and breaks two ProfileUpdateTest account-deletion tests.
- DUMPS outlier: `tests/Feature/Deploy/MigrationDeployerTest.php`'s readiness-timeout test was cut from 120 s to about 1 s by pinning `deploy.db_ready_timeout_seconds` and `deploy.db_poll_interval_ms` to 1 in the test helper.
