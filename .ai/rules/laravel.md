---
paths:
  - 'app/**'
  - 'config/**'
  - 'database/**'
  - 'resources/**'
  - 'routes/**'
  - 'tests/**'
  - 'tests/**/*.php'
---

# Laravel / Livewire conventions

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
- **Eloquent local scopes need explicit `Builder<TModel>` generics** — a scope's native
  `Builder` param/return trips Larastan's `missingType.generics`; annotate
  `@param Builder<Restore> $query` + `@return Builder<Restore>`, matching the
  `@return BelongsTo<Server, $this>` generics style used on relations (str-066).
- **Enum CHECK constraints are installed/refreshed through
  `App\Support\Database\EnumCheckConstraints`, never hand-copied.** Any migration that adds a
  case to a constrained enum (`DataNature`, `Tier`, `Policy`, `BackupStatus`, `RestoreStatus`,
  `VerificationRunStatus`, `DiskLayoutAdvisoryStatus`, `ServerConnectionStatus`, `BackupTrigger`) calls
  `EnumCheckConstraints::refresh('table')` (or `refresh()` for all nine) in `up()` and
  mirrors it in `down()` — never copy the pgsql/mysql `ADD/DROP CONSTRAINT` statements or
  the SQLite table-rebuild block into the migration. The helper
  covers BOTH driver paths (pgsql/mysql drop+re-add, SQLite rebuild with the pragma and index
  replay); the SQLite branch runs ONLY for the probe connection configured inline by
  `EnumCheckConstraintsTest` and `SchemaHygieneTest` — the default test suite and all
  application code paths use Postgres. On SQLite it must run AFTER any foreign-key flip,
  because a flip rebuilds from a column list and drops table-level CHECK clauses. `refresh()`
  assumes the constraint already exists; `add()`/`drop()` are the first-appearance and removal
  primitives. **`add()` is existence-based and idempotent: it skips constraints that are
  known-present and columns that are missing, so re-running is safe; only a real failure
  (bad expression, permissions) throws.** The shipped harden migration (`2026_09_30_000001`) calls `add()`/`drop()` and
  keeps NO private copy — the helper is the single source of truth, pinned by
  `tests/Feature/Database/EnumCheckConstraintsTest.php`.

## Boolean column naming convention

Boolean columns follow two distinct patterns based on semantics — **do not unify them**:

- **`is_`-prefix** for state flags on things that *could flip back* (transient conditions):
  - `is_stale` (StorageItem) — becomes false when re-discovered
  - `is_active` (UserSshKey) — can be toggled off/on
  - `is_proxmox_guest` (HostFact) — host could be migrated to bare metal
  - `is_tmpfs` (StorageItem) — mount type could change
  - `is_not_backable` (StorageItem) — classification could be corrected

- **Bare adjective** for domain-set membership or enabled flags (intent/declaration):
  - `included` (BackupPlanItem) — membership in the backup set
  - `schedule_enabled` (BackupPlan) — feature toggle
  - `verification_enabled` (BackupPlan) — feature toggle
  - `restore_databases` (Restore) — component selection
  - `restore_persistent` (Restore) — component selection
  - `staleness_capped` (RecoveryScore) — derived property, not a toggle

Future migrations: pick the pattern that matches the semantics, not personal preference.

## Index naming convention

The schema uses three naming regimes — **do not unify them**:

- **`idx_` prefix** for new explicit indexes (regular, unique, composite)
- **`ux_` prefix** for in-flight partial unique indexes (legacy, already in migrations)
- **`chk_` prefix** for CHECK constraints (enum integrity constraints)

Existing auto-named indexes (e.g., `backups_server_id_destination_id_status_index`) are
accepted legacy — do not rename them, as that is pure churn with no behavioral change.

Future migrations: use `idx_` for any new index you add explicitly.

## Unconsulted policies tracking rule

Eleven policies are registered in `AppServiceProvider::boot()` (HostFactPolicy,
ApplicationPolicy, StorageItemPolicy, BackupPlanItemPolicy, BackupPolicy,
RestorePolicy, AlertPolicy, VerificationRunPolicy, RecoveryScorePolicy,
DiskLayoutAdvisoryPolicy, UserClassificationCorrectionPolicy) and exercised only by the
authz probe test — no production route gates on them today; ownership is enforced
transitively or not at all.

**Rule:** Before shipping any route/page that returns one of these models, add the
explicit `authorize()` call for the corresponding policy. The eleven models:

- `HostFact`
- `Application`
- `StorageItem`
- `BackupPlanItem`
- `Backup`
- `Restore`
- `Alert`
- `VerificationRun`
- `RecoveryScore`
- `DiskLayoutAdvisory`
- `UserClassificationCorrection`

Do not delete policies; do not add gates to nonexistent routes.

## Run pest through bin/ci/test-postgres.sh, never direct
Run pest only through bin/ci/test-postgres.sh — it keeps a warm postgres container across runs, `POSTGRES_GATE_EPHEMERAL=1` opt-in for a throwaway, and exports DB_PASSWORD/DB_PORT itself; direct pest runs hit the host's postgres on 127.0.0.1:5432. phpunit.xml's empty DB_PASSWORD default is deliberate (fail-fast against the host DB), never "fix" it.
