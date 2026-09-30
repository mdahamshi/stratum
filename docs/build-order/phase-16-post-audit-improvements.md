## 16 — Post-audit improvements (2026-09-28 deep audit)

Source: full post-Phase-13 repository audit (2026-09-28). Items are deduped
against gap round 8 (GF-25a–f, GF-26 — commit d242aeb): GF-25c already closes the
dispatch-time duplicate-run window, and GF-25b/d surface `manifest['error']`
tails in email/UI, which makes **16a a hard prerequisite** — redact before those
tails are persisted, not after they are displayed.

Relationship to phase 14: this phase *is* the concrete output the 14a/14c audits
would have produced (spec drift, security hot-spots), so its findings lists need
not re-derive them. Note for 14c: its headline item "backup-destination
credentials stored plaintext" is already resolved — encrypted casts
(`BackupDestination.php:79-81`, `UserSshKey.php:52`) + backfill migration
`2026_09_15_034019_encrypt_backup_destination_credentials.php`. Do not re-do it.

### Must fix before real-world testing

- [x] **16a — Secret redaction in SSH exceptions and persistence sinks.**
      `SshConnection::exec()` (:162-194) embeds the full command string into
      `TimeoutException`/`ConnectionException` messages; restic/dump commands
      carry `-e 'RESTIC_PASSWORD=…'` / `-e 'PGPASSWORD=…'` / AWS/B2 keys
      (`ResticWrapper::buildResticCommand` :344-358; `DatabaseDumpEngine` :170/:199).
      Those messages are persisted by `BackupRunner.php:161` (`Backup.manifest.error`),
      `RunBackupPlanJob.php:61` + `:73`, `RestoreRunner.php:145` (`Restore.error`),
      `RestoreTestRunner.php:129` (`VerificationRun.results`), and reach
      `servers.last_scan_error` + `failed_jobs.exception`. Fix: redact the command
      payload at the `SshConnection` throw sites (fingerprint/first-N-chars only)
      and scrub `-e`/`--password` segments in `ResticJsonParser::tailErrorOutput`
      so already-stored tails are safe. Test required: leak-regression test
      asserting `RESTIC_PASSWORD`/`PGPASSWORD`/`AWS_SECRET_ACCESS_KEY` substrings
      never appear in `manifest`, `Restore.error`, `VerificationRun.results`, or logs.
      **Blocks GF-25b/25d going live.**
- [x] **16b — Fail-closed plan build for unclassified items.**
      `BackupPlanBuilder::build()` (:81-83) silently skips non-stale `StorageItem`s
      with no Classification row; the plans-page rebuild (`⚡index.blade.php:328`)
      calls `build()` directly with no classification pass. Result: a newly
      discovered path vanishes from the plan with no ASK block — silent backup
      omission. Fix: throw (or set `blocked_reason`) when any non-stale item lacks
      a latest classification, or run classification inline in the builder.
      Test required: item without classification → plan must not finalize.
- [x] **16c — Restore-page ownership scoping (read-side IDOR).**
      `pages/restores/⚡create.blade.php` — `backups()` (:73-79),
      `recentRestores()` (:176-181), `serverHasActiveRestore()` (:157-162) query
      only by the public `serverId` Livewire prop: cross-user exposure of
      snapshot IDs, manifests, target paths, error text. Write actions are safe
      (they resolve through `$this->servers`). Fix: scope all three computeds to
      owned servers. Test required: non-owner serverId → empty results.
- [x] **16n — Orphan reaper must also reap stale QUEUED rows.**
      The reaper (`BackupRunner.php:57-77`) force-fails RUNNING rows older than
      `max_run_seconds` before the D6 guard, but a stranded QUEUED row (job lost to a
      Horizon restart) blocks the plan forever — the reaper never touches QUEUED, and
      `CreateBackupJob`'s once-per-day guard counts QUEUED rows created today. Fix
      (`docs/adr/0001` decision 3): the same sweep also force-fails QUEUED rows older
      than `max_run_seconds` with a distinct manifest error
      (`queued run never picked up — reaped`). Test required: stale QUEUED row → FAILED
      with that error and a new run starts; young QUEUED row still blocks.
