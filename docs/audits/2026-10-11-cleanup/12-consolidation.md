# Audit 12 — Consolidation (merge, dedupe, triage, proposed fix tasks, verification baseline)

Read-only consolidation of the eleven cleanup-audit slices `01`–`11`. This file merges
their findings, resolves cross-slice duplicates, and proposes (as text only) atomic fix
tasks. No production, test, or documentation file was edited and no task was created
anywhere; the only artefacts this slice produces are this report and `.foreman-report.md`.

Source slices:

| Slice | File | Findings |
|---|---|---|
| 01 | `01-dead-code-domain-service.md` | AUD-01-01…06 |
| 02 | `02-dead-code-ui-framework.md` | AUD-02-01…09 |
| 03 | `03-dead-config-deps.md` | AUD-03-01…09 |
| 04 | `04-duplicated-logic.md` | AUD-04-01…12 |
| 05 | `05-test-quality-vacuous-weak.md` | AUD-05-01…06 |
| 06 | `06-test-quality-fixtures.md` | AUD-06-01…06 |
| 07 | `07-test-quality-db-masking.md` | AUD-07-01…07 |
| 08 | `08-execution-seams.md` | AUD-08-01…07 |
| 09 | `09-authz-input.md` | AUD-09-01…02 |
| 10 | `10-docs-rules-drift.md` | AUD-10-01…10 |
| 11 | `11-quick-scan.md` | AUD-11-01…12 |

---

## Verification baseline

**Status: GREEN** (nothing red to report at the top). No PHP, test, or config file was
modified by this slice; the baseline below was run first, on the untouched worktree
(`git status --porcelain` clean apart from the slice reports).

- **PHP binary:** `/home/mohammad/.config/herd-lite/bin/php`
- **pint** — `…/php -d memory_limit=1G ./vendor/bin/pint --dirty --format agent` →
  `{"tool":"pint","result":"passed"}`, exit `0`. (No dirty PHP files; nothing to fix.)
- **phpstan** — `…/php -d memory_limit=1G ./vendor/bin/phpstan analyse --memory-limit=1G`
  → `{"tool":"phpstan","result":"passed","errors":0}`, exit `0`. (One non-fatal startup
  warning: the `phpstan_turbo-8.5.so` extension is not loadable in this SAPI; analysis
  still completed with 0 errors.)
- **pest** — `bin/ci/test-postgres.sh --compact` →
  `{"tool":"pest","result":"passed","tests":1796,"passed":1785,"assertions":6939,
  "duration_ms":556684,"skipped":11,"deprecations":1,"warnings":3}`, exit `0`.
  - 0 failures / 0 errors; 11 skipped (the tracked Tier-A `->skip`, P2-18/P2-19 `->todo`).
  - 1 deprecation: `ReflectionMethod::setAccessible()` in
    `tests/Unit/StorageDiscovery/MountScopeDetectorTest.php:22` (PHP 8.5 — no effect).

**Counts:** pint pass=1/fail=0; phpstan errors=0; pest tests=1796, passed=1785,
failed=0, errors=0, skipped=11, assertions=6939.

---

## Triage: MUST-FIX

