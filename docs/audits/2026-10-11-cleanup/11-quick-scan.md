# Audit 11 — Mechanical quick scan (markers, commented-out code, debug leftovers, N+1, missing indexes, naming)

## Method and searches

Scope: a mechanical sweep of `app/ resources/ routes/ config/ database/` for the six
residual-code classes below. Unlike the sibling audits, this is breadth-first: its
purpose is to confirm the tree is clean of leftover cruft and to flag the residual,
unclaimed items. Findings are bucketed and follow the same format as audits 01–09.
`tests/` was searched to distinguish production references from deliberate test
scaffolding, not to audit test quality (that is slices 05–07).

Searches run (against `app/ resources/ routes/ config/ database/ bootstrap/`; `tests/`
counted separately; `vendor/ node_modules/ graphify-out/ .ai/` excluded):

1. **TODO/FIXME/HACK/XXX marker sweep** — `git grep -iE '\b(todo|fixme|hack|xxx)\b'`
   over the tree. (→ exactly one real marker; the other hits are deliberate `XXXX`
   JSON fixtures in test data and `Pest` `->todo()` scenarios, which are tracked —
   see **Referenced prior findings**.)
2. **Debug-leftover sweep** — `Log::debug(`, `dd(` / `dump(` / `ray(` / `var_dump(` /
   `print_r(` in PHP; `console.log` / `console.debug` / `debugger` / `console.warn` /
   `console.error` in JS, Blade inline scripts and `vite.config.js`. (→ zero debug
   leftovers. The project's only `console.warn` — `resources/views/pages/settings/⚡two-factor-setup-modal.blade.php:275` — is intentional clipboard-failure error
   handling, not a leftover. The many `Log::info/warning/error` calls are operational
   logging, not debug leftovers.)
3. **Commented-out-code sweep** — heuristic grep for `//`-prefixed lines containing
   call-shaped text (`->` / `::` / `(`, interleaved), plus a hand pass over
   `config/*.php`, `app/Providers`, `app/Jobs` and the Livewire pages. (→ the
   framework-scaffold leftovers reported below; every other `//` line is an
   explanatory comment or a doc reference such as `DispatchLockoutEvent.php:45-46`.)
4. **N+1 / trivial-query sweep** — for every blade `⚡*.blade.php` `#[Computed]`
   loader, checked the `->with([...])` set against the relations the view actually
   dereferences inside loops. (→ two findings; both found because **no
   `Model::preventLazyLoading()` / `shouldBeStrict()` guard is registered anywhere**,
   so lazy loads fail silently after `with()` instead of reusing the loaded rows.)
5. **Missing-index sweep** — for every `WHERE` / `ORDER BY` column cited in
   `app/Services/**` and the blade loaders, compared against the indexes each table's
   migrations actually create. The project's own docblock states Laravel's
   `foreignId()->constrained()` creates the FK but **no** index
   (`database/migrations/2026_09_30_000001_harden_domain_schema.php:29-31`), which is
   the baseline; the four FK indexes 16m added are asserted in
   `tests/Feature/Database/SchemaHygieneTest.php:74-85`. (→ four query-site-backed
   gaps below.)
6. **Naming-inconsistency sweep** — column/accessor/relation and migration
   conventions compared across migrations and models. `mount_path` (container
   destination) vs `host_path` (host side) vs `mount_target` (df output) is an
   intentional domain distinction documented in `.ai/rules/storage-discovery.md`, not
   an inconsistency. (→ two mechanical inconsistencies below.)

`git grep` was used throughout (`rg` is not installed); every claim cites `file:line`.
The working tree remains read-only; the only change this audit makes is this report.

---

## Findings

### ID AUD-11-01 · bucket SHOULD-FIX · category: residual marker / stale TODO · location: config/database.php:20 · evidence: the tree's only real TODO/FIXME/HACK/XXX marker is `// TODO: PostgreSQL is the target production stack per architecture.md.`, and it sits directly above `'default' => env('DB_CONNECTION', 'pgsql')` (line 21) — the stated goal is already met: PostgreSQL *is* the default connection and the Postgres-specific `SchemaHygieneTest`/`bin/ci` suite runs on it (ADR 0003). The TODO is a done-task note left behind · impact: a marker that reads as a pending decision; an agent "acting" on the TODO could re-open a settled default, and the marker's existence makes future marker sweeps noisier · proposed fix: Delete the comment line. · size: S · depends-on: none · confidence: VERIFIED