- [x] **16d — `RunBackupPlanJob` must only fail its own row.**
      The catch (:54-67) flips **any** RUNNING `Backup` for `(server, destination)`
      to FAILED — with GF-25c's QUEUED row at dispatch, a concurrent/manual run's
      live row can be killed by a second job's failure. Fix: the runner passes the
      specific `Backup` id it created/adopted; the catch touches only that row.
      Test required: two concurrent runs, one fails → only its own row flips.
- [x] **16e — Symlink-safe file-type probe (false NOT_BACKABLE).**
      `StorageDiscoveryService::batchFileTypes()` (:850) marks
      `is_not_backable = $type !== 'directory'` from `stat -c '%F'`, which does
      not dereference: a symlinked bind source → `symbolic link` → EXCLUDED at
      EXPLICIT tier with a misstating reason. Fix: resolve with `readlink -f`
      (or `stat -L`) before the directory test. Test required: symlinked bind
      source whose target is a directory → `is_not_backable === false`.

### Should fix before beta

- [x] **16f — Phase-13 metric correctness: UNKNOWN rate must read current state.**
      Classification rows are append-only (`ClassificationRunner` — one fresh row
      per item per run), but `MetricsCollector::collect()` (:47-49, :93-98) counts
      **all rows ever** for `classified_items`/`unknown_items` — resolving an
      UNKNOWN can never lower the dashboard rate, and every re-run inflates it.
      Fix: latest-classification-per-non-stale-item basis (or reuse
      `PlanDiffService::unknownPileOverTime()`). Also de-duplicate the
      cumulative-snapshot sums for restore/verification rates
      (`⚡index.blade.php:115-118, :132-135`). Test required: resolve an UNKNOWN →
      next snapshot's rate drops.
- [x] **16g — Recovery Score: verify snapshot content, not plan state.**
      `RecoveryScoreCalculator` — `persistentVolumesScore` (:62-84) checks plan
      `included`, `derivedExcludedScore` (:86-102) plan inclusion, `dbDumpIntegrityScore`
      (:35-60) manifest status; spec §2 says "present in snapshot" / "restic
      checksum verified". Fix: verify included paths exist in `snapshotPaths()`
      and dumps exist in the snapshot (cheap `restic ls` during scoring or at
      backup completion). Test required: REQUIRED path missing from snapshot →
      persistent score 0.
- [x] **16h — Retry semantics for failed scheduled backups.**
      `CreateBackupJob::alreadyRanToday` (:107-115) counts FAILED rows → one
      transient failure = 24 h unprotected. Shipped (str-143): the once-per-day guard
      blocks on success-or-in-flight only — a COMPLETED **or RUNNING** row started
      today blocks, a QUEUED row created today blocks, a FAILED row does not (the
      next scheduler tick retries it; the every-minute scheduler makes a
      persistently failing plan re-dispatch each minute — notification throttle is
      open follow-up). A COMPLETED-only guard alone was reviewed and rejected: a
      RUNNING row that stops blocking lets mid-run ticks create a phantom QUEUED row
      that blocks the rest of the day (review round 2, empirically demonstrated).
      Test: FAILED backup this morning → scheduled run retried today; COMPLETED and
      RUNNING still block.
- [x] **16i — Restore/scratch data cleanup + scratch isolation.** (str-144)
      Shipped: `RestoreTestRunner`'s shared `finally` removes the scratch tree on
      every terminal path (PASSED deletes; FAILED kept per
      `restore.scratch_failed_retention_days`, reaped by the new
      `ScratchRetentionSweeper`); scratch container boots with `--network none`
      + memory/CPU caps from `config/restore.php` (regex-validated,
      safe-default fallback); disk-space guard (`df -Pk` parsed Laravel-side)
      aborts verification before restore when manifest size + floor don't fit.
      Review caught and fixed a path conflation that deleted the server root.
- [x] **16i2 — RestoreRunner must remove the partial restored tree on FAILED.** (str-145)
      Shipped: shared `RestoreTreeRetention` (one knob, `RestoreTreeKind`
      decides) removes the partial target tree on FAILED — it can never be
      delivered; a COMPLETED restore keeps its tree (the delivered data);
      16i's scratch teardown delegates to the same policy.