| AUD id | Defect | Location | Confidence |
|---|---|---|---|
| **AUD-04-01** | Classification core duplicated verbatim: the 7-entry `DISPOSABLE_PATTERNS` list, the full-segment match loop, and `containsSegmentSequence()` exist identically in two classes — behind a docblock that falsely claims "without duplicating logic". A new pattern or a fix to the containment rule must be applied twice or the heuristic match and the within-tier nudge disagree. | `app/Services/Classification/HeuristicPatternMatcher.php:61,118-144,152-164`; `app/Services/Classification/WithinTierConfidenceAdjuster.php:30,34,83-107,115-127` | VERIFIED (own read) |
| **AUD-08-01** | Queue job outlives its `retry_after` reservation: `CollectStorageMeasurementsJob` (`$timeout=3600`, hourly fleet-wide) and `RecordDailyMetricsJob` (`$timeout=300`) ride the default `redis` connection whose `retry_after` is 90s, with no `onConnection`/`onQueue`; a still-running job is re-reserved and executed concurrently. The repo already documents this exact hazard for `ServerDiscoveryJob` (routes to `redis-long`, `retry_after=7500`). | `config/queue.php:71,80`; `app/Jobs/CollectStorageMeasurementsJob.php:29`; `app/Jobs/RecordDailyMetricsJob.php:32`; contrast `app/Jobs/ServerDiscoveryJob.php:86-90` | VERIFIED (own read; mechanism + repo's own comment); harm LIKELY |
| **AUD-09-01** | 16c-class cross-user read on the classifications bulk-resolve path: client-settable `bulkResolveClassificationIds`/`bulkResolveServerId`; the bulk action authorizes only the server, then fetches classifications by `whereIn('id', …)` with no ownership predicate, feeding corrections keyed on foreign `path_signature`; the modal is rendered by an unowner-checked blade-inline `Server::find($this->bulkResolveServerId)`. Sibling of the shipped 16c restore-page IDOR, on a page that authorizes every single-resolve path. | `resources/views/pages/classifications/⚡index.blade.php:38-39,432-453,1315-1325` | VERIFIED (own read) |

No other slice finding meets the MUST-FIX bar (data loss, false recoverability,
invariant violation, security gap, or false assurance).

---

## Triage: SHOULD-FIX

Each entry keeps the slice's file:line evidence and confidence; nothing is upgraded.

**Dead code / dead surface**

- **AUD-01-01** — three dead inverse Eloquent relations: `StorageItem::backupPlanItems()`,
  `BackupPlan::nextPlans()`, `VerificationRun::restoreSafetyResults()` never referenced
  (not via property, `with()`/`load()`/`whereHas()`/`has()`). Locations
  `app/Models/StorageItem.php:82`, `app/Models/BackupPlan.php:72`,
  `app/Models/VerificationRun.php:54`. **VERIFIED**
- **AUD-01-02** — unenforced policy method `BackupDestinationPolicy::viewAny()` (returns
  `true`, never authorized; the destinations page gates `view`/`create`/`update`/`delete`).
  `app/Policies/BackupDestinationPolicy.php:10`. **VERIFIED** (see cross-ref AUD-02-09).
- **AUD-01-03** — dead constant `DiskLayoutDiskMapper::SYSTEM_DISK_METHOD`
  (`'largest_non_dm'`), sole occurrence. `app/Support/DiskLayoutDiskMapper.php:19`.
  **VERIFIED**
- **AUD-02-01** — unreferenced layout `resources/views/layouts/app/header.blade.php:1`.
  **VERIFIED**
- **AUD-02-02** — unreferenced auth layouts `resources/views/layouts/auth/card.blade.php:1`,
  `resources/views/layouts/auth/split.blade.php:1`. **VERIFIED**
- **AUD-02-03** — starter-kit component
  `resources/views/components/placeholder-pattern.blade.php:1`. **VERIFIED**
- **AUD-02-04** — unreferenced Flux override `resources/views/flux/navlist/group.blade.php:1`.
  **VERIFIED**
- **AUD-02-05** — dead method `driverUpdated()` in
  `resources/views/pages/backups/⚡destinations.blade.php:427`
  (`wire:model="driver"` never fires it). **VERIFIED**

**Dead config / deps / columns**

- **AUD-03-01** — unread nested key `alerts.disk_usage.min_contributors`, `config/alerts.php:69`.
  **VERIFIED**
- **AUD-03-02** — consumerless `VITE_APP_NAME`, `.env.example:76`. **VERIFIED**
- **AUD-03-03** — unused `chokidar` devDependency, `package.json:25`. **VERIFIED**
- **AUD-03-04** — write-only `alerts.context` JSON payload (written by
  `app/Services/Alerts/AlertEvaluator.php:86,159,254`, cast at `app/Models/Alert.php:29,58`,
  never rendered). Location `database/migrations/2026_09_14_000001_create_alerts_table.php:17`.
  **VERIFIED**

**Duplicated logic**

- **AUD-04-02** — "newest finalized unblocked plan per server" computed four ways with three
  order columns: `DuePlanScheduler.php:38-46` (`generated_at` desc), `VerificationCadence.php:90-98`
  (`finalized_at` desc), `RecoveryScoreCalculator.php:327-335` (`latest('finalized_at')`),
  `RunMigrationJob.php:74-76` (`latest('id')` then checks predicates). **LIKELY** (semantics
  may be intentionally distinct).
- **AUD-04-03** — `shellQuote()` defined byte-identically **ten** times, `shellQuotedPaths()`
  twice. `BackupRunner.php:429`, `DatabaseDumpEngine.php:398`,
  `DestinationConnectionTester.php:306`, `ResticWrapper.php:437`,
  `StorageMeasurementCollector.php:246,256`, `RestoreTreeRetention.php:96`,
  `RestoreTreeSweeper.php:117`, `StorageDiscoveryService.php:986,997`,
  `RestoreTestRunner.php:566`, `ScratchRetentionSweeper.php:93`. **VERIFIED**
- **AUD-04-04** — three near-identical in-flight reapers
  (`StaleInFlightBackupReaper`, `StaleInFlightRestoreReaper`,
  `StaleInFlightVerificationReaper`), already diverged: backup/restore RUNNING arms key on
  `updated_at`, verification keys on `started_at`
  (`StaleInFlightVerificationReaper.php:66` vs `StaleInFlightRestoreReaper.php:67`).
  **VERIFIED**
- **AUD-04-05** — three remote container poll loops
  (`DatabaseDumpEngine.php:279-312`, `ResticWrapper.php:389`,
  `RestoreTestRunner.php:369-427`, the last re-implementing the JSON state decode) plus a
  23-site `docker rm -f {name} 2>/dev/null || true` cleanup idiom. **VERIFIED**
- **AUD-04-06** — two near-identical `rm -rf` tree sweeper classes
  (`RestoreTreeSweeper.php`, `ScratchRetentionSweeper.php`), byte-identical `parsePaths()`
  (`RestoreTreeSweeper.php:111` / `ScratchRetentionSweeper.php:87`), sharing the same
  outside-scratch-root dirname guard (AGENTS.md rule 9). **VERIFIED**
- **AUD-04-07** — effective nature/tier + latest-classification resolution duplicated across
  `EscalationResolver.php:105-121`, the classification page
  (`⚡index.blade.php:674-683,695-704,720-723`) and `BackupPlanBuilder.php:88`. **VERIFIED**
- **AUD-04-08** — `task-014`'s `RecoveryScoreCalculator::latestCompletedBackup()` (24-31)
  bypassed at three sites: `RestoreTestRunner::run()` (`RestoreTestRunner.php:75-80`) and
  `RecoveryScoreCalculator::…` itself (`:192`). **VERIFIED**

**Test quality**

- **AUD-05-01** — `tests/Unit/PlanDiffServiceTest.php:1-497` is a whole-file duplicate of
  12 byte-identical tests in `tests/Feature/PlanDiffServiceTest.php:1-417` (Feature is a
  strict subset; Unit adds 3). **VERIFIED**
- **AUD-05-02** — `tests/Feature/AlertsIndexPageTest.php:212-238` asserts less than its
  name ("never appear") and duplicates the stronger `:68` test on the tenancy boundary.
  **VERIFIED**
- **AUD-06-01** — `tests/Support/E2E/WireFixtures.php:209-232` invents eight restic
  summary keys (`total_bytes_written`, `total_uncompressed_bytes`, `total_duplicates`,
  `total_pack_size`, `adds`, `deletes`, `data_added_unpacked`, `seconds_elapsed`); this
  payload is the reply to **every** restic command in the default-suite harness.
  **VERIFIED**
- **AUD-06-02** — same file uses `exclude_paths` (`:261`) for restic's `excludes`, and
  `'hosts' => [$host]` (`:279`) for `ForgetGroup.Host` (a single string). **VERIFIED**
- **AUD-06-03** — every `docker system df -v` fixture header writes `NAME   LINKS   SIZE`
  where Docker prints `VOLUME NAME …`, and fabricates the Build Cache header; parser
  comment `app/Services/StorageDiscovery/DockerVolumeSizeParser.php:68-69` repeats it.
  Locations `tests/Unit/StorageDiscovery/DockerVolumeSizeParserTest.php:20,30,45,72,77,93,103,116,128,140`;
  `tests/Feature/StorageDiscoveryServiceTest.php:320,664,716,768,1146,1465,1571,1648,327`;
  `tests/Feature/Measurements/StorageMeasurementCollectorTest.php:79,287`. **VERIFIED**
- **AUD-06-04** — `tests/Feature/E2E/BackupPipelineLiveE2ETest.php:172,176` asserts the
  wire key `total_files_processed` as a manifest key; the manifest key is `total_files`
  (`BackupRunner.php:145`), so the only live backup-pipeline proof cannot pass on a correct
  pipeline (unfixed remnant of B2E-17; `e2e-live` group never run). **VERIFIED** (static;
  live group not executed here)
- **AUD-07-01** — `tests/Feature/RestoreRunnerTest.php:772-773` builds its "deleted target
  server" state with a silent no-op `update()` (Postgres already NULLed the FK; Eloquent
  dirty-check writes nothing), so the guard is exercised only against a stale in-memory
  model. **VERIFIED** (DB-NULL mutation-proved in slice 07)
