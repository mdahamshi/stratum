## 0 — Domain skeleton scaffold

**Phase -1 analysis (2026-09-01) found no domain code exists at all** — this repo is the
stock Laravel Livewire starter kit. The four "gap fixes" aren't verification tasks; they're
part of the very first domain code written, so build them in from the start rather than as
follow-up migrations. Don't skip to Phase 1 — host connection has nothing to attach to yet.

### 0.1 — Resolve version drift first (blocks everything below)

- [x] Livewire: keep v4 (installed 4.4.2) — **decided 2026-09-01**, `AGENTS.md` and
      `architecture.md` updated accordingly. New components use Livewire 4's single-file
      form by default.
- [x] `composer.json` — widen `php` constraint from `^8.3` to match the actual stack
      (`^8.5`) — **done 2026-09-01**
- [x] `composer.json` — fix `name`/`description`, still say `laravel/livewire-starter-kit`
      instead of the actual project name — **done 2026-09-01**
- [x] Decide sqlite (current default) vs. PostgreSQL (spec'd stack) for local dev — set
      `.env`/`config/database.php` accordingly before migrations are written against
      Postgres-specific features, if any are planned — **done 2026-09-01** (kept sqlite
      as dev default; TODO comment added in `config/database.php` noting Postgres is the
      target prod stack)

### 0.2 — Enums

- [x] `DataNature`: `PERSISTENT` / `REGENERATABLE` / `DERIVED` / `UNRESOLVED` — **done
      2026-09-01**
- [x] `Tier`: `EXPLICIT` / `CONFIDENT` / `LIKELY` / `UNKNOWN` — **done 2026-09-01**
- [x] `Policy`: `REQUIRED` / `EXCLUDE` / `REVIEW` / `ASK` — **done 2026-09-01**
- [x] `DiskLayoutAdvisory::status`: `DETECTED` / `SCRIPT_GENERATED` / `USER_CONFIRMED_RUN`
      / `RESTORE_VERIFIED` / `STALE` — **done 2026-09-01** (as `DiskLayoutAdvisoryStatus`)
- [x] `ProxmoxGuestType`: `vm` / `lxc` — **done 2026-09-01**
- [x] Reconcile `config/classification_rules.php` — currently stores `data_nature`/`tier`
      as lowercase strings (`'derived'`, `'confident'`, `'persistent'`) with no enum
      behind them; wire it to reference the new enums once they exist, per
      `classification-model.md` §6 — **done 2026-09-01**

### 0.3 — Migrations & models (12–15 models per `architecture.md`'s frozen list)

- [x] `Server`, `HostFact`, `Application`, `StorageItem` (CORE, minus `User` which
      already exists from the starter kit)
- [x] `ClassificationRule`, `Classification` (INTELLIGENCE)
- [x] `BackupPlan` (with `previous_plan_id`), `BackupPlanItem` (with unique constraint on
      `(plan_id, storage_item_id)`), `BackupDestination`, `Backup` (BACKUP)
- [x] `Restore`, `VerificationRun`, `RecoveryScore` (RECOVERY)
- [x] `DiskLayoutAdvisory` (with `status`, `confirmed_run_at`,
      `last_restore_safety_result_id`) (OPTIMIZATION)
- [x] `UserClassificationCorrection` (per `classification-model.md` §3.1 — not an
      extension of `ClassificationRule`)
- [x] Factories + seeders for every model above, so classification/backup scenarios are
      testable without a live SSH connection (per `AGENTS.md`)

  Design judgment calls recorded while building (all flagged, none silent):
  - `source_classification_resolution_id` on `UserClassificationCorrection` FKs
    `classifications.id` — the model list has no separate "resolution" model, so the
    `Classification` row is the resolution (`classification-model.md` §3.1/§5).
  - Proxmox guest facts (`is_proxmox_guest`, `proxmox_guest_type`) live on `host_facts`,
    not `servers` (matches the "same fact table as OS/kernel" framing).
  - `Server` has no `user_id`: no doc scopes servers per user; the only User link added is
    `userClassificationCorrections()`.
  - `verification_runs.kind` is a plain string (`integrity` / `restore_test` /
    `restore_safety`); per-run `RTO` stays a column, RPO derivation is out of scope.
  - `StorageItem` ↔ `Application` linkage deferred (no pivot in the frozen list; connected
    via `mounted_by` string for now).
  - Toolchain fix: `phpstan.neon` sets `resultCacheSkipIfOlderThanDays: 0` — PHPStan 2.2's
    `ResultCacheManager::restore()` resolves exported-node PHPDocs before Larastan's
    bootstrap defines `LARAVEL_VERSION`, crashing cold-cache runs. Unfixable upstream
    through phpstan 2.2.12 / larastan 3.10.0 (latest); the flag short-circuits the cache.

  **Patched 2026-09-02** (four review items, after the 0.3 build):
  - `UserClassificationCorrection` gained a denormalized `original_tier` (Tier enum cast),
    so the engine-assigned tier survives later classification runs overwriting the
    prompt; `source_classification_resolution_id` kept as a pointer to the prompting
    Classification (`classification-model.md` §5).
  - `Server` gained a required `user_id` FK (cascadeOnDelete) + `belongsTo(User)`;
    `User::servers()` added — multi-tenancy scoping was the missing link, not a
    deliberate spec choice (no auth in scope then).
  - `verification_runs.kind` is now an app-level `VerificationRunKind` enum
    (`INTEGRITY` / `RESTORE_TEST` / `RESTORE_SAFETY`, `verification-model.md` §1/§3);
    column stays a plain string, cast in the model — no native DB enum.
  - `StorageItem.mounted_by` (string) replaced with nullable `application_id` FK +
    `belongsTo(Application)`; `Application::storageItems()` added. One StorageItem is
    mounted by one Application at a time, so an FK beats the string; a pivot was
    considered and rejected (no multi-mount case in the frozen model).

### 0.4 — Execution & policy scaffolds

- [x] `ServerExecutor` interface + `CommandResult` value object, per `architecture.md` —
      **done 2026-09-02** (`app/Contracts/ServerExecutor.php`,
      `app/Contracts/CommandResult.php`)
- [x] `SshServerExecutor` stub (throws "not implemented" — Phase 1 fills this in; the
      contract exists and is the only path host code can take) — **done 2026-09-02**
      (`app/Services/SshServerExecutor.php`)
- [x] `BackupPolicyResolver` covering the full `(data_nature, tier)` → policy table in
      `backup-model.md` §1 — 16 explicit match arms, unit-tested row-by-row — **done
      2026-09-02** (`app/Services/BackupPolicyResolver.php`,
      `tests/Unit/BackupPolicyResolverTest.php`, `tests/Unit/CommandResultTest.php`)

Once 0.1–0.4 are done, re-run a short version of the Phase -1 analysis (just the
"grep for stray `UNKNOWN`-as-`data_nature`" and "enum audit" checks) before starting
Phase 1, since this is the first time those enums will actually exist in code.

**Phase 0 complete (2026-09-02).** All four sub-phases checked off. Enum audit and stray
`UNKNOWN`-as-`data_nature` check passed — every enum value in code exactly matches the
docs, and no `UNKNOWN` references are misused as a `data_nature`. Phase 1 (host connection
& discovery) is unblocked.