### ID AUD-11-02 · bucket SHOULD-FIX · category: commented-out code / framework scaffold · location: app/Providers/HorizonServiceProvider.php:18-20 · evidence: three commented-out `Horizon::routeSmsNotificationsTo('15556667777')` / `Horizon::routeMailNotificationsTo('example@example.com')` / `Horizon::routeSlackNotificationsTo('slack-webhook-url', '#channel')` calls — unmodified Laravel Horizon scaffold in a provider the project owns · impact: dead example notification routes in the app heroku-meant ops provider; the adjacent `gate()` empty whitelist (`:31-33`) is the real maintenance trap and is already tracked (P14C-3), but the commented lines make this provider look like it was wired and then turned off · proposed fix: Delete the three commented lines. · size: S · depends-on: P14C-3 (Horizon gate, already tracked in `.scratch/phase-14c-findings.md:39-43`) · confidence: VERIFIED

### ID AUD-11-03 · bucket IDEA · category: commented-out code / framework scaffold · location: config/cache.php:70, config/horizon.php:135,139 · evidence: Laravel-published config keeping its commented examples verbatim — `// Memcached::OPT_CONNECT_TIMEOUT => 2000,`, `// App\Jobs\ExampleJob::class,`, `// 'notifications',`. The `memcached` driver block is itself inert (the app uses `redis` + `database` cache, `config/cache.php:41-61`) · impact: none at runtime; the `ExampleJob::class` reference is to a class that does not exist, and config files are the first place a reader checks for what the app actually does · proposed fix: Delete the commented example lines (and optionally the whole inert `memcached` block). · size: S · depends-on: none · confidence: VERIFIED

### ID AUD-11-04 · bucket SHOULD-FIX · category: N+1 / eager load defeated · location: resources/views/pages/classifications/⚡index.blade.php:720-723 (method), loop sites :91-98, :843-860, :883-885 · evidence: `servers()` eager-loads `storageItems.classifications` (`:68`), but `latestClassificationFor()` re-runs `$storageItem->classifications()->latest('id')->first()` (a fresh query per call) instead of reading the loaded collection. It is called inside three nested loops — `unresolvedCountPerServer` over `$server->storageItems` (`:91-98`), the `$filteredItems` filter closure (`:843-860`), and the `@foreach ($filteredItems as $item)` render (`:883-885`) — so each item is queried up to three times per page render, once per loop · impact: O(items) extra queries on a page whose loader already fetched the rows; the page degrades linearly with fleet size and re-queries the same rows on every filter togg · proposed fix: Read from the eager-loaded collection — e.g. `$storageItem->classifications->sortByDesc('id')->first()` — preserving the documented "latest id, never all runs" rule, or eager-load a `latestClassification` relation. · size: M · depends-on: none · confidence: VERIFIED

### ID AUD-11-05 · bucket SHOULD-FIX · category: N+1 / missing eager load · location: resources/views/pages/plans/⚡index.blade.php:83-87 (`->with([...])`) vs call sites :447, :618, :1134 · evidence: `servers()` `with()` loads `backupPlans.items.storageItem.application` and `backupPlans.previousPlan.items…` but neither `backupPlans.server` nor `server.preferredBackupDestination`. The view then evaluates `$plan->server->resolvablePreferredDestination(Auth::user())` in three places; `Server::resolvablePreferredDestination()` (app/Models/Server.php:91-108) reads `$this->preferredBackupDestination` (`:97`). Because the plans were loaded *through* the server, Eloquent does not back-fill `$plan->server`, so each call lazily re-queries the server and then the destination — ~2 queries per plan, per render site · impact: 2N extra queries on every plans page load; grows with fleet size · proposed fix: Add `'backupPlans.server.preferredBackupDestination'` to the `->with([...])` (the pattern already exists in `app/Services/DuePlanScheduler.php:30`). · size: S · depends-on: none · confidence: VERIFIED

### ID AUD-11-06 · bucket SHOULD-FIX · category: missing index / backups lookup + ordering columns · location: query sites — resources/views/pages/plans/⚡index.blade.php:137-139 and resources/views/pages/backups/⚡destinations.blade.php:196-208,412-414 (`orderByRaw('started_at desc nulls last, id desc')`), app/Services/DuePlanScheduler.php:93-106 (`plan_id` + `started_at`/`created_at` day-window); migration — database/migrations/2026_09_01_000010_create_backups_table.php:11-22 defines `plan_id` (line 14) and `started_at` (line 18) with no index; the only indexes ever added are the composite `(server_id, destination_id, status)` (harden:107-109) and the partial unique `(server_id, destination_id) WHERE status IN ('queued','running')` (partial-unique migration:32-38) — neither leads with `plan_id` nor covers `started_at` · evidence: the "latest run per plan/destination" and the scheduler's once-per-day arm are the hottest backup reads and none has a plan-leading or time-ordered index on Postgres · impact: seq-scan + sort of `backups` per plan on the plans page and per scheduler tick per user · proposed fix: Add an index on `plan_id` (or `(plan_id, started_at)`) and consider `(destination_id, started_at)`. · size: S · depends-on: none · confidence: VERIFIED