- [x] **16j — Discovery failure surfacing.** (str-146)
      Shipped: a failed `docker ps -q` raises `DiscoveryFailedException` —
      `ServerDiscoveryJob` maps it to the same FAILED + `last_scan_error` state
      the host-key/auth failures use (items untouched); a failed `docker
      inspect` aborts the run before any stale marking (logged at warning).
      Only an empty-but-successful `docker ps -q` stales the fleet. The
      ps-raise/inspect-abort asymmetry is deliberate, recorded in
      `.ai/rules/storage-discovery.md`. Test: daemon-down → FAILED scan,
      items untouched; inspect-failure → no mass-stale.
- [x] **16k — Destination delete pre-check.** (str-147)
      Shipped: the delete action pre-checks referencing backups (correct
      `destination_id` FK — `BackupDestination::backups()`'s guessed
      `backup_destination_id` never existed, fixed en route) and blocks with a
      danger toast (count phrase + most-recent summary) audited as FAILURE; the
      destination survives; unused destinations still delete. Most-recent
      selection orders `started_at desc nulls last` (QUEUED rows have NULL
      `started_at` — Postgres sorts them first). Flagged for its own task:
      user deletion cascades destinations but restricts on backups — same
      FK-500 class one level up.
- [x] **16l — Job-outcome audit entries.** (str-148)
      Shipped: `backup.run`/`restore.run`/`verification.run` audit rows written
      beside every status write in the three runners (owner attribution explicit;
      failure context = the same redacted tail the FAILED row stores, pinned as a
      fifth leak sink). Plan finalization was ALREADY audited
      (`PLAN_FINALIZE`, all three outcomes pinned by
      `PlanFinalizationScreenTest`) — left alone to avoid double rows; the
      spec's "unaudited" premise was wrong. Review fixes: the
      verification-FAILED job arm (`RunVerificationNowJob`) now audits beside
      its status flip, and the "exactly one row per run" claims were corrected
      to "one row per status write". Orphan-sweep reaps are deliberately not
      audited (other runs' outcomes).
- [x] **16m — Schema hygiene migration (Postgres-ready, pairs with 15a).** (str-149)
      Shipped: one migration — DB CHECK constraints on the domain enum columns
      (values read from the PHP enums at migration time; `data_nature`/`tier`
      stay separate; a future enum case addition needs a new migration),
      the four missing FK indexes, and `restores.backup_id` +
      `alerts.storage_item_id` → `restrictOnDelete`. SQLite path rebuilds
      tables from live `sqlite_master` DDL (pragma foreign_keys off/on +
      `foreign_key_check`); Postgres/MySQL use ADD/DROP CONSTRAINT. No
      reachable code path deletes the restricted parents today (only snapshot
      pruning deletes rows); user deletion was already FK-broken pre-16m
      (16k flag).

### Can defer

- **Dump-command quoting** — `DatabaseDumpEngine` :176/:204 interpolate
  `credentials['host'/'user'/'database']` unquoted inside the `sh -c` string
  (self-scope, server-fact input; breaks on names with spaces/metacharacters).
- **Docker-label normalization** — `ExplicitMetadataMatcher` matches label values
  raw/case-sensitively while file declarations are `strtolower(trim())`-normalized.
- **Retention sweep continue-on-error** — `CleanupOldBackupsJob::cleanupDestination`
  (:107-114) rethrows inside the loops; one locked/failing repo aborts the rest of
  the day's sweep, and `forget --prune` (exclusive lock) races running backups.
- **No-HEALTHCHECK verified restore** — `RestoreTestRunner::pollHealth` can only
  pass `healthy` or exit-0 containers; long-running apps without HEALTHCHECK
  time out → Recovery Score staleness-capped at 50 for most real hosts. Needs a
  product decision (e.g. accept "running & serving" after N seconds).
- **STALE-advisory scoring** — `restoreSafetyScore()`/`hasEscalatedAdvisory()`
  match any advisory regardless of status; `handleRestoreSafety` takes an
  unordered `->first()`.
- **Dead code / drift** — unused `app/Models/ClassificationRule.php` + factory;
  ignored per-rule `reason` fields in `config/classification_rules.php`;
  curated corpus 18 apps vs the "~25" claims (dev-infra category missing);
  `mount_scope` as bare string; `Restore::$fillable` `target_path` narrowing.
