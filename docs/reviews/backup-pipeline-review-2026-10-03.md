# Backup Pipeline Review — 2026-10-03

Part A of the phase-18 verification effort. Sections 1–4 and 6–10 are written here;
section 5 is reserved for the p18b scenario suite.

---

## 1. Executive summary

### Strongest areas

- **The redaction discipline is real and holds up.** Every credential in the backup
  and restore paths is passed as `-e KEY='value'` (`ResticWrapper.php:369-370`,
  `DatabaseDumpEngine.php:204-208, 237-241`) and every one of those shapes is masked by
  `CommandRedactor::redact()` at the source seam in `SshConnection::exec()`
  (`SshConnection.php:163-165`), exactly as ADR 0001 decision 4 requires. The repository
  URL carries no credentials — S3/B2 credentials go through `AWS_*` / `B2_*` env vars
  (`ResticRepository.php:118-136`), not URL userinfo. I went looking for a leak and did
  not find a reachable one (see section 10).
- **Atomic in-flight guards landed.** Partial unique indexes for the QUEUED/RUNNING
  guard now exist (`2026_10_02_000002_partial_unique_indexes_in_flight_guards.php`),
  closing P2-6's check-then-act window rather than narrowing it.
- **The once-per-day timezone math is correct.** Window boundaries are derived in the
  plan timezone and converted to UTC before the DB comparison, on both arms
  (`CreateBackupJob.php:146-147`).
- **Restore never lands in place**, the scratch network/memory/CPU caps are real, and
  the restore-target sweeper walks only direct children of `base_dir/{server}` and
  skips in-flight-owned trees.
- **Verification is no longer a dead queue** — supervisors consume `verification`
  and the scheduled creation jobs dispatch.

### The findings that matter most

1. **B2E-1 [P0] — A failed database detection is recorded as "this host has no
   databases", and the Recovery Score rewards it.** `detectDatabases()` returns `[]`
   when `docker ps -q` fails *or* when `docker inspect` fails
   (`BackupRunner.php:381-382, 393`). The all-dumps-failed guard only fires when the
   list is non-empty (`:116-121`). A daemon restart or a docker-group permission
   problem therefore produces a **COMPLETED backup with zero database dumps** — and
   `dbDumpIntegrityScore()` treats empty dumps as "not applicable", folding the 20
   points into the restore component (`RecoveryScoreCalculator.php:51-55, 349-353`).
   A host with a live Postgres that Stratum could not see can score 100/100.
2. **B2E-2 [P1] — The verification reaper force-fails live restore-test runs.**
   It keys on `started_at` with a threshold equal to the job timeout
   (`StaleInFlightVerificationReaper.php:55-56, 61`), `RunVerificationJob::$timeout`
   is 7200 (`:48`), the restic restore poll budget is 7200
   (`ResticWrapper.php:392`) and the health poll adds 300 more
   (`config/verification.php:32`) — 7500s of work inside a 7200s job, with no
   heartbeat anywhere in `RestoreTestRunner`. This directly falsifies the premise
   recorded in `docs/build-order/phase-17-engineering-review-remediation.md:160-166`
   ("`started_at` arm, safe under the new hard `$timeout`s").