### ID AUD-11-07 · bucket SHOULD-FIX · category: missing index / verification_runs PASSED lookups · location: query sites — app/Services/Verification/RecoveryScoreCalculator.php:186-193 (`server_id`, `kind`, `status = PASSED`, `orderByRaw('completed_at desc nulls last, id desc')`, called at :213, :253, :293) and app/Services/Verification/VerificationCadence.php:65-71 (`server_id`, `kind`, `status = PASSED`, `completed_at` range); migration — database/migrations/2026_09_01_000011_create_verification_runs_table.php:11-21 defines no index; the only index is the partial unique `(server_id, kind) WHERE status IN ('queued','running')` (partial-unique migration:39-45) · evidence: the partial index's predicate covers only in-flight rows; the PASSED "has this ever succeeded" lookups the score calculator and cadence run per server per computation have no usable index on Postgres · impact: recovery-score computation and cadence checks seq-scan `verification_runs` per server, several times per score · proposed fix: Add an index on `(server_id, kind, status, completed_at)` (or the narrower `(server_id, completed_at)` order-compatible set). · size: S · depends-on: none · confidence: VERIFIED

### ID AUD-11-08 · bucket IDEA · category: missing index / classifications.storage_item_id · location: query sites — app/Services/BackupPlanBuilder.php:88 (`$item->classifications()->latest('id')->first()`) and resources/views/pages/classifications/⚡index.blade.php:722; migration — database/migrations/2026_09_01_000006_create_classifications_table.php:13 defines `storage_item_id` via `foreignId()->constrained()` (no index) · evidence: 16m indexed four hot-path FKs (harden:95-109) but left this one; the "latest classification per storage item" query is the classification model's canonical read, run once per item during plan build and once per item in AUD-11-04's loops · impact: seq-scan of `classifications` per storage item on plan builds and on the classification page · proposed fix: Index `storage_item_id` (ideally `(storage_item_id, id)` to cover the `latest(id)` ordering). · size: S · depends-on: AUD-11-04 (same page's per-item reads) · confidence: VERIFIED

### ID AUD-11-09 · bucket IDEA · category: missing index / storage_item_size_snapshots composite · location: query sites — app/Services/Measurements/StorageMeasurementStore.php:65-68 (`sizeSnapshots()` `where('recorded_at', '>=', $queryStart)->orderBy('recorded_at')`) and :146-148 (prune `where('recorded_at', '<', $cutoff)` delete); migration — database/migrations/2026_09_14_000001_create_storage_measurement_snapshots_tables.php:11-16 defines the table with no index; harden:95-97 adds only single-column `storage_item_id` · evidence: the growth/nearest-snapshot queries filter by item *and* sort/range-scan `recorded_at`, which the single-column index cannot serve; the sibling `disk_usage_snapshots` table got the composite `(server_id, mount_target, recorded_at)` (measurement migration:26) it needs · impact: the app's own measurement-hot ordering is the one index-composite design the codebase already chose for disk usage and did not apply to item sizes · proposed fix: Replace the single-column index with `(storage_item_id, recorded_at)`. · size: S · depends-on: none · confidence: VERIFIED

### ID AUD-11-10 · bucket IDEA · category: missing index / backup_plans.finalized_at · location: query site — app/Services/Verification/VerificationCadence.php:90-95 (`whereNotNull('finalized_at')->whereNull('blocked_reason')->orderBy('finalized_at', 'desc')`); migration — database/migrations/2026_09_08_162939_add_finalization_fields_to_backup_plans_table.php:15 adds `finalized_at` without an index on it · evidence: the verification scheduler loads every finalized plan ordered by `finalized_at desc` on each tick; the plans page's `latest('id')->limit(1)` per server is similarly unindexed on `backup_plans.server_id` but is covered by the load window · impact: cache-unfriendly sort of the whole table on a periodic job · proposed fix: Index `finalized_at`. · size: S · depends-on: none · confidence: VERIFIED