- **AUD-07-02** — `tests/Feature/Verification/RecoveryScoreNullsLastOrderingTest.php:350-415`
  claims to prove `RestoreTestRunner::run()`'s nulls-last ordering but never calls the
  runner; it asserts on its own inline copy of the query, leaving the production ordering
  unverified. **VERIFIED**
- **AUD-07-03** — `tests/Feature/StorageDiscoveryServiceTest.php:682-685` asserts a literal
  row order with no `ORDER BY`; passes on heap order. **VERIFIED** (mutation-proven)
- **AUD-07-04** — `tests/Feature/PlanLatestBackupOrderingTest.php:113-155` and
  `tests/Feature/Verification/RecoveryScoreNullsLastOrderingTest.php:242-282` assert SQL
  text (`id desc`, `nulls last`) instead of the observable winner; the `:242` test is
  mis-named ("RUNNING run" while the method filters `COMPLETED`). **VERIFIED**

**Execution seams**

- **AUD-08-02** — `restore.max_run_seconds` (`config/restore.php:67-76`) is documented as
  the restore run budget but its only consumer is the stale-run reaper
  (`StaleInFlightRestoreReaper.php:56`); the real poll ceiling is `backup.max_run_seconds`
  (`ResticWrapper.php:392`, `DatabaseDumpEngine.php:127,282`). Setting it lower force-fails
  live restores instead of shortening them. **VERIFIED**
- **AUD-08-03** — raw remote `stderr` persisted into a user-visible sink:
  `DatabaseDumpEngine.php:117,355` embed `$launchResult->stderr` into
  `backups.manifest.db_dumps[].reason` with no `tailErrorOutput()` (same class as B2E-14,
  new backup-path sink; the composed `docker run` carries `-e KEY='…'` credentials).
  **VERIFIED** (code); reachable secret SUSPECTED/LATENT
- **AUD-08-04** — `VerificationRunLifecycle::handleFailure` (`:112-129`) flips a run to
  FAILED but never writes a reason onto the row (`results` untouched), contradicting its own
  docblock; the PASSED→FAILED path (`RunVerificationJob.php:97`) leaves `results` describing
  success. **VERIFIED** (code); impact LIKELY

**Authorization / input**

- **AUD-09-02** — unvalidated `selectedPool` free-text flows verbatim into a generated,
  persisted, owner-run shell script: `resources/views/pages/servers/⚡show.blade.php:333,385,915,929`
  → `app/Services/DiskLayout/ScriptGenerator.php:88-103,179,215-219` (no `escapeshellarg`,
  no charset rule; only non-empty is checked). **VERIFIED** (mechanism) / **LIKELY** (impact)

**Docs / rules drift**

- **AUD-10-01** — duplicated `roadmap.md` row in `docs/README.md:12-13`. **VERIFIED**
- **AUD-10-02** — frozen resolution order understates the engine: `docs/classification-model.md:206-217`
  (five steps) and `docs/architecture.md:130` (missing `NOT_BACKABLE`) vs the six-step
  `ClassificationEngine`; `.ai/rules/classification.md:13,40` says "five".
  **VERIFIED** — FROZEN: escalate for approval.
- **AUD-10-03** — frozen interface signature omits the load-bearing `$timeoutSeconds`:
  `docs/architecture.md:11-16` vs `app/Contracts/ServerExecutor.php:30`; `.ai/rules/services.md:35`
  denies the parameter that `:43` of the same file documents. **VERIFIED** — FROZEN: escalate.
- **AUD-10-04** — frozen docs reference the removed `ClassificationRule` entity:
  `docs/architecture.md:107`, `docs/classification-model.md:246`. **VERIFIED** — FROZEN: escalate.
- **AUD-10-05** — stale claim that a legacy `servers.ssh_key` column still exists as a
  fallback: `docs/ui-foundations.md:169-171` (column dropped 2026_09_13). **VERIFIED**
- **AUD-10-06** — `.ai/rules/pages-servers.md:9` permits a `local-lvm` fallback that frozen
  `docs/backup-model.md` §5.2 forbids in bold. **VERIFIED**
- **AUD-10-07** — deploy runbook queue list omits the `verification` queue:
  `docs/agents/deploy-runbook.md:45`, `docs/build-order/phase-15-cicd.md:11` vs
  `config/horizon.php:265-267`. **VERIFIED**
- **AUD-10-08** — frozen `DiskLayoutAdvisory` field list predates the host/guest script
  split: `docs/architecture.md:144-147` vs `DiskLayoutAdvisory.php:34-40`.
  **VERIFIED** — FROZEN: escalate.
- **AUD-10-09** — frozen verification model calls the implemented `RecoveryScoreCalculator`
  "deferred": `docs/verification-model.md:35`. **VERIFIED** — FROZEN: escalate.

**Residual code / performance**

