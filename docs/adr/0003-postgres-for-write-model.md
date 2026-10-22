# ADR 0003: PostgreSQL for write model

## Context

Phase 15a required moving the development, test, and production default database from SQLite (`:memory:`) to PostgreSQL. This was necessary because the application's write model — including backup classification, retention policies, and recovery scoring — requires reliable database behavior that SQLite's in-memory implementation cannot guarantee. The transition affects `config/database.php` default connection, `.env.example` database variables, `phpunit.xml` configuration, and the `bin/ci/test-postgres.sh` CI gate.

## Decision

Move the default database connection from SQLite to PostgreSQL across all configuration layers:

1. **`config/database.php`**: Changed the default connection from `sqlite` to `pgsql`, so all implicit database operations use PostgreSQL unless a specific connection is overridden. The `sqlite` connection entry itself was removed from `connections`, leaving `mysql`, `mariadb`, `pgsql` and `sqlsrv` — a grep for `sqlite` in the cutover files (`phpunit.xml`, `.env.example`, `config/database.php`, `composer.json`) comes back empty, which is what "full cutover" means here.

2. **`.env.example`**: Updated `DB_CONNECTION` from `sqlite` to `pgsql` with the full variable shape (`DB_HOST`, `DB_PORT`, `DB_DATABASE`, `DB_USERNAME`, `DB_PASSWORD`) so developers and deployment manifests have clear expectations.

3. **`phpunit.xml`**: Replaced `DB_DATABASE: :memory:` with PostgreSQL connection parameters (`DB_HOST=127.0.0.1`, `DB_PORT=5432`, `DB_DATABASE=laravel`, `DB_USERNAME=postgres`, `DB_PASSWORD=""`). `QUEUE_CONNECTION` remains `sync` to avoid requiring a running Redis daemon for the default test suite.

4. **`composer.json`**: Removed the `post-create-project-cmd` touch command that created `database/database.sqlite`, since the default database is now PostgreSQL.

5. **`bin/ci/test-postgres.sh`**: New self-contained script that boots a throwaway `postgres:16-alpine` Docker container with a random free host port, waits for `pg_isready`, exports Laravel database environment variables, and forwards all `pest` arguments verbatim while trapping `EXIT` to `docker rm -f` the container and propagating pest's exit code.

6. **`.foreman/gates.json`**: Updated the `pest` gate to route through `bin/ci/test-postgres.sh`, preserving the `{changed_tests}` placeholder so the herd-lite php binary and changed-test filtering flow through the new path. `pint` and `phpstan` keys left untouched.

## Nulls / Case-Sensitivity Implications

The move from SQLite to Postgres has two important behavioral implications that the test suite now asserts for:

### NULLS ordering (`NULLS LAST` / `NULLS FIRST`)

SQLite defaults to `NULLS LAST` for `ORDER BY ... DESC`, while PostgreSQL defaults to `NULLS FIRST` on DESC. The test suite asserts that `latestBackup()` and `RecoveryScoreCalculator` use `orderByRaw('started_at desc nulls last, id desc')` or equivalent to ensure a QUEUED run (with `NULL started_at`) never sorts as "latest" on PostgreSQL. Four test files exercise this:

- `PlanLatestBackupOrderingTest.php` — asserts SQL contains `nulls last`
- `PlanLastRunCalloutTest.php` — asserts correct latest-run failure callout ordering
- `RecoveryScoreNullsLastOrderingTest.php` — asserts `nulls last` for `backupCompletedScore` and `verifiedRestoreScore`
- `RestoreTestRunnerTest.php` — asserts `nulls last` for backup selection

### Case-sensitive `LIKE` / `ILIKE`

SQLite `LIKE` is case-insensitive by default (for ASCII characters), while PostgreSQL `LIKE` is case-sensitive. Plain query-builder `where($column, 'like', $value)` compiles to SQL `LIKE` on every driver — it is **not** rewritten to `ILIKE` on Postgres — so the one pattern in the application, the mount-prefix match in `StorageMeasurementStore::itemGrowthByMount` (`host_path like $mountTarget.'/%'`), changes behaviour across the cutover. That is deliberate and correct: `host_path` is a Linux path, `/mnt/DATA/media` is a different directory from `/mnt/data`, and SQLite's case-insensitive `LIKE` was over-matching. The query keeps `like` (not `ilike`), and `StorageMeasurementStoreTest` pins the Postgres semantics by asserting a differently-cased prefix does not match; the curated classification rules in `config/classification_rules.php` operate on the Laravel side and are backend-agnostic.

## Report

See `.foreman-report.md` for a detailed red-first summary of tests that were added, modified, or observed failing before the PostgreSQL cutover, and which divergence each pinned.

## Consequences

- All new code paths default to PostgreSQL; the `sqlite` connection is no longer defined, so `pgsql` is the only driver dev, test and CI use. The enum-constraint and schema-hygiene helpers' SQLite branches were retired in task-205 (user-ratified 2026-10-22): no probe replays migrations on SQLite; `SqliteTableRebuild` and its watchdog test were deleted.
- The CI gate now requires Docker (postgres:16-alpine) to run the pest suite.
- Test infrastructure must assert `nulls last` ordering and avoid unconditional reliance on SQLite-specific `LIKE` behavior.
- The `database/database.sqlite` file is no longer created by `composer create-project`.