### ID AUD-11-11 · bucket IDEA · category: naming inconsistency / boolean column prefix · location: database/migrations — `is_*` columns at 2026_09_01_000002:18 (`is_proxmox_guest`), 2026_09_04_000002:16 (`is_tmpfs`), 2026_09_04_000003:14 (`is_stale`), 2026_09_06_151137:21 (`is_active`), 2026_09_13_000001:12 (`is_not_backable`) vs bare-adjective booleans at 2026_09_01_000008:17 (`included`), 2026_09_01_000013:21 (`staleness_capped`), 2026_09_11_123157:15 (`schedule_enabled`), 2026_09_12_000100:12-13 (`restore_databases`, `restore_persistent`), 2026_09_13_010511:15 (`verification_enabled`) · evidence: the boolean columns split evenly between `is_`-prefixed and bare-adjective names with no rule recorded anywhere · impact: low; a reader (or tooling grep) assuming "booleans use `is_`" misses half the schema, and the split invites each new boolean migration to guess · proposed fix: Adopt one convention (recommend keep the existing names but record the rule in `.ai/rules/laravel.md`, or rename in one migration if a strict `is_` policy is wanted). · size: M · depends-on: none · confidence: VERIFIED

### ID AUD-11-12 · bucket IDEA · category: naming inconsistency / index naming convention · location: database/migrations/2026_10_02_000002_partial_unique_indexes_in_flight_guards.php:32-60,41 (`ux_*`), database/migrations/2026_09_30_000001_harden_domain_schema.php:107-109,207 (`chk_*` constraints, auto-named regular index) · evidence: the deliberate indexes carry name prefixes — `ux_backups_server_destination_in_flight`, `ux_verification_runs_server_kind_in_flight`, `ux_restores_*_in_flight`, `chk_*` — while the regular indexes are left to Laravel's auto-naming (`backups_server_id_destination_id_status_index` via harden:108, `storage_items_mount_path_index`), so the schema mixes three naming regimes with no stated rule · impact: low; index discovery (`Schema::getIndexes`, `\di` in psql) reads differently per index and migration authors cannot tell "named on purpose" from "auto" without the migration history · proposed fix: Name the hot-path regular indexes explicitly (e.g. `idx_backups_plan_started`) to match the `ux_*`/`chk_*` convention, or record the auto-naming as the accepted default. · size: S · depends-on: none · confidence: VERIFIED

---

## Referenced prior findings (not re-reported)

- **Horizon gate empty whitelist — ALREADY KNOWN** as `P14C-3` (`.scratch/phase-14c-findings.md:39-43`, echoed in `docs/build-order/phase-14-analysis.md:50` and `docs/engineering-review-2026-10-02.md:424`). This audit touches the same provider (AUD-11-02) but reports only the adjacent commented-out route-notification lines, not the gate.
- **Indexed-FK coverage** — phase-16 item 16m deliberately indexed four hot-path FKs (asserted in `SchemaHygieneTest.php:74-85`); this audit records the FKs *not* in that set as optional follow-ups, not as a contradiction of 16m's scope.
- **The Pest `->todo()` scenarios and `XXXX` marker data** — deliberately tracked (`docs/audits/2026-10-11-cleanup/05-test-quality-vacuous-weak.md`, `.scratch/test-audit-2026-10-08.md`); not marker findings.
- **`EnumCheckConstraints` / migration private-copy duplication** — reported as AUD-01-05 (slice 01); AUD-11-12's index-naming point is unrelated and does not re-report the duplication.
- **`AuditLogModelTest ..._with_all_columns_and_indexes`** (name promises index assertions that are absent) — already reported as AUD-07-06; the missing-index findings here are production query sites, not test names.
- **`mount_path` vs `host_path` vs `mount_target`** — intentional domain vocabulary (`.ai/rules/storage-discovery.md`); not re-reported.

---

## Bucket-count summary

**MUST-FIX: 0 · SHOULD-FIX: 6 · IDEA: 6.** Nothing in this sweep causes data loss, false recoverability, an invariant violation, a security gap, or false assurance — the tree is clean of debug leftovers, the only real TODO marker is already done (AUD-11-01), and the N+1 and missing-index items degrade performance, not correctness. The SHOULD-FIX items are: the stale `config/database.php` TODO (AUD-11-01), commented-out Horizon notification scaffold (AUD-11-02), and the four hot loops/queries — classifications page N+1 (AUD-11-04), plans page extra eager load (AUD-11-05), `backups` plan/time index (AUD-11-06), and `verification_runs` PASSED index (AUD-11-07). The IDEA items are the inert framework-scaffold config comments (AUD-11-03), the three lower-frequency index gaps (AUD-11-08/09/10), and the two naming-convention splits (AUD-11-11/12). Notably, **no lazy-loading guard (`Model::preventLazyLoading`/`shouldBeStrict`) is registered**, which is why AUD-11-04/05 fail silently on every page render instead of surfacing as errors — enabling that in a dev/CI mode would make both findings self-reporting.