- **AUD-11-01** — stale done-TODO in `config/database.php:20` ("PostgreSQL is the target
  production stack" — already the default). **VERIFIED**
- **AUD-11-02** — commented-out Horizon notification scaffold
  `app/Providers/HorizonServiceProvider.php:18-20`. **VERIFIED**
- **AUD-11-04** — N+1 on the classifications page: `latestClassificationFor()` re-queries
  per call inside three loops despite the loader eager-loading `storageItems.classifications`.
  Locations `resources/views/pages/classifications/⚡index.blade.php:720-723,91-98,843-860,883-885`.
  **VERIFIED**
- **AUD-11-05** — missing eager load on the plans page: `servers()` loads
  `backupPlans.items.storageItem.application` but not `backupPlans.server.preferredBackupDestination`,
  re-queried at three render sites. `resources/views/pages/plans/⚡index.blade.php:83-87` vs
  `:447,618,1134`. **VERIFIED**
- **AUD-11-06** — missing index on `backups` (`plan_id`, `started_at`): migration
  `database/migrations/2026_09_01_000010_create_backups_table.php:11-22`; query sites
  `plans/⚡index.blade.php:137-139`, `backups/⚡destinations.blade.php:196-208,412-414`,
  `DuePlanScheduler.php:93-106`. **VERIFIED**
- **AUD-11-07** — missing index for `verification_runs` PASSED lookups: migration
  `database/migrations/2026_09_01_000011_create_verification_runs_table.php:11-21`; query
  sites `RecoveryScoreCalculator.php:186-193,213,253,293`, `VerificationCadence.php:65-71`.
  **VERIFIED**

---

## Triage: IDEA

**Unused / latent code**

- **AUD-01-04** — five production-unused public methods (test-only): `PlanFinalization::canFinalize`
  (`app/Services/PlanFinalization.php:28`), `CronSchedule::describe` (`:90`),
  `ByteSize::isNull`/`raw` (`app/Support/ByteSize.php:55,63`),
  `DestinationCheckResult::succeeded` (`:41`). **VERIFIED**
- **AUD-01-05** — production-unreferenced helper `EnumCheckConstraints`
  (`app/Support/Database/EnumCheckConstraints.php:48`); the migration keeps a private copy.
  **VERIFIED** (cross-ref AUD-07-07)
- **AUD-01-06 + AUD-02-06 (MERGED)** — dead imports, one defect class found in two slices.
  Slice 01: `app/Jobs/RunBackupPlanJob.php:9`, `app/Jobs/RunVerificationJob.php:6`,
  `app/Services/DiskLayout/EscalationResolver.php:6`, `app/Services/DuePlanScheduler.php:17`.
  Slice 02: `pages/alerts/⚡index.blade.php:3`, `pages/dashboard/⚡index.blade.php:3,13`,
  `pages/servers/⚡migrate.blade.php:12,17`, `pages/backups/⚡destinations.blade.php:10,14`.
  **VERIFIED**
- **AUD-02-07** — test-only `UpdateBackupDestinationRequest`
  (`app/Http/Requests/UpdateBackupDestinationRequest.php:16`). **VERIFIED**
  (cross-ref AUD-02-06)
- **AUD-02-08** — unused skeleton base class `app/Http/Controllers/Controller.php:5`.
  **VERIFIED**
- **AUD-02-09** — 11 policies registered but never consulted by production
  (`HostFact`, `Application`, `StorageItem`, `BackupPlanItem`, `Backup`, `Restore`, `Alert`,
  `VerificationRun`, `RecoveryScore`, `DiskLayoutAdvisory`, `UserClassificationCorrection`;
  registered `AppServiceProvider.php:203-218`, exercised only by the authz probe).
  **VERIFIED** (same shape as AUD-01-02; kept in a different bucket because the fix differs)

**Dependencies / columns to use-or-drop**

- **AUD-03-05** — production `laravel/chisel` require with no CI code-stripping script
  (`composer.json:14`). **VERIFIED**
- **AUD-03-06** — `concurrently` consumed only on the Windows `artisan dev` branch
  (`package.json:12`). **VERIFIED**
- **AUD-03-07** — vestigial write-only `disk_layout_advisories.script_path`
  (`database/migrations/2026_09_01_000014_create_disk_layout_advisories_table.php:16`;
  `app/Models/DiskLayoutAdvisory.php:19,34`;
  `database/factories/DiskLayoutAdvisoryFactory.php:27,42`). **VERIFIED**
  (cross-ref AUD-10-08)
- **AUD-03-08** — write-only `audit_logs.resource_type`/`resource_id`
  (`database/migrations/2026_09_16_020416_create_audit_logs_table.php:15-16`;
  `app/Services/AuditLogger.php:34-35`). **VERIFIED**
- **AUD-03-09** — write-only `backup_plan_items.classification_id` + dead `classification()`
  relation (`database/migrations/2026_09_01_000008_create_backup_plan_items_table.php:15`;
  `app/Services/BackupPlanBuilder.php:291`; `app/Models/BackupPlanItem.php:44`). **VERIFIED**

**Duplicated logic (lower priority)**

- **AUD-04-09** — fifteen-policy ownership triad duplication (12× `ownsServer()`, 3× `owns`).
  **VERIFIED** (orthogonal to AUD-02-09)
- **AUD-04-10** — two longest-prefix groupers inside `StorageDiscoveryService.php:756-771,780-795`.
  **VERIFIED**
- **AUD-04-11** — duplicated config-default literals, chiefly
  `Config::get('backup.restic_image', 'restic/restic:latest')` ×6 (`ResticWrapper.php:51,121,200,258,312`,
  `DestinationConnectionTester.php:269`). **VERIFIED**
- **AUD-04-12** — three-site line trim/filter idiom (`RestoreTreeSweeper.php:111`,
  `ScratchRetentionSweeper.php:87`, `RestoreTestRunner.php:296`); depends-on
  AUD-04-05/AUD-04-06. **VERIFIED**

**Test brittleness / cleanups**

- **AUD-05-03** — `tests/Feature/SparklineComponentTest.php:18` pins the exact Tailwind class
  string. **VERIFIED** (mutation-proven)
- **AUD-05-04** — six tautological assertions that only silence the risky-test heuristic:
  `tests/Unit/SshServerExecutorTest.php:353,385,420,454`,
  `tests/Feature/Restore/SweepRestoreTreesJobTest.php:36,70`. **VERIFIED**
- **AUD-05-05** — duplicated `serverMatches` helper:
  `RecordDailyMetricsJobTest.php:23-26`, `CollectStorageMeasurementsJobTest.php:14-17`.
  **VERIFIED**
- **AUD-05-06** — duplicate guest-redirect test
  (`BackupPlanReviewScreenTest.php:23`, `PlanDiffViewTest.php:21`). **VERIFIED**
- **AUD-06-05** — fabricated restic vocabulary in samples (`ResticJsonParserTest.php:18,60,253`;
  `BackupRunnerTest.php:70,1552`). **VERIFIED**
- **AUD-06-06** — dead `$dockerPs` fixture property
  (`tests/Unit/Backup/DatabaseContainerDetectorTest.php:19,28-33`). **VERIFIED**
- **AUD-07-05** — `tests/Feature/RestoreTargetServerTest.php:20-34` promises `nullOnDelete`
  but checks only nullability; stale SQLite comment. **VERIFIED**
- **AUD-07-06** — `tests/Feature/AuditLogModelTest.php:16-54` dead SQLite branch; name
  over-promises indexes. **VERIFIED**
- **AUD-07-07** — `.ai/rules/general.md:45,66-70` and `.ai/rules/laravel.md:36-38` still
  teach SQLite-era non-observable patterns (the source of AUD-07-02/04).
  **VERIFIED** (cross-ref AUD-10 family, AUD-01-05)

**Execution seams (low)**

- **AUD-08-05** — `app/Jobs/RunRestoreJob.php:89` persists the unscrubbed throwable message
  into `restores.error` (parity gap with `RestoreRunner.php:176`). **VERIFIED**;
  secret reachability LATENT
- **AUD-08-06** — `app/Jobs/RunVerificationJob.php:46,53` serializes a container-resolved
  collaborator into a `SerializesModels` job. **VERIFIED**
- **AUD-08-07** — AGENTS.md rule 3 unenforced: `app/Http/Requests/StoreServerRequest.php:66`
  accepts `root`. **VERIFIED** (absence); impact LIKELY

**Docs / config scaffold**

- **AUD-10-10** — stale "current gap-fill tracking" wording `docs/agents/domain.md:23`.
  **VERIFIED**
- **AUD-11-03** — framework-scaffold commented examples `config/cache.php:70`,
  `config/horizon.php:135,139`. **VERIFIED**

**Missing indexes (lower frequency)**

- **AUD-11-08** — missing index `classifications.storage_item_id`
  (`database/migrations/2026_09_01_000006_create_classifications_table.php:13`;
  `BackupPlanBuilder.php:88`; page `:722`). **VERIFIED** (depends on AUD-11-04)
- **AUD-11-09** — missing composite `storage_item_size_snapshots (storage_item_id, recorded_at)`
  (`database/migrations/2026_09_14_000001_create_storage_measurement_snapshots_tables.php:11-16`;
  `StorageMeasurementStore.php:65-68,146-148`). **VERIFIED**
- **AUD-11-10** — missing index `backup_plans.finalized_at`
  (`database/migrations/2026_09_08_162939_add_finalization_fields_to_backup_plans_table.php:15`;
  `VerificationCadence.php:90-95`). **VERIFIED**
- **AUD-11-11** — boolean column `is_`-prefix inconsistency across migrations.
  **VERIFIED**
- **AUD-11-12** — index naming convention mix (`ux_*` / `chk_*` / auto-named).
  **VERIFIED** (does not re-report AUD-01-05)

---

## Proposed atomic fix tasks (text only)

Text only — no task was created anywhere. Ordered so dependencies are honoured; each task is
atomic and reviewable on its own. **S/M/L** = relative size. "Umbrella" is the suggested
grouping for whoever files these. `VERIFIED` fixes carry no extra validation need; tickets
touching a frozen file are marked **[escalate]** and must not be applied without explicit
human approval.

### Wave 0 — MUST-FIX (do first; no dependencies)

1. **Extract a shared `DisposablePatternMatcher`** — hoist `DISPOSABLE_PATTERNS` and the
   strict full-segment matcher into one collaborator used by `HeuristicPatternMatcher` and
   `WithinTierConfidenceAdjuster`; delete the false "without duplicating logic" docblock.
   *Scope:* classification core dedup. *Depends-on:* none. *Resolves:* AUD-04-01.
   *Umbrella:* classification-core. **S**
2. **Route long jobs onto `redis-long`** — give `CollectStorageMeasurementsJob` and
   `RecordDailyMetricsJob` `onConnection('redis-long')` (and an appropriate queue), mirroring
   `ServerDiscoveryJob`, so their `$timeout` no longer exceeds `redis.retry_after`.
   *Depends-on:* none. *Resolves:* AUD-08-01. *Umbrella:* queue-safety. **S**
3. **Scope the classifications bulk-resolve path to the authorized server** — derive the batch
   from the authorized `$server` (not the client list) and replace the blade-inline
   `Server::find` with an owner-scoped computed; per-row `authorize('view', …)`.
   *Depends-on:* none. *Resolves:* AUD-09-01. *Umbrella:* tenancy-gaps. **M**
4. **Validate the Proxmox storage pool at the input boundary** — enforce the Proxmox pool
   charset and/or single-quote the `__POOL__` interpolations in `ScriptGenerator`.
   *Depends-on:* none. *Resolves:* AUD-09-02. *Umbrella:* tenancy-gaps. **S**

### Wave 1 — failure paths & budgets (mostly no dependencies)

5. **Scrub persisted error tails** — wrap `DatabaseDumpEngine`'s two launch-failure `stderr`
   writes and `RunRestoreJob`'s fallback in `ResticJsonParser::tailErrorOutput()`.
   *Depends-on:* none. *Resolves:* AUD-08-03, AUD-08-05. *Umbrella:* execution-hardening. **S**
6. **Persist the failure reason on verification runs** — merge an `error` (message) into
   `results` in every `handleFailure` arm. *Depends-on:* none. *Resolves:* AUD-08-04.
   *Umbrella:* execution-hardening. **S**
7. **Resolve `VerificationRunLifecycle` in `handle()`** — stop holding it as a serialized
   constructor property. *Depends-on:* none. *Resolves:* AUD-08-06.
   *Umbrella:* execution-hardening. **S**
8. **Make `restore.max_run_seconds` truthful** — either wire it into the restore/verify poll
   budgets or rename it to `restore.reap_threshold_seconds` and document the real budget.
   *Depends-on:* B2E-2 (external, budget arithmetic). *Resolves:* AUD-08-02.
   *Umbrella:* execution-hardening. **S**
9. **Refuse `root` as `ssh_user`** — reject `root` in `serverRules()` (and/or probe `id -u`)
   with the rule-3 rationale. *Depends-on:* none. *Resolves:* AUD-08-07.
   *Umbrella:* execution-hardening. **S**

### Wave 2 — dead code / config (no dependencies)

10. **Delete the three dead inverse relations** — AUD-01-01. *Umbrella:* dead-code. **S**
11. **Delete `BackupDestinationPolicy::viewAny()`** — AUD-01-02 (coordinate with #30).
    *Umbrella:* dead-code. **S**
12. **Remove `SYSTEM_DISK_METHOD`** — AUD-01-03. *Umbrella:* dead-code. **S**
13. **Delete dead starter-kit views/components** — `layouts/app/header`, `layouts/auth/card`,
    `layouts/auth/split`, `components/placeholder-pattern`, `flux/navlist/group`.
    *Resolves:* AUD-02-01, AUD-02-02, AUD-02-03, AUD-02-04. *Umbrella:* dead-code. **S**
14. **Delete `driverUpdated()`** — AUD-02-05. *Umbrella:* dead-code. **S**
15. **Remove all dead imports** — the four in `app/` plus the seven in views.
    *Resolves:* AUD-01-06, AUD-02-06 (merged). *Umbrella:* dead-code. **S**
16. **Remove dead config/env/dep** — `alerts.disk_usage.min_contributors`, `VITE_APP_NAME`,
    `chokidar`. *Resolves:* AUD-03-01, AUD-03-02, AUD-03-03. *Umbrella:* dead-config. **S**
17. **Sweep residual scaffold comments** — `config/database.php` TODO, Horizon commented
    notification lines, inert config examples. *Resolves:* AUD-11-01, AUD-11-02, AUD-11-03.
    *Umbrella:* residual-scaffold. **S**
18. **Decide the `Controller` base class** — delete or document.
    *Resolves:* AUD-02-08. *Umbrella:* dead-code. **S**

### Wave 3 — query/seam consolidation (respects ordering)

19. **Add `App\Support\ShellQuote`** — one `quote()`/`paths()` replacing ten/two private
    copies. *Depends-on:* none. *Resolves:* AUD-04-03. *Umbrella:* query-consolidation. **S**
20. **Add `BackupPlan::latestFinalizedFor(Server)`** — one contract-tested "newest finalized
    unblocked plan", consumed by the four sites. *Depends-on:* none (coordinate with
    phase-14b #1 / review §8.6). *Resolves:* AUD-04-02. *Umbrella:* query-consolidation. **M**
21. **Route all latest-completed-backup reads through the `task-014` helper** — extend it with
    a `restorableOnly` flag for the `RestoreTestRunner` variant. *Depends-on:* #20 (same
    "latest row" contract). *Resolves:* AUD-04-08. *Umbrella:* query-consolidation. **S**
22. **Extract a `ClassificationResolution` service** — `effectiveNatureFor`/`effectiveTierFor`/
    `latestFor`, consumed by the page, `EscalationResolver` and `BackupPlanBuilder`; must not
    merge the correction and curated-rule data sources. *Depends-on:* none (absorbs #34).
    *Resolves:* AUD-04-07. *Umbrella:* query-consolidation. **M**
23. **One parameterized `InFlightReaper`** — model, scope closure, status enum, **heartbeat
    column**, error field; fixes the `started_at` drift. *Depends-on:* #8 (budget wiring).
    *Resolves:* AUD-04-04. *Umbrella:* query-consolidation. **M**
24. **One `RemoteContainerProbe`** — create → poll → inspect → `rm -f`, owning the loop,
    timeout and `ResticJsonParser` state decode, used by all three pollers.
    *Depends-on:* #19. *Resolves:* AUD-04-05. *Umbrella:* query-consolidation. **L**
25. **One shared `RemoteTreeSweeper`** — parameterized by root resolver and keep-predicate,
    preserving the outside-scratch-root guard (rule 9). *Depends-on:* #19.
    *Resolves:* AUD-04-06. *Umbrella:* query-consolidation. **M**
26. **Line-trim helper** — fold into the shared sweeper/probe. *Depends-on:* #24, #25.
    *Resolves:* AUD-04-12. *Umbrella:* query-consolidation. **S**
27. **Generic longest-prefix grouper** — one grouper taking a `callable $pathOf`.
    *Depends-on:* none. *Resolves:* AUD-04-10. *Umbrella:* query-consolidation. **S**
28. **Move config default literals into `config/*.php`** — chiefly `backup.restic_image` and
    `backup.staging_dir`. *Depends-on:* none. *Resolves:* AUD-04-11.
    *Umbrella:* dead-config. **S**
29. **`OwnsViaServer` policy trait/base** — supply the `view`/`update`/`delete` triad once.
    *Depends-on:* none. *Resolves:* AUD-04-09. *Umbrella:* query-consolidation. **M**

### Wave 4 — test integrity (independent of wave 3 except where noted)

30. **Merge the duplicate `PlanDiffServiceTest`** — one DB-backed file, keep the 3 extras.
    *Resolves:* AUD-05-01. *Umbrella:* test-integrity. **M**
31. **Fix `AlertsIndexPageTest` weak/duplicate test** — assert the seeded alert or delete the
    redundant copy. *Resolves:* AUD-05-02. *Umbrella:* test-integrity. **S**
32. **Correct `WireFixtures` to real restic shapes** — real summary key set + `excludes`/`host`.
    *Resolves:* AUD-06-01, AUD-06-02. *Umbrella:* test-fixtures. **S**
33. **Correct `docker system df -v` fixture headers + parser comment** — `VOLUME NAME`, real
    Build Cache header. *Resolves:* AUD-06-03. *Umbrella:* test-fixtures. **S**
34. **Fix the live E2E manifest assertion** — `total_files`, not `total_files_processed`.
    *Resolves:* AUD-06-04. *Umbrella:* test-fixtures. **S**
35. **Fix `RestoreRunnerTest` no-op setup** — construct the dangling-reference state explicitly.
    *Resolves:* AUD-07-01. *Umbrella:* test-integrity. **S**
36. **Make the nulls-last test drive `RestoreTestRunner::run()`** — seed competing rows, assert
    the chosen `snapshot_id`; delete the inline query. *Depends-on:* #21.
    *Resolves:* AUD-07-02. *Umbrella:* test-integrity. **M**
37. **De-order the `StorageDiscoveryServiceTest` assertion** — assert set membership / add
    `orderBy`. *Resolves:* AUD-07-03. *Umbrella:* test-integrity. **S**
38. **Fix the tiebreaker tests + rename the mis-named one** — assert the observable winner.
    *Resolves:* AUD-07-04. *Umbrella:* test-integrity. **S**
39. **Assert the real `nullOnDelete` rule** in `RestoreTargetServerTest` (drop the SQLite
    comment). *Resolves:* AUD-07-05. *Umbrella:* test-integrity. **S**
40. **Collapse the dead SQLite branch** in `AuditLogModelTest`; fix the name.
    *Resolves:* AUD-07-06. *Umbrella:* test-integrity. **S**
41. **Strengthen the Sparkline assertion** — assert contract, not class order.
    *Resolves:* AUD-05-03. *Umbrella:* test-integrity. **S**
42. **Replace the six placeholder tautologies** with real assertions.
    *Resolves:* AUD-05-04. *Umbrella:* test-integrity. **S**
43. **Hoist a shared `serverMatches` test helper**.
    *Resolves:* AUD-05-05. *Umbrella:* test-integrity. **S**
44. **Dedupe the guest-redirect test**.
    *Resolves:* AUD-05-06. *Umbrella:* test-integrity. **S**
45. **Use real restic message types in samples**.
    *Resolves:* AUD-06-05. *Umbrella:* test-fixtures. **S**
46. **Delete the dead `$dockerPs` fixture property**.
    *Resolves:* AUD-06-06. *Umbrella:* test-fixtures. **S**

### Wave 5 — docs/rules drift

47. **Dedupe the `docs/README.md` roadmap row** — AUD-10-01. *Umbrella:* docs-drift. **S**
48. **[escalate] Update the frozen resolution order + `NOT_BACKABLE`** —
    `classification-model.md` §3.1 / `architecture.md:130` / `.ai/rules/classification.md`.
    *Resolves:* AUD-10-02. *Umbrella:* frozen-spec-reconciliation. **M**
49. **[escalate] Fix the frozen `ServerExecutor` signature** and reconcile
    `.ai/rules/services.md:35` with `:43`. *Resolves:* AUD-10-03.
    *Umbrella:* frozen-spec-reconciliation. **S**
50. **[escalate] Remove the phantom `ClassificationRule`** from `architecture.md:107` and
    `classification-model.md:246`. *Resolves:* AUD-10-04.
    *Umbrella:* frozen-spec-reconciliation. **S**
51. **Fix the `servers.ssh_key` claim** in `ui-foundations.md`. *Resolves:* AUD-10-05.
    *Umbrella:* docs-drift. **S**
52. **Drop the `local-lvm` fallback sentence** in `.ai/rules/pages-servers.md:9`.
    *Resolves:* AUD-10-06. *Umbrella:* docs-drift. **S**
53. **Add `verification` to the Horizon queue lists**. *Resolves:* AUD-10-07.
    *Umbrella:* docs-drift. **S**
54. **[escalate, after #56] Extend the frozen `DiskLayoutAdvisory` field list** — add
    `host_script_content`/`guest_script_content`/`host_confirmed_at`, mark `script_content`
    legacy, and reconcile `script_path` per #56. *Depends-on:* #56 (script_path decision).
    *Resolves:* AUD-10-08. *Umbrella:* frozen-spec-reconciliation. **S**
55. **[escalate] Correct the `verification-model.md` "deferred" claim**.
    *Resolves:* AUD-10-09. *Umbrella:* frozen-spec-reconciliation. **S**
56. **Decide `disk_layout_advisories.script_path`** — drop the column (and fillable/factory)
    or wire it. *Resolves:* AUD-03-07. *Umbrella:* dead-columns. **S**
57. **Update `.ai/rules/general.md` (and `laravel.md`) to the Postgres reality**.
    *Resolves:* AUD-07-07. *Umbrella:* docs-drift. **S**
58. **Reword `domain.md` gap-fill phrasing**. *Resolves:* AUD-10-10. *Umbrella:* docs-drift. **S**

### Wave 6 — performance / indexes

59. **Fix the classifications page N+1** — read the eager-loaded collection (or eager-load a
    `latestClassification` relation); coordinate with #22. *Resolves:* AUD-11-04.
    *Umbrella:* performance. **M**
60. **Add `backupPlans.server.preferredBackupDestination`** to the plans-page `with()`.
    *Resolves:* AUD-11-05. *Umbrella:* performance. **S**
61. **Index `backups` (`plan_id` / `(plan_id, started_at)`)**. *Resolves:* AUD-11-06.
    *Umbrella:* performance. **S**
62. **Index `verification_runs` (`(server_id, kind, status, completed_at)`)**.
    *Resolves:* AUD-11-07. *Umbrella:* performance. **S**
63. **Index `classifications.storage_item_id`** (ideally `(storage_item_id, id)`).
    *Depends-on:* #59. *Resolves:* AUD-11-08. *Umbrella:* performance. **S**
64. **Replace the size-snapshot index with `(storage_item_id, recorded_at)`**.
    *Resolves:* AUD-11-09. *Umbrella:* performance. **S**
65. **Index `backup_plans.finalized_at`**. *Resolves:* AUD-11-10. *Umbrella:* performance. **S**
66. **Record (or unify) the boolean-column naming rule**. *Resolves:* AUD-11-11.
    *Umbrella:* schema-conventions. **M**
67. **Record (or unify) the index-naming convention**. *Resolves:* AUD-11-12.
    *Umbrella:* schema-conventions. **S**

### Wave 7 — use-or-drop / judgement calls (IDEA)

68. **Decide `alerts.context` fate** — render `contributions`/`threshold_pct` or stop
    writing/casting. *Resolves:* AUD-03-04. *Umbrella:* dead-columns. **M**
69. **Decide `laravel/chisel` fate** — add the CI script, move to require-dev, or drop it (and
    fix phase-15-cicd.md). *Resolves:* AUD-03-05. *Umbrella:* dead-config. **M**
70. **Move `concurrently` to devDependencies** (or drop). *Resolves:* AUD-03-06.
    *Umbrella:* dead-config. **S**
71. **Decide `audit_logs.resource_type`/`resource_id`** — use for filter/link or stop writing.
    *Resolves:* AUD-03-08. *Umbrella:* dead-columns. **M**
72. **Decide `backup_plan_items.classification_id`** — surface the source classification or
    drop the relation/column. *Resolves:* AUD-03-09. *Umbrella:* dead-columns. **M**
73. **Decide the five production-unused public methods** — delete or wire.
    *Resolves:* AUD-01-04. *Umbrella:* dead-code. **S**
74. **Reconcile `EnumCheckConstraints` with the migration's private copy** (or annotate).
    *Resolves:* AUD-01-05. *Umbrella:* dead-code. **M**
75. **Decide `UpdateBackupDestinationRequest` fate** (do with #15). *Resolves:* AUD-02-07.
    *Umbrella:* dead-code. **S**
76. **Track the 11 registered-but-unconsulted policies** before shipping routes that return
    them (coordinate with #11). *Resolves:* AUD-02-09. *Umbrella:* tenancy-gaps. **M**

**Suggested umbrellas (for filing):** `classification-core`, `queue-safety`, `tenancy-gaps`,
`execution-hardening`, `query-consolidation`, `dead-code`, `dead-config`, `dead-columns`,
`test-integrity`, `test-fixtures`, `docs-drift`, `frozen-spec-reconciliation`, `performance`,
`schema-conventions`, `residual-scaffold`.

---

## Cross-slice contradictions

Duplicates and relations are resolved here; every consolidated entry above cites all of its
AUD ids. No defect appears in two triage lists without the cross-reference noted below.

1. **Dead imports were found twice** — slice 01 (AUD-01-06, `app/`) and slice 02 (AUD-02-06,
   `resources/views/`). Same defect class; **merged into one IDEA entry** (AUD-01-06 +
   AUD-02-06) and one fix task (#15). No remaining duplication.

2. **"Registered-but-unconsulted" authorization appears twice, in two buckets** —
   AUD-01-02 (SHOULD-FIX: `BackupDestinationPolicy::viewAny` is a dead method) and AUD-02-09
   (IDEA: 11 policies registered but never consulted by production). AUD-02-09 itself names
   AUD-01-02 as the same shape/`depends-on`. **Kept separate** because the fixes differ
   (delete a method vs. track/document a set and gate future routes), and **cross-referenced**
   here and at tasks #11/#30.

3. **Latest-row semantics span two slices** — production AUD-04-02 (four divergent "latest
   plan" definitions) and AUD-04-08 (`task-014` helper bypassed) vs tests AUD-07-02
   (`RestoreTestRunner` nulls-last test never calls the runner) and AUD-07-04 (tiebreaker
   tested via SQL text). AUD-07-02's subject, `RestoreTestRunner.php:75-80`, is one of
   AUD-04-08's bypass sites, and AUD-07-04 exercises the same `latestBackup`/`backupCompletedScore`
   queries AUD-04-08 touches. **Not duplicates**, but the fixes overlap: consolidating the
   query (#21) makes the test drivable (#36). Recorded so the test tasks are not closed
   independently of the query task.

4. **One code location, three findings** — `latestClassificationFor()` at
   `resources/views/pages/classifications/⚡index.blade.php:720-723` is named by AUD-04-07
   (duplicated resolution logic), AUD-11-04 (N+1 re-query) and AUD-11-08 (missing index on
   `storage_item_id`). A single `ClassificationResolution` + eager-load change (#22/#59) can
   resolve the first two; the index (#63) is explicitly `depends-on` AUD-11-04. Cross-referenced
   so they are not treated as three unrelated fixes.

5. **shell-quoting / sweeper / poll cluster** — AUD-04-03 (`shellQuote` ×10), AUD-04-05
   (poll loops), AUD-04-06 (tree sweepers) and AUD-04-12 (line-trim idiom, `depends-on`
   AUD-04-05/06). AUD-04-06 shares AUD-04-03's `shellQuote`; the slice reports already
   cross-reference each other. Dependency order encoded as #19 → #24 → #25 → #26.

6. **Reaper heartbeat / restore budget** — AUD-04-04 (three reapers, verification arm keys
   `started_at`) and AUD-08-02 (`restore.max_run_seconds` only feeds the restore reaper) both
   describe the **B2E-2** verification-reaper logic from opposite ends. AUD-08-02 is
   `depends-on: B2E-2`; AUD-04-04's heartbeat fix (#23) is `depends-on` the budget decision
   (#8). Cross-referenced, not duplicated.

7. **Raw-error persistence, two sinks** — AUD-08-03 (SHOULD-FIX: `DatabaseDumpEngine`
   manifest reason) and AUD-08-05 (IDEA: `RunRestoreJob` `restores.error`) are the same
   "unscrubbed remote/exception text persisted" class as **B2E-14**. Slice 08 already records
   them as the same class at different sinks. **Merged into one fix task** (#5) while the
   triage buckets stay as the slices assigned them (one SHOULD-FIX, one IDEA).

8. **Boundary-validation siblings** — AUD-08-07 (`ssh_user` accepts `root`, slice 08/IDEA)
   and AUD-09-02 (`selectedPool` unvalidated, slice 09/SHOULD-FIX); slice 09 explicitly
   references AUD-08-07. Two distinct fields, same "unvalidated input admitted at the
   boundary" theme; tasks #9 and #4.

9. **restic fixture vocabulary spans four findings in slice 06** — AUD-06-01 (invented
   summary keys), AUD-06-02 (wrong `excludes`/`hosts` names), AUD-06-05 (fabricated message
   types) all live in `WireFixtures`/parser samples; AUD-06-04 is the manifest-side
   counterpart (wire key `total_files_processed` asserted as a manifest key). Note explicitly
   that **AUD-06-01 and AUD-06-04 are not contradictory**: `total_files_processed` *is* a real
   restic wire field (AUD-06-01) and *is not* a manifest key (AUD-06-04); the render is
   `total_files` (`BackupRunner.php:145`). Tasks #32, #34, #45.

10. **Rules drift filed in two slices** — AUD-07-07 (`.ai/rules/general.md:45,66-70` and
    `.ai/rules/laravel.md:36-38` still teach SQLite-era non-observable patterns) was filed in
    the test-quality slice but belongs to the AUD-10 docs/rules family, and it is the stated
    root cause of AUD-07-02/AUD-07-04. It also intersects AUD-01-05 (`.ai/rules/laravel.md`
    documents `EnumCheckConstraints`'s SQLite table-rebuild branch). Task #57; cross-referenced
    at #36/#38 and #74.

11. **Fix-level contradiction — `script_path` vs the frozen `DiskLayoutAdvisory` block.**
    AUD-03-07 (IDEA) proposes **dropping** `disk_layout_advisories.script_path`, while
    AUD-10-08 (SHOULD-FIX, escalate) proposes extending the frozen field list at
    `docs/architecture.md:144`, which still names `script_path / script_content`. Applied
    independently, the frozen doc would list a column that AUD-03-07 removed. **Sequence:
    decide `script_path`'s fate (#56) before wording AUD-10-08 (#54)** — hence
    `depends-on: #56` in task #54. This is the only point where two slices' proposed fixes
    can conflict.

12. **`ClassificationRule` reference is a doc-side echo, not a duplicate** — AUD-10-04
    (frozen docs name the removed model) references the same absence slice 01 lists as
    already-tracked (`01-…:65`, phase-16 "Can defer"). The doc reference is the new finding;
    the model/factory absence is not re-reported. Task #50.

13. **`EnumCheckConstraints` duplication is explicitly not re-reported by slice 11** —
    AUD-11-12 (index naming) states its point is unrelated to AUD-01-05. Kept distinct;
    tasks #74 and #67 respectively.

14. **`UpdateBackupDestinationRequest` coupling** — AUD-02-06 lists the page's unused
    `use App\Http\Requests\UpdateBackupDestinationRequest;` as a dead import, and AUD-02-07
    reports the class as test-only. If #75 deletes the class, #15's import removal is forced;
    do #15 and #75 together. Cross-referenced.

15. **No factual contradictions were found between slices beyond #11.** In particular the
    AUD-04-04 reaper description (`reap_threshold_seconds ?? max_run_seconds`) and AUD-08-02
    (`restore.max_run_seconds` read only by the restore reaper) agree; the counts and the
    classification-page facts cited by AUD-04-07 and AUD-11-04 agree (both concern the same
    re-querying `latestClassificationFor()`).