3. **B2E-3 [P1] — A stranded same-plan QUEUED row silently costs a whole day of
   backups.** The once-per-day guard returns at `CreateBackupJob.php:168` *before* the
   orphan reaper at `:214`, and those are one of only two reaper call sites in the
   codebase. The code comments at `:136-137` already name the symptom ("unreapable …
   this tick reaches neither") — the reap was simply placed where the guard can never
   reach it. No scheduled reaper job exists to compensate.
4. **B2E-4 [P1] — Disabling the schedule on the current plan does not stop the old
   plan.** `schedule_enabled` is filtered in SQL (`:81`) *before* the newest-plan
   `groupBy` runs in PHP (`:94-103`), so a paused newest plan drops out of the query
   and a superseded `schedule_enabled=true` plan wins the group and keeps dispatching.
   This inverts the stated intent of 17f.
5. **B2E-5 [P1] — The Recovery Score can assert that derived data was excluded when
   it is in the snapshot.** `derivedExcludedScore()` compares path *roots*
   (`RecoveryScoreCalculator.php:149-166`). A DERIVED `/srv/app/cache` nested under an
   included PERSISTENT `/srv/app` is inside the snapshot but absent from the root list,
   so it earns the full 10 points for "correctly excluded". This is a false
   data-hygiene claim, the worst class of bug in this product.

### What remains unknown

- **Real SSH was never exercised.** Every remote command was read, not run. Anything
  depending on real host output (restic 0.18 message shapes, `docker inspect`
  behaviour under load, sudoers scoping) is unverified.
- **No Horizon SIGKILL was observed.** The budget findings (B2E-2, and the P2-3
  reconciliation) are arithmetic over configured values, not observed kills.
- **Postgres-specific behaviour was not exercised** — no live Postgres, so B2E-8
  (`*_FILE` secrets) is reasoned from container-env conventions, not observed.
- **No remote Docker.** Docker 28.3.3 and restic 0.18.1 exist on the *review* host,
  but the pipeline's targets were never contacted, so no wire contract was
  differentially tested against a remote daemon.
- **Tier B (live local run) is built but could NOT execute on this host — p18c.**
  Docker *is* usable here (28.3.3, `overlay2`, reachable, `postgres:16-alpine` /
  `restic/restic` / `adobe/s3mock` / `coollabsio/maxio` all present), and the harness
  (`tests/Support/E2E/{LocalDockerExecutor,LiveStack,LiveRun}.php` +
  `tests/Feature/E2E/BackupPipelineLiveE2ETest.php`, group `e2e-live`) brings the
  stack up and seeds a real Postgres. The five live scenarios **skip with a reason**,
  and the reason is not environmental trivia: `ResticRepository::buildS3RepositoryUrl()`
  strips any scheme from the configured endpoint
  (`app/Services/Backup/ResticRepository.php:78-80`), so restic only ever receives a
  scheme-less `s3:host:port/bucket` and **upgrades it to HTTPS** — and no S3 server
  available on this host can serve HTTPS in a form restic accepts (`adobe/s3mock`
  answers `restic init` with `client.BucketExists: The specified key does not exist`;
  `coollabsio/maxio`, the only MinIO-class image present, has no TLS support at all;
  `minio/minio` and `garagehq/garage` cannot be pulled from this registry). What
  *was* proved, mechanically, is **B2E-18**: the same two-hour wait Part A could only
  predict from reading `max_run_seconds`. Everything else in this list therefore still
  holds — in particular, **no live Postgres ran the pipeline**, so Postgres-specific
  behaviour (B2E-8's `*_FILE` secrets, dump fidelity) remains reasoned, not observed.
  The full runbook, including the TLS-front recipe that got as far as a working
  `restic cat config`, is in section 5.
- Two prior items are `COULD-NOT-VERIFY` because the code they concern is not
  reachable from any live path (see section 3).

---

## 2. Method and environment

| Item | Value |
| --- | --- |
| PHP binary | `/home/mohammad/.config/herd-lite/bin/php` |
| PHP version | 8.5.0 (cli), built Nov 20 2025, NTS x86_64-linux-musl-gcc |
| Composer platform requirement | `"php": "^8.5"` |
| Docker (review host only) | version 28.3.3, build 980b856, driver `overlay2` — **usable, and used by p18c**: Tier B brought up real containers here, but the `e2e-live` scenarios skip (see section 5 and B2E-18) |
| restic (review host only) | 0.18.1 — **exercised** by p18c (`restic cat config` / `init` were run directly against the throwaway stack, both from PHP and from the host binary) |
| ssh binary | present — **never invoked**; no SSH session was established to any host |
| Baseline commit reviewed | `6a86369f5ad0b7cefc19b84b8197ef9bb435d63a` |
| Working tree at start | **clean** (`git status --porcelain` empty) |
| `git rev-parse HEAD` observed at start | `61cb59c857dcc6da8be8ebdeee5f6de692a869dc` (Part A) / **`d509d5f13884d9df0755b6fe83c82c07622e6b19`** (p18c re-run, after `8fcb245` p18b) |
| Delta between the two | one commit, a generated `chore(graphify)` artifact refresh; **no `app/`, `config/`, `database/`, `resources/` or `routes/` change** between them, so all line citations below are identical at either SHA |

Recorded baseline per the task contract: working tree clean at `6a86369…`. The
one-commit offset is disclosed rather than silently reconciled because it is a
generated-artifact commit, not a code change.

### Method

Static read of the live tree, cross-checked against the frozen specs and the ADRs:

- **Wire contracts** (prompt §1): for every remote command the pipeline issues, the
  code's parse assumption was compared against what Docker/restic/GNU coreutils
  actually emit. Command inventory: `docker ps -q` (`BackupRunner.php:379`), 
  `docker inspect --format '{{json .}}'` (`:385-387`), restic `backup` in an ephemeral
  container (`ResticWrapper.php:369-370`), restic `snapshots --json` (`:198`), restic
  `restore` (`:250`), `docker run` for pg_dump/mysqldump sidecars
  (`DatabaseDumpEngine.php:198-215, 231-248`), scratch-container `docker run` + health
  inspect (`RestoreTestRunner.php:137-142, 369-380`).
- **Prior findings** were treated as leads only; every FIXED annotation in
  `docs/engineering-review-2026-10-02.md` was re-verified against live code. Two
  prior "FIXED" claims did not survive (P1-8, P2-3) and one prior claim in the phase-17
  doc is arithmetically false (17k's verification reaper — see B2E-2).
- **Reconciliation** used the vocabulary VERIFIED-FIXED / PARTIALLY-FIXED / STILL-OPEN /
  REGRESSED / COULD-NOT-VERIFY, each with live `file:line` evidence.
- **Migration/index inventory** was taken from the whole `database/migrations/`
  directory, not just the create migrations, because `harden_domain_schema` adds
  indexes later and a create-migration-only reading would have produced a false
  "no indexes" finding.

### Gates

Full deck run against this tree, round 7 (`rounds/7/gates.json`):

| Gate | Exit | Duration |
| --- | --- | --- |
| pint | 0 | ~1s |
| phpstan | 0 | ~6s |
| pest | **1** | ~448s — 1711 tests, 1709 passed, 6611 assertions, **2 failed** |

The two failures are both in `tests/Feature/Auth/RegistrationTest.php`, are unrelated to
the backup pipeline, and are **pre-existing**: reproduced on a fully clean tree with this
report file removed. Root cause is the one-line config regression `18eb1dc` (2026-10-03),
which re-enabled Fortify registration without updating the p12 guard tests it orphaned.
Full analysis in section 7. `pint` and `phpstan` being green is the meaningful signal
here: this review adds a single markdown file, so a clean static-analysis and formatting
result confirms nothing under `app/`, `config/`, `database/`, `resources/` or `routes/`
was touched.

Full command and output: `~/opencode/tasks/stratum/str-176/report.md`.

---

## 3. Prior-finding reconciliation

### P0

| ID | Finding | Status | Evidence |
| --- | --- | --- | --- |
| P0-1 | Client-controlled `$field` mass-assignment bypasses plan finalization gates | **VERIFIED-FIXED** | `resources/views/pages/plans/⚡index.blade.php:427-432` rejects any field outside `['schedule_enabled','schedule_cron','schedule_timezone']`; only those three are bound in the template (`:831, 844, 857, 879`) |
| P0-2 | Database detection never succeeds; backups report COMPLETED with zero DB dumps | **PARTIALLY-FIXED** | Command shape fixed: `docker ps -q` + split-on-whitespace (`BackupRunner.php:375-387`). But `if ($psResult->failed() \|\| trim($stdout)==='') return []` (`:381-382`) and `if ($inspectResult->failed()) return []` (`:393`) make a *failed* detection indistinguishable from *no databases*. The all-failed guard only fires on a non-empty list (`:116-121`), so the reported symptom — COMPLETED with zero dumps — still occurs, now also silently scoring as "no DB". Tracked as **B2E-1** |

### P1

| ID | Finding | Status | Evidence |
| --- | --- | --- | --- |
| P1-1 | On-demand verification did not run end-to-end | **VERIFIED-FIXED** | `RunVerificationNowJob` wired through a `verification` supervisor; `config/horizon.php` backup block consumes the queue; `tests/Feature/Verification/RunVerificationNowJobTest.php` covers dispatch |
| P1-2 | Scheduled verification did not run end-to-end | **VERIFIED-FIXED** | `CreateIntegrityVerificationRunsJob` / `CreateRestoreTestVerificationRunsJob` scheduled (`bootstrap/app.php:38, 44`) and covered by `tests/Unit/Jobs/VerificationRunsJobsTest.php` |
| P1-3 | Signal-killed remote command recorded as exit 0 | **VERIFIED-FIXED** | `SshConnection.php:174` — `getExitStatus() ?? -1`, so a null status can never read as success; timeouts raise on the redacted command (`:177`, `:205`) |
| P1-4 | Dump sidecar had no `--network`, and network skip logic inverted | **VERIFIED-FIXED** | `--network container:{$db['container_id']}` with connect-to-`127.0.0.1` (`DatabaseDumpEngine.php:211-213`) |
| P1-5 | Same-image containers collided; one dump overwrote the other | **VERIFIED-FIXED** | Dump filenames are container-named (`DatabaseDumpEngine.php:198-215`, `:231-248`) and the manifest records one entry per container |
| P1-6 | Shell injection into `sh -c` target container environment | **VERIFIED-FIXED** | All interpolated values pass through `shellQuote()` — dump target, credentials, user, database (`DatabaseDumpEngine.php:203, 205, 214-215`) |
| P1-7 | Orphan reaper can force-fail a live run; guard admits a second concurrent run | **VERIFIED-FIXED** (backup) / **STILL-OPEN** (verification) | Backup: RUNNING arm keys on heartbeat `updated_at` (`StaleInFlightBackupReaper.php:59-66`) and the runner heartbeats every poll iteration (`ResticWrapper.php:381-382`). Verification: still keys on `started_at` with no heartbeat at all — see **B2E-2** |
| P1-8 | Scheduler dispatches every finalized plan, not the latest | **PARTIALLY-FIXED** | Newest-plan grouping exists (`CreateBackupJob.php:94-103`), but `schedule_enabled` is filtered in SQL at `:81` *before* the grouping, so a paused newest plan loses to a superseded enabled one — see **B2E-4** |
| P1-9 | Restore/verification never inherited ADR 0001's orphan-row lessons | **VERIFIED-FIXED** with one arithmetic gap | `StaleInFlightRestoreReaper` (heartbeat `updated_at` RUNNING arm, `created_at` QUEUED arm, `executingOn()` scope) wired before the guard at `RunRestoreJob`, `RunMigrationJob` guard 7 and both wizard sites; `RestoreTreeSweeper` + `SweepRestoreTreesJob` (`bootstrap/app.php:53`); explicit `$timeout`/`$tries` on all job classes (`RunRestoreJob.php:29,32`, `RunBackupPlanJob.php:41,44`, `RunVerificationJob.php:45,48`, `CreateBackupJob.php:41,44`); wizard creates at dispatch. The **verification** reaper was deliberately left on `started_at` and is unsafe — **B2E-2**. The ADR amendment named as a residual in the phase doc is still unwritten |

### P2

| ID | Finding | Status | Evidence |
| --- | --- | --- | --- |
| P2-1 | Included REQUIRED items with null `host_path` silently dropped | **STILL-OPEN** | `BackupRunner::getIncludedPaths()` `:340-348` maps `storageItem?->host_path` and filters nulls out; a REQUIRED item with no path is invisible to both the run and the plan diff |
| P2-2 | Docker daemon restart mid-poll read as "container exited" | **STILL-OPEN** | `ResticWrapper::pollContainer()` `:389-397` — an empty/unparseable inspect result yields `running: false`, after which teardown issues `docker logs` + `docker rm -f`. Contrast `StorageDiscoveryService.php:187-195`, which correctly refuses to read a failed `docker ps -q` as an empty host. Tracked as **B2E-9** |
| P2-3 | Total run budget exceeds the Horizon worker timeout | **PARTIALLY-FIXED** | The *reaper* half was fixed (heartbeat, 17j). The *budget* half was not: `RunBackupPlanJob::$timeout = 7200` (`:41`) while the runner performs dumps (`:114`) and *then* a restic poll budgeted at `backup.max_run_seconds = 7200` (`:133`, `ResticWrapper.php:392`) — sum > timeout, so a slow backup is SIGKILLed with the row left RUNNING. Same arithmetic breaks verification (**B2E-2**) |
| P2-4 | Once-per-day guard compared UTC timestamps to plan-timezone boundaries | **VERIFIED-FIXED** | Boundaries derived in plan tz then converted to UTC, both arms (`CreateBackupJob.php:146-147`); `Asia/Jerusalem` + `America/Los_Angeles` matrix tests |
| P2-5 | `CronSchedule::nextRun()` did not catch `getNextRunDate()` overflow | **VERIFIED-FIXED** | The throw is wrapped in the same `\Throwable` catch as the factory call; warning logged, that plan skipped, later users still scheduled (`CreateBackupJob.php:115-123`) |
| P2-6 | One-in-flight guard non-atomic (check-then-act) | **VERIFIED-FIXED** | Partial unique indexes on the exact guard columns, per driver (`2026_10_02_000002`); `UniqueConstraintViolationException` caught at the create sites (`CreateBackupJob.php:221`) |
| P2-7 | Host key verified only after the private key was offered | **STILL-OPEN** (design-accepted) | `SshServerExecutor.php:62-70` — `authPublicKey()` precedes `verifyHostKey()`; phpseclib4 has no KEX-time gate. Inherent to the library; unchanged by phase 17 |
| P2-8 | No output size cap on remote output | **STILL-OPEN** | `SshConnection::exec()` still buffers full stdout (`SshConnection.php:163-215`); `StorageDiscoveryService.php:147`'s `find -printf` remains unbounded, amplified by 17d's move to one `docker inspect` per *all* running containers (`BackupRunner.php:385-387`) rather than per application |
| P2-9 | `CollectStorageMeasurementsJob` unbounded SSH fan-out under a 60s supervisor | **PARTIALLY-FIXED** | 17k added explicit `$timeout`/`$tries` to all job classes, so the job is now bounded rather than silently killed — but the fan-out itself (all users × servers × multi-command SSH, `bootstrap/app.php:41`) is unchanged, and a 60s budget for that work is still the wrong shape. `CreateBackupJob.php:41` carries the same `$timeout = 60` over its all-users loop (**B2E-12**) |
| P2-10 | Scheduler uses no `withoutOverlapping` / `onOneServer` | **STILL-OPEN** | `bootstrap/app.php:33-53` — six scheduled jobs, none protected. Overlapping `CreateBackupJob` ticks still rely on the partial unique index rather than overlap exclusion |
| P2-11 | Audit log globally unscoped; "owner" = lowest user id | **PARTIALLY-FIXED** | 17g scoped the audit log per tenant (`⚡audit-log.blade.php`), and `audit_logs` has `(user_id, created_at)` + `action` indexes (`2026_09_16_020416`). `User::isOwner()`'s SaaS-wide `min('id')` remains, as the phase doc explicitly left it |
| P2-12 | Manual-restore concurrency guard is UI-only and wrongly scoped | **VERIFIED-FIXED** | `Restore::scopeExecutingOn()` (`Restore.php:71-80`) matches `target_server_id` **or** `server_id` when null, and is called at the reaper (`:64, 84`), the tree sweeper (`:63`), `RunMigrationJob` guard 7 (`:114`), the migration wizard (`⚡migrate.blade.php:220`) and the restore wizard (`⚡create.blade.php:160, 201`). The guard is re-checked **in-job** at dispatch, not only in the UI: `RunRestoreJob.php:46-48` (QUEUED-only adoption), `:56-60` (reaper before the guard), `:62-72` (partial-unique-index race catch). The wizard creates at dispatch (`⚡create.blade.php:213-217`), so an abandoned modal leaves zero rows. `RestoreRaceConditionTest.php` covers the race |
| P2-13 | `target_path` consumed as `--target` and `rm -rf` with no `base_dir` assertion | **STILL-OPEN** (hardening gap) | `Restore::$fillable` still lists `target_path`, `status`, `error` (`Restore.php:29-40`); `RestoreRunner` uses the field verbatim. No live client path reaches a dynamic `update()` (verified: the only dynamic-write call sites are the fixed literal arrays in the runners/jobs), so this remains defense-in-depth rather than an open injection |
| P2-14 | Restore-safety advisory selection is nondeterministic and ignores STALE | **STILL-OPEN** | `RecoveryScoreCalculator.php:177-181` and `RestoreTestRunner.php:459+` still use `->first()` with no `orderBy` and no status filter; `hasEscalatedAdvisory()` `:363-369` uses `->exists()` over all advisories. A STALE advisory's old PASSED result keeps crediting the 10-point component |
| P2-15 | `ConnectionProbe` treats failed `lsblk`/`df`/`findmnt` as an empty layout | **PARTIALLY-FIXED** | 2026-10-31: findmnt is now fail-closed — `ConnectionProbe.php` throws `ConnectionProbeFailedException` when `findmnt -J` fails or yields an empty filesystems table, so shared mounts are never silently classified `local`; `ServerDiscoveryJob` catches it and marks the server FAILED with a message naming findmnt/util-linux, and discovery/planning do not run. lsblk/df tolerance unchanged (only findmnt aborts the probe) |
| P2-16 | Server hostname has zero network-shape validation | **STILL-OPEN** (acknowledged as inherent) | `StoreServerRequest.php:63-66` validates `hostname` as a plain string; no private/link-local/loopback guard |
| P2-17 | Server deletion may fail on Postgres via restrict/cascade ordering | **STILL-OPEN** | `restores.backup_id` is `restrict` (`harden_domain_schema.php`) while `backups`/`restores` still cascade from `servers`; ordering is unaddressed |
| P2-18 | Notification failure on the success path flips COMPLETED → FAILED | **STILL-OPEN** | `BackupRunner.php:152-153` writes COMPLETED, then the skipped-dump notification is sent at `:174-182` **inside the same `try`** — a mailer exception still rewrites the row to FAILED and records a failure audit entry for a backup that exists in the repository |
| P2-19 | `forget --prune` has no in-flight coordination; one failure aborts the loop | **STILL-OPEN** | `CleanupOldBackupsJob.php:113-119` still re-throws on the first locked repository, so one long-running backup blocks retention for every other server on that destination |

### Phase-17 items (17a–17m)

| Item | Status | Evidence |
| --- | --- | --- |
| 17a — whitelist `$field` (P0-1) | **VERIFIED-FIXED** | `⚡index.blade.php:427-432` |
| 17b — fix `detectDatabases()` parsing (P0-2) | **PARTIALLY-FIXED** | Command shape fixed (`BackupRunner.php:375-387`); fail-open branches remain — **B2E-1** |
| 17c — null SSH exit status (P1-3) | **VERIFIED-FIXED** | `SshConnection.php:174` |
| 17d — dump networking/slugs/quoting (P1-4/5/6 + P3 timeout) | **VERIFIED-FIXED** | `DatabaseDumpEngine.php:198-248` |
| 17e — make verification actually run (P1-1/P1-2) | **VERIFIED-FIXED** | supervisors + scheduled creation jobs; verification job tests green |
| 17f — one plan per server (P1-8) | **PARTIALLY-FIXED** | groupBy exists (`:94-103`) but is downstream of the `schedule_enabled` filter (`:81`) — **B2E-4** |
| 17g — scope audit log per tenant (P2-11) | **VERIFIED-FIXED** | `⚡audit-log.blade.php`; audit indexes present |
| 17h — kill seeded `classification_rules` table | **VERIFIED-FIXED** | no reader of the seeded table remains; curated rules stay in `config/classification_rules.php` per rule 8 |
| 17i — one-in-flight DB index (P2-6) | **VERIFIED-FIXED** | `2026_10_02_000002` |
| 17j — reap on heartbeat, not `started_at` (P1-7) | **VERIFIED-FIXED** (backup path) | `StaleInFlightBackupReaper.php:59-66` + `ResticWrapper.php:381-382`. Not applied to verification — **B2E-2** |
| 17k — ADR-0001 treatment for restore/verification (P1-9 / P2-3) | **PARTIALLY-FIXED** | Restore side fully delivered and verified (reaper, sweeper, `$timeout` sweep, wizard create-at-dispatch). Verification reaper left on `started_at` on a premise the arithmetic contradicts — **B2E-2**. The ADR amendment named as an explicit residual is still unwritten |
| 17l — once-per-day timezone math (P2-4) | **VERIFIED-FIXED** | `CreateBackupJob.php:146-147` + tz matrix tests |
| 17m — catch cron overflow (P2-5) | **VERIFIED-FIXED** | `CronSchedule.php` wraps `getNextRunDate()`; `CreateBackupJob.php:115-123` logs and skips only the offending plan |

---

## 4. New findings

Severity: P0 data loss / false recoverability claim / invariant defeat; P1 critical
before production; P2 important; P3 improvement; P4 optional.

### B2E-1 [P0] — A failed database detection is recorded as "no databases", and the Recovery Score rewards it

- **Location**: `app/Services/Backup/BackupRunner.php:375-397` (`detectDatabases()`),
  `:116-121` (all-dumps-failed guard), `app/Services/Verification/RecoveryScoreCalculator.php:51-55`
  and `:349-353` (`calculateFoldedWeight()`).
- **What happens**: `if ($psResult->failed() || trim($psResult->stdout) === '') return []`
  (`:381-382`) and `if ($inspectResult->failed()) return []` (`:393`) collapse three
  distinct states — "the daemon is restarting", "our SSH user lost docker-group
  access", "this host genuinely runs no database" — into one empty array. Note that the
  sibling call site for the identical command gets this right: `StorageDiscoveryService`
  throws `DiscoveryFailedException` and refuses to upsert or stale-mark anything
  (`:187-195`). The backup path is the one that fails open.
  The all-dumps-failed guard at `:116-121` is guarded by a non-empty `$databases`, so it
  never trips. The run proceeds with `manifest.db_dumps = []` and the row is marked
  COMPLETED (`:152-153`). On the scoring side `dbDumpIntegrityScore()` returns `null`
  for empty dumps (`:53-55`), the component is dropped from the weighted sum (`:235-242`),
  and `calculateFoldedWeight()` re-adds the same 20 points to the restore component
  (`:349-353`). Net effect: **a host with a live Postgres that Stratum failed to detect
  scores identically to a host with no database, and reaches 100/100 with a passing
  restore test.** The user sees a green backup and a perfect Recovery Score for a
  backup with no database in it.
- **Invariant/spec violated**: `.ai/rules/backup-engine.md` D2 (detection must not
  fail open — a parse or transport failure is not evidence of absence);
  `docs/verification-model.md` §2 (the DB component exists precisely to prove dumps are
  present and restic-verified); `docs/architecture.md` non-negotiable rule 4's spirit
  (never let an unresolved state masquerade as a resolved one).
- **Repro**: new test — a fake executor returning `failed()` for `docker ps -q`; assert
  the run does not reach COMPLETED, or that `manifest.db_dumps` is not silently empty.
  `tests/Unit/Backup/DatabaseContainerDetectorTest.php` covers successful parses only.
- **Fix sketch**: `detectDatabases()` should throw (or return a sentinel the runner
  converts to a FAILED row with an explicit "detection failed" reason) when the listing
  or inspect call fails. Separately and independently, `dbDumpIntegrityScore()` must
  distinguish *no database detected* from *dumps recorded empty*, and must not fold the
  20 points away when detection was never actually verified.
- **Test required**: (a) unit — failed listing ⇒ not COMPLETED; (b) score test — a
  server whose detection failed cannot reach 100; (c) regression — a host with no
  database still scores as before.

### B2E-2 [P1] — The verification reaper force-fails live restore-test runs

- **Location**: `app/Services/Verification/StaleInFlightVerificationReaper.php:55-56`
  (`reap_threshold_seconds ?? max_run_seconds` = 7200), `:61` (`where('started_at','<',…)`);
  `app/Jobs/RunVerificationJob.php:48` (`$timeout = 7200`);
  `app/Services/Backup/ResticWrapper.php:392` (restore poll budget = `backup.max_run_seconds` = 7200);
  `config/verification.php:32` (`health_check_timeout_seconds` = 300);
  `app/Services/Verification/RestoreTestRunner.php:134` and `:146`.
- **What happens**: one restore test can occupy 7200s of `restic restore` polling plus
  300s of health polling = **7500s inside a 7200s job**. `RestoreTestRunner` never
  writes `VerificationRun.updated_at` while running — there is no touch anywhere in the
  file (confirmed by grep), so there is no heartbeat for any reaper to key on.
  `StaleInFlightVerificationReaper` therefore keys on `started_at` and flips the
  still-live RUNNING row to FAILED at `started_at + 7200` (`:66-71`), writing
  `results.error = 'orphaned run — process died mid-run; auto-reaped'` — a false
  statement about a run that was merely slow — and clobbering `rto_seconds` and
  `results`. Horizon SIGKILLs the job at almost the same instant. The documented
  rationale at `docs/build-order/phase-17-engineering-review-remediation.md:160-166`
  ("started_at arm, safe under the new hard `$timeout`s") is arithmetically false by
  300 seconds.
- **Invariant/spec violated**: ADR 0001 decision 2 (reap on *absence of heartbeat*,
  not on age); `docs/verification-model.md` (a FAILED run must mean the restore was
  tried and did not work, not that the pipeline was slow).
- **Repro**: new test — a RUNNING `VerificationRun` older than the threshold whose
  runner is still heartbeating must not be reaped. The existing
  `tests/Feature/Verification/StaleInFlightVerificationReaperTest.php` only covers rows
  with no live owner.
- **Fix sketch**: heartbeat `VerificationRun.updated_at` from the restore-test poll loop,
  reusing the `$runId` pattern `ResticWrapper::pollContainer()` already implements
  (`ResticWrapper.php:381-382`), and key the RUNNING arm on `updated_at` — exactly what
  `StaleInFlightBackupReaper:66` and `StaleInFlightRestoreReaper` already do. Then
  reconcile the budgets: either raise `RunVerificationJob::$timeout` above the summed
  phase budgets, or give the restore-test path its own, smaller poll budget.
- **Test required**: reaper-vs-live-run (mirroring the 17j backup test); a budget test
  asserting the summed internal budgets are strictly below the job timeout.

### B2E-3 [P1] — A stranded same-plan QUEUED row silently costs a whole day of backups

- **Location**: `app/Jobs/CreateBackupJob.php:146-169` (once-per-day guard, `return` at
  `:168`) vs `:208-214` (orphan reaper). Only two call sites of
  `StaleInFlightBackupReaper` exist: `CreateBackupJob.php:214` and
  `BackupRunner.php:260-262`. No scheduled reaper job exists
  (`bootstrap/app.php:33-53`).
- **What happens**: a QUEUED row stranded today — worker lost before pickup, Horizon
  restart, queue flush — matches the guard's QUEUED arm (`:159-161`). Every subsequent
  minute-tick returns at `:168` and **never reaches the reap at `:214`**.
  `BackupRunner`'s own reaper is equally unreachable, because the partial unique index
  rejects the new QUEUED row before the runner is ever admitted — which is exactly the
  reasoning in the comment at `:208-213`. The row ages past
  `backup.reap_threshold_seconds` (7200 default) with nothing sweeping it until the
  *next* day's tick. The plan silently loses its entire day's backup and the run
  history shows nothing at all. The comments at `:136-137` already name the symptom
  ("unreapable … this tick reaches neither"); the reap was simply placed at a line the
  guard can never reach.
- **Invariant/spec violated**: ADR 0001 decision 1 (create-QUEUED-before-dispatch is
  only safe if a reaping path actually runs); `docs/backup-model.md` §3.1's
  once-per-day intent (a lost row must not consume the day); `.ai/rules/backup-engine.md` D6.
- **Repro**: new test — seed a QUEUED `Backup` for a due plan with `created_at` today,
  run `CreateBackupJob::handle()`, assert the row is reaped and a fresh QUEUED row is
  created. Fails today. `tests/Feature/Backup/CreateBackupJobTest.php` has no
  stranded-QUEUED case.
- **Fix sketch**: move `StaleInFlightBackupReaper::reap()` **above** the daily guard —
  it is scoped to `(server, destination)` and idempotent, so it is safe to run on every
  tick — or drop the QUEUED arm from the daily guard and let the partial unique index be
  the single in-flight authority.
- **Test required**: the above, plus a RUNNING-arm ordering case so the move does not
  regress live-run protection.

### B2E-4 [P1] — Disabling the schedule on the current plan does not stop the old plan

- **Location**: `app/Jobs/CreateBackupJob.php:81` (`->where('schedule_enabled', true)`
  in SQL) vs `:94-103` (`groupBy('server_id')` + newest-first `first()` in PHP).
- **What happens**: a server has Plan A (older, `schedule_enabled=true`, cron set) and
  Plan B (newest, finalized, `schedule_enabled=false` because the user paused it). The
  SQL drops Plan B; the PHP `groupBy` then sees only Plan A and keeps it. **The paused
  plan's schedule keeps running nightly against a stale plan set.** The failure is
  directional: *enabling* a new plan works (B wins the group), so the bug bites only on
  *disable* — which is the action a user reaches for when something looks wrong.
- **Invariant/spec violated**: 17f's stated intent
  (`docs/build-order/phase-17-engineering-review-remediation.md:77-83`: "A superseded
  plan can still carry `schedule_enabled=true` … dispatching it would run nightly restic
  jobs against a staler plan set"); `docs/backup-model.md` §3.
- **Repro**: new test — two finalized plans for one server, newest with
  `schedule_enabled=false`, assert `handle()` creates no `Backup`. Fails today.
- **Fix sketch**: select the newest finalized plan per server **first** (`DISTINCT ON` /
  a window function, or group before filtering), then apply the `schedule_enabled`
  filter to the winner, so a disabled newest plan suppresses the server entirely.
- **Test required**: matrix of {newest enabled, newest disabled} × {old enabled, old disabled}.

### B2E-5 [P1] — The Recovery Score can assert derived data was excluded while it is inside the snapshot

- **Location**: `app/Services/Verification/RecoveryScoreCalculator.php:149-166`
  (`derivedExcludedScore()`) against `app/Services/Backup/BackupRunner.php:340-348`
  (`getIncludedPaths()`).
- **What happens**: `/srv/app` is PERSISTENT + REQUIRED (included); `/srv/app/cache` is
  DERIVED (excluded by policy). The manifest records
  `snapshot_paths = ['/srv/app', …]`. `derivedExcludedScore()` asks whether
  `/srv/app/cache` appears in that **root** list — it does not, because its nearest
  recorded ancestor is the root that *does* contain it — so the component awards the
  full 10 points for "derived data correctly excluded". The cache bytes are in fact in
  the snapshot. The plan builder's sibling guard prevents two *included* paths from
  nesting, but nothing prevents an *excluded* path from nesting under an included one,
  and cache/log dirs inside a data mount are the normal case. This is a false
  data-hygiene claim on the product's headline number.
- **Invariant/spec violated**: `docs/verification-model.md:29` ("no DERIVED-classified
  bytes present in the snapshot"); the Recovery Score's entire truthfulness premise.
- **Repro**: new test in `tests/Unit/Verification/RecoveryScoreCalculatorTest.php` — a
  plan with included `/srv/app` plus excluded DERIVED `/srv/app/cache`, and a backup
  manifest of `snapshot_paths = ['/srv/app']`; assert the component does not award 10.
  Fails today.
- **Fix sketch**: compare against the snapshot's actual file list (`restic ls`), not the
  recorded roots. Cheaper interim: resolve each DERIVED path to its nearest included
  ancestor and treat "inside an included root" as *not excluded* (score 0) — and
  surface the unsatisfiable exclusion at plan-build time, where the user can act.
- **Test required**: the above, plus the positive case (a DERIVED path genuinely outside
  every included root still scores 10) so the fix does not simply zero the component.

### B2E-6 [P2] — `verification_runs` has no index; `restores` has only `target_server_id`

- **Location**: `database/migrations/2026_09_01_000011_create_verification_runs_table.php`
  (no `index()`); `2026_09_01_000012_create_restores_table.php` (no `index()`);
  `2026_09_30_000001_harden_domain_schema.php:99-100` (adds only
  `restores.target_server_id`) and `:107-108` (adds `backups(server_id, destination_id, status)`).
  Read from the whole migrations directory, because a create-migration-only reading
  would have produced a false "no indexes anywhere" claim.
- **What happens**: `StaleInFlightVerificationReaper::reap()` (`:58-88`) filters
  `(server_id, kind, status, started_at|created_at)`; the in-flight guard and all seven
  `RecoveryScoreCalculator` queries (`:29-33, :41-45, :88-92, :133-137, :203-208,
  :248-254, :295-300`) filter and order `verification_runs` by `server_id` + `status` +
  `completed_at desc nulls last`. Only the `backups` leading columns are indexed, and
  its `completed_at desc nulls last, id desc` ordering still requires a sort. The
  restore reaper's `(server_id, status, updated_at)` predicate is not covered by
  `restores.target_server_id`. `verification_runs` grows hourly
  (`bootstrap/app.php:38`) plus daily restore tests (`:44`) — the fastest-growing table
  in the hot path, and the only one with **no index at all**.
- **Invariant/spec violated**: `docs/architecture.md`'s multi-tenant scaling intent;
  contrast `alerts`, `audit_logs` and `storage_measurement_snapshots`, which are all
  indexed (`2026_09_14_000001`, `2026_09_16_020416`).
- **Repro**: `EXPLAIN ANALYZE SELECT * FROM verification_runs WHERE server_id = ? AND kind = ? AND status = 'RUNNING' AND started_at < now()` on a seeded table → sequential scan.
- **Fix sketch**: add `(server_id, kind, status, started_at)` to `verification_runs`
  and `(server_id, status, updated_at)` to `restores`; consider
  `(server_id, status, completed_at)` on `backups` for the score ordering.
- **Test required**: none beyond a migration assertion; this is a schema task.

### B2E-7 [P2] — MySQL credential derivation reads `MYSQL_ROOT_PASSWORD` without a null guard

- **Location**: `app/Services/Backup/DatabaseContainerDetector.php:225-226`.
- **What happens**: `:225` correctly uses `?? $env['MYSQL_ROOT_PASSWORD'] ?? ''`, but
  `:226` re-reads `$env['MYSQL_ROOT_PASSWORD'] !== ''` with **no `??`**. When a MySQL
  container sets neither `MYSQL_PASSWORD` nor `MYSQL_ROOT_PASSWORD` (relying on
  `MYSQL_ALLOW_EMPTY_PASSWORD`, `MYSQL_RANDOM_ROOT_PASSWORD`, or a `_FILE` secret), PHP
  raises an undefined-array-key warning and `$user` evaluates to `''` — a dump is then
  attempted with an empty user, or skipped with a misleading reason.
- **Invariant/spec violated**: the codebase's own `??` discipline; D2 ("detection must
  be honest about what it found").
- **Repro**: unit test — `resolveMysqlCredentials(['MYSQL_DATABASE' => 'app'])` should
  return a warning-free empty/derived result. Add to
  `tests/Unit/Backup/DatabaseContainerDetectorTest.php`.
- **Fix sketch**: compute `$rootPassword = $env['MYSQL_ROOT_PASSWORD'] ?? '';` once and
  reuse it in both expressions.
- **Test required**: the above.

### B2E-8 [P2] — Database credential extraction does not dereference Docker secrets (`*_FILE`)

- **Location**: `app/Services/Backup/DatabaseContainerDetector.php:225` and the
  Postgres counterpart.
- **What happens**: a container configured with
  `POSTGRES_PASSWORD_FILE=/run/secrets/pg_password` (docker secrets / Swarm) exposes no
  `POSTGRES_PASSWORD` env var. Detection finds the container, cannot derive a password,
  and every dump is recorded `skipped` — or the all-failed guard
  (`BackupRunner.php:116-121`) fails the whole backup. The user gets a FAILED row for a
  perfectly ordinary hardened Postgres deployment, with a skip reason that does not
  explain the cause.
- **Invariant/spec violated**: `docs/backup-model.md` §2 does not document the
  limitation; D2's "surface what you could not do".
- **Repro**: unit test — env map `['POSTGRES_PASSWORD_FILE' => '/run/secrets/x']`
  should yield a specific "file-based secret not supported" skip reason rather than a
  generic empty-password skip.
- **Fix sketch**: read the `_FILE` target from inside the container (`cat`) and resolve
  it through `ServerExecutor`; or, if that is out of scope, document the limitation in
  `docs/backup-model.md` §2 and surface it on the plan review screen. **This needs a
  doc decision before code** — flagged, not decided here.
- **Test required**: skip-reason assertion.

### B2E-9 [P2] — A failed `docker inspect` mid-poll is read as "container exited", then the container is force-removed

- **Location**: `app/Services/Backup/ResticWrapper.php:389-397` (`pollContainer`).
- **What happens**: an empty or unparseable inspect response — a transient SSH blip, a
  malformed payload — is indistinguishable from a container that exited. `pollContainer`
  returns `running: false`, the runner treats the run as finished, and teardown issues
  `docker logs` plus `docker rm -f` against a container that may still be running. restic
  is killed mid-backup and the repository can be left with an unindexed snapshot while
  the backup row reads FAILED (or COMPLETE with a garbage summary).
  The tell is the inconsistency, and it is stark: **`StorageDiscoveryService` runs the
  same `docker ps -q`, and on failure it throws `DiscoveryFailedException` and refuses to
  upsert or stale-mark anything** (`StorageDiscoveryService.php:187-195`) — a fail-closed
  sibling written for the same command. `BackupRunner::detectDatabases()` and
  `ResticWrapper::pollContainer()` are the two call sites that got it wrong.
- **Invariant/spec violated**: `.ai/rules/backup-engine.md` D3 (a poll result must
  distinguish "exited" from "unknown"); ADR 0001 decision 4's principle that an unknown
  must never be recorded as a known-negative.
- **Repro**: new test — the executor returns `failed()` for the mid-poll
  `docker inspect`; assert `pollContainer` reports an unknown/failed outcome and that no
  `docker rm -f` is issued.
- **Fix sketch**: return a tri-state from `pollContainer` and have the runner retry or
  abort **without** `rm -f` on unknown; reserve `rm -f` for a positively-known exited
  container.
- **Test required**: the failed-inspect case plus a malformed-JSON variant.

### B2E-10 [P2] — `snapshotPaths()` still accepts an empty snapshot id

- **Location**: `app/Services/Backup/ResticJsonParser.php:42`
  (`(string) ($data['snapshot_id'] ?? '')`) and
  `app/Services/Backup/ResticWrapper.php:198` (`snapshotPaths()` takes a plain `string`).
- **What happens**: an empty `snapshot_id` produces `restic snapshots --json` with no
  filter, so `data[0]` is the **oldest** snapshot in the repository, and its path roots
  are used as the include set for a restore. On a repository with history this restores
  the wrong data — or, for a restore whose target it is, an arbitrary one.
- **Invariant/spec violated**: `docs/backup-model.md` (a restore is defined against a
  specific snapshot); same class as the empty-value fail-opens above.
- **Repro**: unit test — `snapshotPaths()` with `''` must throw rather than issue an
  unfiltered `snapshots` call.
- **Fix sketch**: reject an empty snapshot id at the `ResticWrapper` boundary (change
  the parameter to a non-empty-string contract or assert), and have the parser record
  `null` rather than `''` when a summary carries no id.
- **Test required**: the above.

### B2E-11 [P2] — `RecoveryScoreCalculator` re-queries the same rows five times per calculation

- **Location**: `app/Services/Verification/RecoveryScoreCalculator.php:224-270`.
- **What happens**: `calculate()` calls `dbDumpIntegrityScore()` (`:229`) and
  `restoreSafetyScore()` (`:232`), each of which re-queries; then
  `calculateFoldedWeight()` (`:344-361`) invokes **both again** (`:349, :355`). The
  latest-`COMPLETED`-backup query alone is issued four times (`:29-33, :41-45, :88-92,
  :133-137`), and the latest-PASSED-restore-test query three times (`:203-208, :248-254,
  :295-300`). On an unindexed `verification_runs` (B2E-6) that is a measurable cost on
  every verification run, for one number.
- **Invariant/spec violated**: none — efficiency. Listed because it is the cheapest
  available win in this file.
- **Repro**: `DB::listen()` count during a `calculate()` in
  `tests/Unit/Verification/RecoveryScoreCalculatorTest.php`.
- **Fix sketch**: resolve the latest backup and latest restore test once in
  `calculate()` and pass them into the component methods — the same "resolve once, pass
  down" shape the other runners already use.
- **Test required**: a query-count assertion to prevent regrowth.

### B2E-12 [P3] — `CreateBackupJob` iterates every user under a 60-second timeout

- **Location**: `app/Jobs/CreateBackupJob.php:41` (`$timeout = 60`), `:60-73`
  (`processUser()`), `:104-108` (per-plan loop).
- **What happens**: one job walks all users → all servers → all plans and performs
  cron evaluation per plan. Past a modest tenant count the job is SIGKILLed
  part-way, and every user later in the id order is silently never scheduled that
  minute. Because the schedule is `everyMinute()` (`bootstrap/app.php:35`), the next
  tick restarts from the same first user — so high-index users can starve
  indefinitely, not merely lose one tick. 17k added the `$timeout` (which converted a
  silent kill into a bounded one) but left the fan-out shape.
- **Invariant/spec violated**: `docs/backup-model.md` §3 (per-plan schedules must be
  honoured); P2-9's shape, inherited.
- **Repro**: test — seed enough users/plans that the loop exceeds the budget; assert
  the last user is reached. Hard to test without a clock seam; a per-user
  `dispatch()` fan-out is the structural fix.
- **Fix sketch**: dispatch one job per user (or per plan) and let the queue parallelise,
  keeping the 60s budget meaningful.
- **Test required**: fan-out test asserting every user is scheduled, not just the first N.

### B2E-13 [P3] — The restore-safety component credits stale and arbitrary advisories

- **Location**: `app/Services/Verification/RecoveryScoreCalculator.php:177-181` and
  `:363-369`.
- **What happens**: `hasEscalatedAdvisory()` uses `->exists()` over **all** advisories
  for the server, then `->first()` picks one with no `orderBy` and no status filter. With
  two advisories the choice is nondeterministic; with a STALE advisory whose layout no
  longer holds, an old PASSED result keeps crediting the 10-point component (or keeps it
  at 0) long after the disk layout changed.
- **Invariant/spec violated**: `docs/verification-model.md` (a component must reflect
  current reality); this is prior P2-14, re-listed because it is unresolved and because
  B2E-5 shows how badly a wrong component reads.
- **Repro**: unit test — two advisories for one server with different statuses; assert
  the score is deterministic and STALE ones do not credit.
- **Fix sketch**: order deterministically and filter to ACTIVE; if none is active,
  return `null` (N/A, folded) rather than crediting or zeroing.
- **Test required**: the above.

### B2E-14 [P3] — Verification results persist exception messages without the redaction pass

- **Location**: `app/Services/Verification/RestoreTestRunner.php:186-193`
  (`'error' => $e->getMessage()` into `results`), versus `BackupRunner` and
  `RestoreRunner`, which both wrap with `ResticJsonParser::tailErrorOutput()`.
- **What happens**: `VerificationRun.results` is a documented sink in
  `SshConnection.php`'s own comment. Messages that originate in `SshConnection::exec()`
  are already redacted at the source, and restic stdout tails go through
  `tailErrorOutput()`, so **I could not construct a reachable secret vector** — the
  residual exposure is raw `->stderr` text from `docker run`/`docker logs`. This is an
  inconsistency, not a live leak: one of the three runners omits the pass the other two
  apply, so the next command shape that embeds a credential in stderr will leak into a
  user-visible column.
- **Invariant/spec violated**: none currently reachable; ADR 0001 decision 4's
  defense-in-depth intent.
- **Repro**: assertion that `results.error` equals the redacted tail for a command
  carrying `-e SECRET=value`.
- **Fix sketch**: wrap with `tailErrorOutput()` for parity.
- **Test required**: the above.

### B2E-15 [P3] — `RecoveryScore::create()` appends a row per calculation with no dedupe or retention

- **Location**: `app/Services/Verification/RecoveryScoreCalculator.php:256-269`, called
  from `app/Jobs/RunVerificationJob.php:116`.
- **What happens**: every verification run appends a new score row. As history that is
  defensible, but there is no unique constraint, no retention, and (per B2E-6) no index
  on the table — so if `calculate()` is ever reached from a read path it silently
  becomes a write-on-read. Flagged for an explicit decision.
- **Fix sketch**: confirm the intent. If it is "current", upsert on `server_id`; if it is
  history, add retention and an index.
- **Test required**: none until the intent is settled.

### B2E-18 [P1] — A plain-HTTP S3 endpoint is unreachable, and the failure costs up to two hours before anything is reported

**Status:** fixed (task-371) — `app/Services/Backup/ResticRepository.php` now preserves an explicit `http://`/`https://` endpoint scheme in `buildS3RepositoryUrl()`; tests in `tests/Unit/Backup/ResticRepositoryTest.php`.

**Location**: `app/Services/Backup/ResticRepository.php:78-80` (scheme stripped);
`app/Services/Backup/ResticWrapper.php:49-102` + `:392` (`max_run_seconds` 7200).

**What happens.** `buildS3RepositoryUrl()` rewrites any `http(s)://` prefix off the
configured endpoint and emits `s3:host:port/bucket`. restic 0.18.1 then *defaults that to
HTTPS*. Against an endpoint that speaks plain HTTP — MinIO's out-of-the-box mode, or any
S3-compatible box without a TLS certificate — it does not fail: it retries with
exponential backoff, and the poll loop is bounded only by `backup.max_run_seconds`
(7200 by default). Proven live on this host, not inferred:

```
Stat(<config/>) returned error, retrying after 1m16.005937067s: Stat: Get
"https://172.17.0.1:32776/stratum-e2e-backups/?location=": http: server gave HTTP
response to HTTPS client
```

(backoff continues to climb; the same retry loop is what `ResticWrapper` would sit in
for `initIfNeeded`, `backup()`, `restore()` and `forget()` alike). So a user who
configures a MinIO on their LAN — the single most common self-hosted deployment for this
product's `MINIO` driver, which `BackupDriver::MINIO` maps to the same `s3` backend —
gets a backup that sits in RUNNING for two hours per phase and then fails with restic's
raw retry text. It also means the destination's TLS posture is unstateable: there is no
way to say "this endpoint is HTTP".

**Invariant / spec line violated**: the destination form does not round-trip. A value
the user may legitimately enter (`http://minio.lan:9000`) is accepted by
`StoreBackupDestinationRequest::destinationRules()` (`['required','string','max:255']`, no
scheme rule, no `in:` list) and is silently rewritten into something that cannot connect.
Nothing in `docs/` specifies the scheme semantics, which is why this is filed as a finding
and not a spec violation — but it needs a decision (see section 9 Batch E).

**Repro** (test name or command): `LiveStack::assertResticReachable()` —
`tests/Support/E2E/LiveStack.php:142-183`, reached by
`php vendor/bin/pest --group=e2e-live`; it launches real restic with the scheme-less
`RESTIC_REPOSITORY` production builds and asserts the probe fails *fast* with
`repository does not exist`. Against an HTTP-only store it instead hits the 30s ceiling:

```
booted_in=35.6s stack=NULL
failure=The process "'docker' 'run' '--rm' '-e'
'RESTIC_REPOSITORY=s3:172.17.0.1:32784/stratum-e2e-backups' … 'cat' 'config'" exceeded
the timeout of 30 seconds.
```

**Suggested fix sketch** (not applied — review only): keep the scheme the user gave
(`s3:https://host/bucket` is valid restic syntax), or add a per-destination
`insecure_skip_tls_verify`/`use_tls` flag that maps to restic's own option, and validate
it at the form layer. Independently: give `initIfNeeded()` a *probe* budget far smaller
than the operation budget — the probe only decides "does this repository exist", so
minutes, not `max_run_seconds` — and surface a destination-unreachable error instead of
restic's retry text.

**Test required**: a `ResticRepositoryTest` case asserting `http://` endpoints keep their
scheme (red today), and one asserting `initIfNeeded` throws within a bounded time when
the endpoint is unreachable (red today; needs a wall-clock guard, not a sleep).

### Buckets

**must-fix**

| ID | Why |
| --- | --- |
| B2E-1 | P0 false-recoverability claim: a failed detection produces a green backup and a perfect score with no database in it |
| B2E-2 | P1 invariant defeat: the reaper kills live runs, on a premise the phase-17 doc asserts and the arithmetic refutes |
| B2E-3 | P1 silent loss of a day's backups for every affected plan |
| B2E-4 | P1 users cannot stop a schedule by disabling it |
| B2E-5 | P1 false data-hygiene claim on the Recovery Score |
| B2E-18 | P1 a legitimately-configured plain-HTTP S3/MinIO endpoint silently becomes HTTPS and burns `max_run_seconds` before reporting anything |

**should-fix**

| ID | Why |
| --- | --- |
| B2E-7 | one-line correctness fix, silent undefined-key warning today |
| B2E-9 | failed inspect force-removes a possibly live container mid-backup |
| B2E-10 | empty snapshot id restores the oldest snapshot in the repository |
| P2-18 | a mailer exception rewrites a real backup as FAILED |
| P2-2 / P2-1 | live-container kill; silent drop of REQUIRED items |
| P2-14 (B2E-13) | nondeterministic, stale-crediting score component |
| B2E-6 | unindexed hottest table in the hot path |
| P2-19 | one locked repository aborts retention for a whole destination |

**idea**

| ID | Why |
| --- | --- |
| B2E-8 | needs a doc decision on `_FILE` secret support before any code |
| B2E-11 | pure efficiency; cheap, but not a defect |
| B2E-12 | structural; a fan-out refactor, not a fix |
| B2E-14 | parity hardening with no reachable leak found |
| B2E-15 | awaiting an intent decision |
| P2-10, P2-16, P2-17 | pre-production / inherent-to-product, as the prior review already judged |

---

## 5. Scenario suite

Built by Part B (p18b). The harness is a **realistic-wire canned executor**
(`tests/Support/E2E/RealisticWireExecutor.php` + `WireHost`/`WireFixtures`): it answers
by exact command-shape pattern with payloads in docker's and restic's REAL wire formats
(`docker ps -q` ID lines, `docker inspect --format '{{json .}}'` JSON, `restic backup
--json` line streams including the `summary` line, `.State` JSON for
Running/exited/OOMKilled), records every command in order per server, and throws
`UnexpectedWireCommand` on anything it did not expect. The production classes under
test are never mocked — the only substitution is the transport.

Scenario files: `tests/Feature/E2E/BackupHappyPathE2ETest.php` (S1–S3, S5, S15),
`BackupFailureModesE2ETest.php` (S4, S6–S9, S13–S14), `BackupSchedulingE2ETest.php`
(S10–S12), `BackupRetentionRestoreScoreE2ETest.php` (S16–S20). Every bug-exposing test
ships twice: once asserting the CORRECT behaviour (marked `->todo('FINDING-ID: …')`
after its red run — the default suite stays green), and once asserting the observed
behaviour so the regression is pinned either way. **No assertion was weakened to make
a test pass.**

### Scenario results (the 20 mission scenarios)

| # | Scenario | Verdict | Test(s) | Falsifiability mutation (passes flip red when applied) |
| --- | --- | --- | --- | --- |
| 1 | Happy path: dump in the manifest and inside the snapshot | **PASS** | `BackupHappyPathE2ETest` → S1 completes…; S1 asserts the exact command sequence… | Query `restic snapshots` without the snapshot-id filter (returns oldest) → the dump-path-under-snapshot-root assertion fails |
| 2 | Detection among 2+ running containers, one non-DB | **PASS** | S2 detects…; S2 edge: a container NAMED like a database…; S2 spec-ambiguity edge | Key detection on container NAME instead of image slug → the decoy-container edge fails |
| 3 | Two same-image DB containers, distinct dumps | **PASS** | S3 gives two same-image database containers… | Key dump sidecars/paths by image slug instead of container name → paths collide, `toHaveCount(2)` on unique paths fails |
| 4 | All dumps fail/skipped → FAILED, never COMPLETED (D4) | **FAIL → B2E-16** | S4 fails the backup and keeps the reason… (`->todo`) + S4 records the actual behaviour… | Red-state captured: `BackupRunner` throws the fixed string "All detected database dumps failed or were skipped" before building the manifest, discarding the per-database reasons (incl. stderr) it just collected |
| 5 | Dump env with spaces / `;` / `$(...)` is inert | **PASS** | S5 quotes database credentials…; S5 edge: a password containing a single quote… | Drop the `'\''` single-quote escaping in `shellQuote` → both S5 tests fail (value breaks out of one shell word) |
| 6 | Fresh repo inits; existing repo does not | **PASS** | S6 initialises a fresh repository…; S6 does not re-initialise… | Always run `restic init` (or never) → exactly one of the two S6 tests fails |
| 7 | Remote command killed by signal → FAILED (null exit status) | **PASS** + **FAIL → B2E-16** | S7 treats a remote command killed by a signal… (PASS); S7 propagates a distinct error when the dump sidecar is OOM-killed (`->todo`) | Treat a null exit status as success → the signal test's FAILED-row assertion fails. The OOM arm is red for the same B2E-16 defect (exit 137/logs dropped on the floor) |
| 8 | Non-zero exit / budget exceeded → kill, distinct reason, cleanup | **PASS** | S8 fails on a non-zero restic exit…; S8 kills a sidecar that outlives the poll budget | Remove the budget check → the hung-sidecar test's `docker kill` count assertion fails |
| 9 | `docker inspect` transient failure mid-poll must not kill a live run | **FAIL → B2E-9** | S9 retries a transient docker inspect failure… (`->todo`) + S9 marks the backup failed when restic cannot start at all (PASS) | Red-state captured: `pollContainer()` never checks `CommandResult::failed()`, so a failed inspect with empty stdout parses as `running=false`, ends the run ("exit code 1"), and force-removes a live container |
| 10 | Worker death: stale rows reaped, fresh-heartbeat rows not; stale QUEUED reaped, young QUEUED blocks | **PASS** | S10 reaps a RUNNING row…; S10 does not reap a live RUNNING row…; S10 reaps a stale QUEUED row…; S10 refuses to dispatch… young QUEUED | Reap on `started_at` age instead of heartbeat (`updated_at`) → the live-row test fails (a 2h-running, 1s-fresh backup is destroyed) |
| 11 | Racing dispatch: exactly one run, clean rejection | **PASS** | S11 lets exactly one of two racing dispatches…; S11 gives the losing runner a clean domain rejection… | Replace the partial unique index with a check-then-act guard → the `UniqueConstraintViolationException` test fails |
| 12 | Scheduler: latest plan only; once-per-day guard across timezones; FAILED retries; COMPLETED/RUNNING block | **PASS** (one arm `->skip`, see below) | S12 dispatches only the newest finalized plan…; S12 runs a FAILED plan again…; S12 does not dispatch… COMPLETED…; S12 does not dispatch… RUNNING…; S12 counts today in the plan timezone… (4 zones); S12 dispatches again the next local day | Compute the day window in UTC instead of the plan timezone → the Tokyo/Auckland/Los Angeles arms of S12-counts-today fail (demonstrated red master-side: deliberate UTC-window mutation dispatched a second run in exactly those three zones); suppress the cron due-gate → the COMPLETED/RUNNING tests fail |
| 13 | Unresolved/ASK item cannot finalize; runner refuses; crafted client call cannot finalize | **PASS** | S13 refuses to run a plan that was never finalized…; S13 refuses to finalize… ASK…; S13 ignores a crafted finalize attempt…; S13 finalizes through the UI only when the schedule itself is legal | Add `finalized_at`/`blocked_reason` to the Livewire update whitelist → the crafted-call test fails |
| 14 | REQUIRED item with null `host_path` not silently dropped | **FAIL → P2-1** | S14 does not silently drop a REQUIRED plan item… (`->todo`) + S14 records the actual behaviour… | Red-state captured: `getIncludedPaths()` filters null `host_path`s out of the restic argv and the run reports COMPLETED — the REQUIRED path is missing from the archive and the manifest |
| 15 | Nested/identical included paths → `LogicException` naming both | **PASS** | S15 refuses a plan whose included paths nest…; S15 refuses two plan items pointing at the same host path…; S15 edge: sibling paths sharing a string prefix… | Weaken the boundary check to a string `str_contains` prefix → the `/data` vs `/database` edge fails |
| 16 | Secret-leak sweep after a FAILED run | **PASS** | S16 leaks no secret into the manifest, audit rows, log output or notification body | Remove `CommandRedactor::redact()` at the `SshConnection::exec()` seam → the sweep finds `RESTIC_PASSWORD`/`AWS_SECRET_ACCESS_KEY` values in the recorded failure text |
| 17 | Notification failure after success must not flip COMPLETED → FAILED | **FAIL → P2-18** | S17 keeps a COMPLETED row COMPLETED… (`->todo`) + S17 records the actual behaviour… | Red-state captured: a mailer exception after the COMPLETED write is caught by the same catch that marks runs failed; the row ends FAILED while still carrying a full snapshot manifest and `snapshot_id` |
| 18 | Retention: per-server `--host stratum-<id>`; one locked repo doesn't abort the rest | **PASS** + **FAIL → P2-19** | S18 prunes each server… (PASS); S18 keeps pruning the other servers… (`->todo`) + S18 records the actual behaviour… | Red-state captured: `cleanupDestination()` re-throws inside its per-server loop — the first locked repo aborts retention for every other server sharing the destination |
| 19 | Restore of scenario 1's snapshot into a fresh dir (never in place) + FAILED-restore teardown | **PASS** | S19 restores the snapshot…; S19 tears down the partial tree of a FAILED restore… | Point `RestoreRunner` at the original mount path (or skip the `rm -rf` teardown) → the target-path / teardown assertions fail |
| 20 | Recovery Score derived from snapshot content, not plan state; in-flight verification run never "latest" | **PASS** | S20 derives the persistent-volumes component…; S20 derives the DB-dump-integrity component…; S20 does not select an in-flight verification run… | Make `persistentVolumesScore()` read plan items instead of `manifest.snapshot_paths` → the doctored-listing arm fails (component stays 20 with the path gone from the snapshot) |

### Worker-added scenarios (risks surfaced by Part A)

| Finding | Scenario | Verdict | Test(s) |
| --- | --- | --- | --- |
| B2E-7 | One unreachable database must not abort the whole run | **FAIL → B2E-7** | B2E-7 skips one unreachable database… (`->todo`) + B2E-7 records the actual behaviour… (unguarded `MYSQL_ROOT_PASSWORD` read → `ErrorException` kills the run) |
| B2E-8 | Docker-secrets `*_FILE` credential indirection | **FAIL → B2E-8** | B2E-8 resolves a docker-secret style `*_FILE` credential indirection (`->todo`; masked by B2E-7 — fix B2E-7 first) |
| B2E-10 | Empty snapshot id must not return the oldest snapshot's paths | **FAIL → B2E-10** | B2E-10 does not let snapshotPaths() fall back… (`->todo`) + B2E-10 records the actual behaviour… (unfiltered query, parser reads `[0]`) |
| B2E-17 | Manifest totals use restic's real field names | **FAIL → B2E-17** | B2E-17 records restic file and byte totals under the names restic actually uses (`->todo`; parser reads `total_files`/`total_bytes`, restic emits `total_files_processed`/`total_bytes_processed`) |

### Master-side takeover notes (recorded 2026-10-04)

Three worker rounds crashed at the finish line (free-model gateway deaths) and the
master completed the round: the tree's Tier A suite was kept as the worker left it
(verified by its own recorded runs), with three master fixes — (1) the S12 timezone
dataset was strengthened because its "90 minutes ago" arm could not distinguish a
UTC-window mutation from the plan-timezone math (the new arms were demonstrated red
under a deliberate UTC-window mutation and re-greened after revert); (2) two vacuous
assertions removed (a tautological ternary in `BackupRetentionRestoreScoreE2ETest`, a
`X \|\| !X` expect in the old S12 timezone test); (3) the two NEW findings the suite
established were renumbered B2E-21→**B2E-16**, B2E-22→**B2E-17** to close the gap
after Part A's B2E-1…15. The worker also built the Tier B scaffolding
(`LocalDockerExecutor`, `LiveStack`, `BackupPipelineLiveE2ETest` in the `e2e-live`
group, excluded from the default suite via `phpunit.xml`) — p18c's job, kept in the
tree for p18c to run or document rather than rebuilt; it has **not** been executed
here. One S12 arm (a disabled NEWEST plan silencing an older enabled one) is
`->skip('spec ambiguity…')` — B2E-4 documents it; the once-per-day contract does not
settle which plan should win.

### Suite counts

| Suite | Result |
| --- | --- |
| Before (p18a close deck, `str-176` round 7, `rounds/7/gates.json`) | pest: 1711 tests, 1709 passed, **2 failed**, 0 skipped — both failures are the stale `RegistrationTest` (asserts registration-404 from the p12 era; `18eb1dc` deliberately re-enabled registration on Oct 3). Pre-existing at HEAD, unrelated to the backup pipeline. phpstan/pint green. |
| E2E directory (`tests/Feature/E2E`, after) | 61 tests: 50 passed, 10 `->todo` (counted separately), 1 `->skip` (spec ambiguity). 229→225 assertions after the master-side dead-assertion fixes. |
| Full default suite (after, `str-179` close deck, `rounds/3/gates.json`) | pest: **1772 tests, 1761 passed, 0 failed, 11 skipped** (the 10 `->todo` + 1 `->skip` from the E2E suite); 6840 assertions. Baseline arithmetic checks: 1711 + 61 new tests = 1772, and the 2 previously-failed `RegistrationTest` tests now pass (fixed in the separate commit `9b85a09`). phpstan green (6s), pint green. |

**Baseline resolution:** the two stale `RegistrationTest` failures were fixed in a
separate master commit (`9b85a09` — tests updated to the enabled-registration
behaviour: the screen renders 200 and a POST creates the user with its `default` SSH key
and redirects to the dashboard), so the close deck above runs over a fully green default
suite. Everything else in the default suite was already green.

### Tier B — live local run (p18c, str-180)

Tier A proves Stratum emits the right commands; it cannot prove restic accepts them, that
`pg_dump` output is a dump Postgres will restore, or that the computed repository URL
points at a working object store. Tier B replaces **only the transport**
(`tests/Support/E2E/LocalDockerExecutor.php` runs the identical command line against the
local docker daemon) and keeps every production class — `BackupRunner`,
`ResticWrapper`, `DatabaseDumpEngine`, `DatabaseContainerDetector`, `RestoreRunner`,
`CleanupOldBackupsJob`, `RecoveryScoreCalculator`. Nothing in the pipeline is mocked.

| Item | Result |
| --- | --- |
| Docker available? | **Yes** — 28.3.3, `overlay2`; `postgres:16-alpine`, `restic/restic:latest`, `adobe/s3mock:4.7.0`, `coollabsio/maxio:latest`, `minio/mc`, `localstack` all present locally |
| Harness state | brought up successfully: two throwaway containers per run, uniquely named (`stratum-e2e-<token>-s3` / `-postgres`), seeded real Postgres rows (3 labels, content-checked not existence-checked) |
| `e2e-live` group result | **NOT-RUN (harness-level blocker)** — `Tests: 5 skipped (0 assertions)`, 6.1s, exit 0 |
| Skip reason (verbatim) | `the live docker stack did not come up: The process "'docker' 'run' '--rm' '-e' 'RESTIC_REPOSITORY=s3:172.17.0.1:32784/stratum-e2e-backups' … 'restic/restic:latest' 'cat' 'config'" exceeded the timeout of 30 seconds.` |
| Why | production always emits a scheme-less `s3:` URL, so restic demands HTTPS; see **B2E-18**. `adobe/s3mock` answers a real `restic init` with `client.BucketExists: The specified key does not exist`; `coollabsio/maxio` (MaxIO v0.4.2, the only MinIO-class image present) has no TLS support; `minio/minio` and `garagehq/garage` are not pullable from this registry (`pull access denied for minio/minio, repository does not exist`) |
| Default-suite impact | none — `phpunit.xml:19-21` excludes `<group>e2e-live</group>`, so the close-deck count above (1772 tests) is unaffected by the group existing at all |
| Teardown | verified: `docker ps -a` after the runs shows no `stratum-e2e-*` or `stratum-restic-*` container from any round (the one 11-hour-old `stratum-e2e-s3` is str-179's, left before this review) |

**What was proved live, and what was not.** Proved: restic 0.18.1's HTTPS upgrade and its
exponential-backoff retry (B2E-18, quoted output in section 4); that the harness can
bring up containers, seed a Postgres and tear everything down; that a real `restic cat
config` against a *reachable* HTTPS endpoint returns in 0.5s with
`Fatal: repository does not exist` — i.e. the probe the suite gates on is a sound
discriminator, not a sleep. Not proved, and therefore still unknown: restic `init`,
`backup`, `restore` and `forget` against a real store; `pg_dump` output restored by
Postgres; row-level fidelity across the round trip. **T-B1…T-B5 remain NOT-RUN** and no
result is claimed for them.

**Runbook to execute Tier B on a host with a TLS-capable S3** (exact, in order — this is
what the next attempt should run, and it is the harness's own gate, so each step states
what "good" looks like):

1. `./vendor/bin/pest --group=e2e-live -v`. `LiveRun::boot()` must reach
   `stack=UP`; if it reports the restic probe timeout, the endpoint is HTTP-only and the
   rest of the run is meaningless (stop here).
2. Serve the object store over HTTPS with a certificate restic trusts. The recipe that
   got furthest on this host: generate a CA plus an `IP:172.17.0.1` server cert; publish
   the store on the docker bridge gateway (`-p 172.17.0.1::9000`); terminate TLS in
   front of it with `socat OPENSSL-LISTEN:<port>,bind=172.17.0.1,fork,cert=…,key=… TCP:<gateway>:<s3-port>`
   (note: `OPENSSL-LISTEN` + `TCP:` is the two-address form — the three-address
   `TCP-LISTEN … OPENSSL-LISTEN … TCP:…` form is rejected with "exactly 2 addresses
   required"); and build a test-only restic image that trusts the CA
   (`FROM restic/restic:latest` + `COPY ca.pem /usr/local/share/ca-certificates/` +
   `RUN update-ca-certificates`), selected via `config('backup.restic_image')` — the
   only injection point the production env-builder leaves open. With that in place
   `restic cat config` against the plain store succeeds in 0.5s and `restic init`
   proceeds; on this host `init` then failed with
   `client.BucketExists: The specified key does not exist` (s3mock), which is why
   `localstack/localstack:3.8` (locally present, faithful `HeadBucket` +
   `GetBucketLocation`) is the next store to try.
3. With `stack=UP` and `restic init` green, the five scenarios need no further work:
   T-B1 asserts the snapshot exists in the store by id (`total_files_processed ≥ 3`,
   one `db_dumps` entry `ok`, `cat config` before `init` in the recorded command log);
   T-B2 restores into a fresh tree and byte-compares `notes.txt` and `blob.bin`;
   T-B3 `pg_restore --list` **and** loads the archive into a fresh database and compares
   row labels; T-B4 asserts the three Recovery Score components from the real manifest;
   T-B5 runs real `forget --prune` and checks the snapshot survives.
4. Teardown is automatic on every path (`LiveRun::shutdown()` + a
   `register_shutdown_function` backstop, because `afterAll` does not run when a suite
   dies of a fatal error). Confirm with `docker ps -a | grep stratum-`.

### Reconciliation with the recorded p18b counts

p18c re-ran the default suite rather than trusting the close-deck numbers: **the counts
match exactly** — 1772 tests / 1761 passed / 0 failed / 11 skipped, phpstan green, pint
green (p18c round 4 deck, `rounds/4/gates.json`). No count moved, so no divergence needs
explaining. The one structural change p18c makes to the E2E surface is that the five
`e2e-live` tests moved from *skipped-because-broken* (at `d509d5f` the group died with
`Error: Using $this when not in object context` at
`tests/Feature/E2E/BackupPipelineLiveE2ETest.php:58` — str-179 shipped it non-functional,
so no prior Tier B evidence existed at all) to *skipped-because-unreachable-here*, with
the reason naming the real blocker.

---

## 6. Failure matrix

| # | Failure | Current behaviour | Detected? | Recoverable? | User impact |
| --- | --- | --- | --- | --- | --- |
| A | Worker dies after the QUEUED row is created, before pickup | Row stranded; `CreateBackupJob`'s daily guard returns at `:168` before the reap at `:214`; no scheduled reaper | Only on a later tick, and only to skip | **Yes, next day** | **Whole day's backup silently lost** (B2E-3) |
| B | Worker dies mid-`docker inspect` poll | Heartbeat stops; `StaleInFlightBackupReaper` reaps on `updated_at` age (`:59-66`) | Yes | Yes — next tick re-dispatches | Run shows FAILED with the reaper's note; snapshot may be unindexed in the repo |
| C | Worker SIGKILLed by Horizon mid-restic-poll | `RunBackupPlanJob::$timeout = 7200` equals the poll budget `:41`/`:392`, and dumps run *before* restic (`:114` before `:133`) | Only via the heartbeat reaper, later | Yes | Backup row lingers RUNNING past the kill; a slow-but-healthy backup is lost (P2-3) |
| D | Worker SIGKILLed mid-restore-test | Same arithmetic, worse: 7200 restore + 300 health = 7500 in a 7200 job; the reaper keys on `started_at` and **reaps the live run** | Yes — falsely | Yes | False "process died mid-run" on a slow run; clobbered `rto_seconds` (B2E-2) |
| E | SSH drops after the remote container started | `pollContainer` fails; an empty/unparseable inspect result reads as `running: false`, then teardown runs `docker logs` + `docker rm -f` | **No** | Only by luck | **A live backup container is killed mid-run**; possible unindexed snapshot (B2E-9 / P2-2) |
| F | Docker daemon restarts mid-poll | Same as E — indistinguishable from exit | **No** | No | Same; plus the next tick's `docker ps -q` fails and detection reads as "no databases" (B2E-1) |
| G | Destination unreachable | `docker run` fails to launch; error message is redacted at the source | Yes | Yes | Backup FAILED with a clear message |
| H | Repository locked by a concurrent prune | The restic container exits non-zero; tail error persisted (redacted) | Yes | Yes | Backup FAILED. But `CleanupOldBackupsJob:92-114` re-throws on the first locked repo, so retention for the whole destination stops (P2-19) |
| I | Disk full on the staging dir | `docker run -v` fails or the dump write fails; dump recorded non-`ok`, all-failed guard trips | Yes | Yes | Backup FAILED, or COMPLETED-with-skips if only some dumps failed |
| J | Malformed Docker JSON | Parser fails open — inspect-fail ⇒ "exited" ⇒ kill; `docker ps` fail ⇒ `[]` ⇒ silent no-dumps | **No** | — | **Silent data-loss claim** (B2E-1, B2E-9) |
| K | Clock/timezone edge on a non-UTC plan | Windows derived in plan tz, converted to UTC; both arms (`:146-147`) | Yes | Yes | Correct — P2-4 closed, with tz matrix tests |
| L | Redis down at dispatch | `BackupQueueHealth::online()` is now consulted before manual dispatch | Yes | Yes when it fires | Scheduled path relies on the job landing; `withoutOverlapping` is still absent (P2-10) |
| M | Stranded QUEUED row blocks the partial unique index | New QUEUED row rejected; runner never admitted, so its own reaper never runs | Yes (exception caught, `CreateBackupJob.php:221`) | **Not the same day** | Schedule consumed for the day (B2E-3) |
| N | Two workers, same backup | Partial unique index (`:2026_10_02_000002`) | Yes | Yes | Closed — P2-6 |
| O | Restore with a stale/empty `snapshot_id` | Unfiltered `restic snapshots --json` ⇒ `data[0]` = oldest snapshot's roots | **No** | No | **Wrong data restored** (B2E-10) |
| P | Restore target `target_path` tampered | Field is fillable and used verbatim; no live dynamic-write path reaches it | No | n/a | Defense-in-depth gap only (P2-13) |
| Q | Mailer throws on the success path | Notification is inside the post-COMPLETED `try` (`BackupRunner.php:174-182`) | Yes | No | Backup exists in the repo but is recorded FAILED (P2-18) |

---

## 7. Test-suite quality

### Mock-land

The suite is structurally sound but its fixtures encode optimistic contracts in exactly
the two places the prior review said the worst bugs hid:

- **Detection fixtures return only the happy shape.** `DatabaseContainerDetectorTest.php`
  covers successful parses; nothing feeds a *failed* `docker ps -q` or a *failed*
  `docker inspect` into `detectDatabases()`. That is the entire B2E-1 surface.
- **`BackupRunnerTest.php` stubs `docker ps` output as plain names** rather than IDs
  (the prior review's note at `:283`). The live code now splits on whitespace and
  expects IDs, so the fixture is at best out of date and at worst still encoding the old
  contract. **I did not open the current fixture bodies in this round** — treat this row
  as unverified and let p18b settle it.
- **`mock-land` in the score tests.** `RecoveryScoreCalculatorTest.php`,
  `RecoveryScoreModifiersTest.php` and `RecoveryScoreWorkedExamplesTest.php` drive the
  calculator through hand-built `manifest` arrays, so `derivedExcludedScore` is never
  exercised against a manifest a real `BackupRunner` would have produced. B2E-5 lives in
  that gap.
- **Reaper tests cover only ownerless rows.** Both
  `StaleInFlightVerificationReaperTest.php` and
  `StaleInFlightRestoreReaperTest.php` assert that *stale, abandoned* rows are reaped.
  Neither asserts that a *live* row with a fresh heartbeat survives — which is the only
  test that would have caught B2E-2, and the test 17j added for backups but 17k did not
  add for verification.
- **Migration-blind.** No test asserts the presence of the partial unique indexes or of
  any supporting index, so B2E-6 is invisible to the suite.

### Coverage holes

1. No failed-detection test anywhere (B2E-1).
2. No nested-DERIVED-under-included-PERSISTENT score test (B2E-5).
3. No reaper-vs-live-heartbeat test for verification (B2E-2).
4. No stranded-same-plan-QUEUED scheduling test (B2E-3).
5. No "newest plan disabled, older plan enabled" scheduling test (B2E-4).
6. No empty-`snapshot_id` guard test (B2E-10).
7. No budget-arithmetic assertion that a job's `$timeout` exceeds the sum of its
   internal poll budgets — the check that would have caught P2-3 and B2E-2 as a class.
8. No timezone-independent test for the daily guard **ordering** versus the reaper
   (B2E-3); 17l's matrix covers the window math only.
9. No adversarial `*_FILE`-secret fixture (B2E-8), no warning-free assertion for
   `MYSQL_ROOT_PASSWORD` (B2E-7).
10. No `EXPLAIN`/index assertion for the hot-path queries (B2E-6).
11. Postgres-specific paths are unit-tested against hand-built env maps only; no live
    Postgres was exercised, so `COULD-NOT-VERIFY` remains for runtime behaviour.

### The suite is currently red on two tests unrelated to the backup pipeline

Recorded because it is the gates evidence for this task, and because a red baseline
changes how the deck should be read:

- `tests/Feature/Auth/RegistrationTest.php` — both tests fail. They assert `/register`
  returns 404 on the premise that self-registration is closed, but they never establish
  that premise themselves (no config override, no feature toggle).
- `dd749a8` ("close public self-registration", p12) removed
  `Features::registration()` from `config/fortify.php` and added these tests;
  `18eb1dc` ("enable Fortify registration", 2026-10-03) re-added it in a **one-line
  config-only commit** and did not update the tests. `config/fortify.php:164` now
  enables registration unconditionally, with no env var or conditional, so
  `/register` returns 200 (GET) and 302 (POST) in every environment.
- **Verified independent of this review**: with this report file removed from the tree
  entirely (`git status` clean), the same two tests fail identically. A markdown file
  cannot affect a PHP route assertion.
- **The phase-17 green claims remain valid.** `079d6e5` (17m) is an ancestor of
  `18eb1dc`, so every "full deck green: pest N" report from phase 17 predates the
  regression. The baseline pinned for this review (`6a86369`) is simply already red.
- **Deliberately not fixed here.** `config/fortify.php` is under `config/`, which this
  task forbids editing, and the fix is a product decision, not a review output: either
  the guard tests must be updated/removed, or the tests must establish the disabled
  premise explicitly (e.g. `Features::registration()` removed from the config at runtime)
  so they test the behaviour rather than the ambient configuration. Referred to the
  master.

Neither failing test touches the backup pipeline, so no reconciliation verdict or
finding in this report is affected.

### What the suite gets right

Worth recording, because it is the reason the phase-17 fixes are trustworthy: the
timezone matrix (east and west of UTC, each pinned to the discriminating band), the
partial-unique-index race tests (`BackupRaceConditionTest.php`,
`RestoreRaceConditionTest.php`), the cron-overflow test that catches the *real* case
(`0 0 30 2 *`) after the phase doc caught a dead test on the spec's `0 31 2 *` example,
and `CredentialLeakRegressionTest.php`. Those are mutation-proven rather than
green-by-construction, and they are the pattern the missing tests above should follow.

---

## 8. Design improvement candidates

Each is labelled with what justifies it. "Finding" means a finding above forces it;
"taste" means it is a structural preference with no finding behind it, and I say so.

### 8.1 A single `RemoteProbe` seam for container lifecycle — **finding (B2E-9, P2-2, P2-1)**

**Problem**: three call sites interpret `docker ps`/`docker inspect` output
independently — `BackupRunner::detectDatabases()`, `ResticWrapper::pollContainer()`,
`StorageDiscoveryService` — and they disagree about what a failure means. One treats a
failed listing as "empty", another as "exited", the third correctly as an error. That
disagreement is the whole of B2E-1, B2E-9 and P2-2.

**Candidate**: one collaborator that returns an explicit result type —
`Ok(parsed)` / `Failed(reason)` / `Unavailable(reason)` — with `Failed` never
coalescing into a valid-looking empty list, and `Unavailable` never coalescing into
`running: false`. Every caller is then forced by types to say what an unknown means.

**Tradeoff**: a new module and a migration of three call sites; behaviour changes at
each, so each needs its own test. **Size**: medium.

### 8.2 Resolve-once-then-pass-down for score inputs — **finding (B2E-11, B2E-5)**

**Problem**: `calculate()` re-resolves the same two rows five times, and each component
independently re-derives "the latest finalized plan" (`:334-342`), which is how
`derivedExcludedScore` ended up comparing against a root list no single component
questioned.

**Candidate**: a small `ScoreInputs` value object resolved once per calculation
(latest COMPLETED backup, latest PASSED restore test, latest finalized plan, active
advisory), with components as pure functions of it. B2E-5 then becomes a question asked
in one place, where it can be answered properly against the snapshot's file list.

**Tradeoff**: changes every component's signature; low risk, purely internal.
**Size**: small-medium.

### 8.3 Snapshot-content inspection as a first-class step — **finding (B2E-5, B2E-10)**

**Problem**: both the score and the restore reason about snapshot *contents* but only
ever see path *roots* recorded at backup time. Every correctness question about "was this
data actually in there" bottoms out in that root list, which cannot answer it.

**Candidate**: a `SnapshotInspector` over `restic ls --json` that answers membership
questions for a set of paths, used by `derivedExcludedScore` and by restore's include
resolution. It costs one extra remote call per score and makes B2E-10's empty-id class
fail loudly at the same seam.

**Tradeoff**: adds a remote round-trip and a restic-output contract to test — the exact
class of contract the prior review says must be tested against realistic samples.
**Size**: medium.

### 8.4 One reaper contract for all three pipelines — **finding (B2E-2)**

**Problem**: three reapers, three key columns (`updated_at`, `updated_at`, `started_at`),
two threshold-resolution idioms, and no shared notion that "a reaper must never reap a
row with a live heartbeat". The backup/restore pair got it right; verification got it
wrong, and nothing in the code or the tests would have said so.

**Candidate**: a single `InFlightGuard` taking `(model, scope, heartbeatColumn,
thresholdKey)` with a heartbeat-writing helper the runners call in their poll loops.
Then a reaper-vs-live-run test can be written once and run three times.

**Tradeoff**: an abstraction over three near-identical classes; the payoff is that the
next pipeline cannot get it wrong silently. **Size**: medium.

### 8.5 Budget declarations that cannot drift — **finding (B2E-2, P2-3)**

**Problem**: a job's `$timeout` and the config budgets its phases poll against are
declared in different files, in different units, with no relationship asserted. Both
P2-3 and B2E-2 are that missing assertion, and both were recorded as *delivered*.

**Candidate**: each job declares its phases' budgets; a test asserts
`$timeout > sum(phase budgets)` per job. The P2-3 class becomes a red test rather than a
code review catch.

**Tradeoff**: needs a stable way to enumerate a job's phases — a small convention, not
a framework. **Size**: small.

### 8.6 Explicit scheduling-intent resolution — **finding (B2E-3, B2E-4)**

**Problem**: "which plan is this server backing up, and is it enabled?" is answered by
a SQL filter and a PHP `groupBy` in the wrong order (B2E-4), and the ordering relative
to the in-flight reaper is an accident of line numbers (B2E-3).

**Candidate**: one `resolveDuePlans(user, now)` that returns the newest finalized plan
per server with its enablement resolved, and runs the reaper before any guard. Both
bugs become ordering mistakes inside one function with one test.

**Tradeoff**: small function, but it concentrates logic the phase-17 items spread
across two fixes. **Size**: small.

### 8.7 Tenant-scoped fan-out for scheduled jobs — **taste, with P2-9 behind it**

**Problem**: `CreateBackupJob` and `CollectStorageMeasurementsJob` iterate all tenants
under a 60s budget, so tenant count silently determines who gets serviced.

**Candidate**: dispatch per tenant. **This is taste** — P2-9's fix is defensible on its
own merits and 17k already bounded it, so I would not block on it. **Size**: small.

### 8.8 Rejected

- **An agent-based `ServerExecutor`** — deferred by `docs/architecture.md`; nothing in
  this review argues for revisiting it.
- **Persisting a `BackupRecommendation`** — forbidden by rule 6; the B2E-5 fix belongs
  in the calculator, not in a new entity.
- **A background "reconcile snapshots" service** — the idea is right (8.3) but as a
  standalone scheduled service it duplicates the existing verification cadence. Folded
  into 8.3.

---

## 9. Suggested remediation batching

Names and dependencies only. **No tasks created, no build-order edited.**

### Batch A — must-fix, correctness of the claim

1. **A1 · detection-failure-is-not-absence** (B2E-1, first half). Fail closed on a
   failed `docker ps -q` / `docker inspect`. *No dependencies.* Best done alongside 8.1
   if that lands first; otherwise a standalone two-line change with its own test.
2. **A2 · score must not reward unverifiable absence** (B2E-1, second half). Distinguish
   "no database" from "dumps empty" and "detection unverified" in
   `dbDumpIntegrityScore`/`calculateFoldedWeight`. *Depends on A1* for the sentinel.
3. **A3 · derived-exclusion truthfulness** (B2E-5). *Depends on A2* and on the
   resolve-once shape of 8.2.
4. **A4 · verification heartbeat + budget** (B2E-2). Heartbeat the run in the poll loop,
   key the reaper on `updated_at`, reconcile the 7500-vs-7200 arithmetic. *No
   dependencies*; folds in 8.4 and 8.5 if those are taken.

### Batch B — must-fix, scheduling correctness

5. **B1 · reap before the daily guard** (B2E-3). *No dependencies.* Smallest high-value
   diff in the review.
6. **B2 · newest-plan-before-enabled-filter** (B2E-4). *No dependencies.*
7. **B3 · scheduling-intent resolution** (8.6) covering B1+B2 together. *Depends on B1
   and B2*; skip if B1 and B2 land separately.

### Batch C — should-fix, fail-opens and correctness

8. **C1 · tri-state container probe** (B2E-9, P2-2) — this is 8.1's first caller.
   *No dependencies.*
9. **C2 · empty snapshot id guard** (B2E-10). *No dependencies.*
10. **C3 · mysql credential null guard** (B2E-7). *No dependencies.* Trivial.
11. **C4 · notification outside the completion try** (P2-18). *No dependencies.*
12. **C5 · prune loop log-and-continue + in-flight coordination** (P2-19). *No
    dependencies.*
13. **C6 · advisory determinism + ACTIVE filter** (B2E-13 / P2-14). *No dependencies.*

### Batch D — should-fix, schema and efficiency

14. **D1 · hot-path indexes** (B2E-6). *No dependencies.* Schema-only; note the
    production caveat already recorded for `2026_10_02_000002` (duplicate in-flight rows
    would block index creation).
15. **D2 · score inputs resolve once** (B2E-11, 8.2's mechanical half). *Best after A3*,
    since A3 changes what the components read.

### Batch E — needs a doc decision before code

16. **E1 · `*_FILE` secret support** (B2E-8). *Blocked on a `docs/backup-model.md` §2
    decision* — support it or document the limitation. Do not code first.
17. **E2 · ADR 0001 amendment** for the restore/verification extension. Named as an
    explicit residual in the phase-17 doc and still unwritten; without it the ADR's "all
    backup paths" title understates shipped behavior. Pairs with A4.
18. **E3 · S3 endpoint scheme semantics** (B2E-18). *Blocked on a decision nothing in
    `docs/` covers* — may an `http://` endpoint keep its scheme in the restic repository
    URL, or must every S3-compatible endpoint be TLS? Do not code first. The two halves
    are independently landable once decided: the bounded-probe-budget half (fold into
    A1's spirit, fail fast instead of after 7200s) and the scheme/validation half (a
    `ResticRepositoryTest` case plus one form rule).
**Resolved (task-371):** an explicit `http://` or `https://` endpoint scheme is preserved in the restic repository URL; see `docs/backup-model.md` D3.
19. **E4 · Tier B as a CI gate.** *Blocked on the same decision as E3, or on a fixture* —
    a TLS-capable S3 server plus a restic image carrying its CA. Until one of those
    exists, `e2e-live` stays a deliberately-invoked group rather than a gate, which
    means the round trip stays unproven on every host that does not have one.

### Ordering note

A1+A2 are the only items where a user is currently told a false thing about their data.
They should not wait on any of the structural work — A1 is a fail-open branch and A2 is
a scoring branch, both individually landable in an afternoon with their tests. The
8.1/8.2/8.3/8.4 refactors make the *class* of bug go away, but four of the five must-fix
findings can be fixed directly without them.

---

## 10. Considered and dropped

Recorded so the next round does not re-derive them.

- **Repository credentials leaking through URL userinfo.** I expected to find this:
  `CommandRedactor` masks `-e KEY=value` and `--password`, but has no rule for
  `https://user:pass@host` inside a string. It does not fire because
  `ResticRepository::buildRepositoryUrl()` produces a credential-free URL
  (`ResticRepository.php:60-91`) and every S3/B2 credential goes through
  `AWS_ACCESS_KEY_ID` / `AWS_SECRET_ACCESS_KEY` / `B2_ACCOUNT_KEY` env vars
  (`:118-136`), each rendered as `-e KEY='…'` and therefore masked. **Dropped — no
  reachable vector.**
- **`restore()` losing its heartbeat.** `RestoreRunner.php:89` calls
  `snapshotPaths()` without a 4th argument while `:151` passes `$restore->getKey()` to
  `restore()`. I was ready to call the first a P1, but `snapshotPaths` is bounded by the
  ~30s SSH read timeout — three orders of magnitude below the 7200s reap threshold — and
  omitting the id is *correct*, since that parameter heartbeats the `backups` table and a
  restore id in it would write the wrong row. **Dropped — good code, not a bug.**
- **`Restore::$fillable` mass assignment of `target_path`** (P2-13). Still a real
  hardening gap, but I grepped every dynamic-write call site in `app/` and `resources/`:
  the only `update()` calls are fixed literal arrays in runners and jobs, and the only
  `fill()` calls are `$this->server->fill($validated)` and `$this->user->fill($validated)`
  in two Livewire pages. No client input reaches a Restore column today. Kept as
  STILL-OPEN defense-in-depth, **not** escalated to a live vulnerability.
- **Job-level `Log::error(['error' => $e->getMessage()])`** in `RunBackupPlanJob` and
  `RunRestoreJob`. These look unredacted, but `SshConnection::exec()` redacts at the
  source seam (`SshConnection.php:163-165`) and the `ResticWrapper` messages that reach
  them embed `tailErrorOutput()`-processed tails, not raw commands. **Dropped — the
  ADR 0001 decision-4 posture actually holds.**
- **"No indexes anywhere on the hot tables."** My first reading of the three create
  migrations produced exactly this claim. `harden_domain_schema.php:99-100, 107-108`
  adds `restores.target_server_id` and `backups(server_id, destination_id, status)`.
  Narrowed to B2E-6, which is what survives: `verification_runs` has no index, and the
  restore reaper's predicate is not covered.
- **Per-user starvation as a P1.** B2E-12 is real, but a lost minute is not a lost
  backup the way B2E-3 is, and 17k already bounded the job. Kept at P3 / idea.
- **Migration replay of partial unique indexes on production data.** The known caveat in
  the phase-17 doc (pre-existing duplicate in-flight rows would fail index creation) is
  a deployment risk, not a code finding. Noted in Batch D, not raised separately.
- **Writing the ADR 0001 amendment** (§9 E2). A doc change, and this review is
  read-only — recommended, not performed.
- **Anything requiring a live host, a live Postgres, or a real Horizon SIGKILL.** Not
  attempted; every such claim is marked COULD-NOT-VERIFY or COULD-NOT-EXERCISE above
  rather than asserted.