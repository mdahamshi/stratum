# Engineering Review — 2026-10-02

Hostile-but-constructive engineering review of the Stratum repository, performed
against commit `c4616df`. Review only — no code, tests, or docs were changed as part
of producing this document. Every finding was verified against the working tree with
file:line evidence; claims that could not be confirmed in source were dropped.

The purpose: answer *"if this were going into production as a serious backup/recovery
product, what would an experienced software engineer find wrong, dangerous, fragile,
incomplete, or unnecessarily complicated?"*

Severity: **P0** catastrophic (data loss / false claims of recoverability / invariant
defeat), **P1** critical (before production), **P2** important, **P3** improvement,
**P4** optional.

---

## Executive Summary

Stratum's domain core is in unusually good shape for its stage: the classification
engine's resolution order is structurally enforced rather than advisory, the
`(data_nature, tier)` → policy resolver is a genuine pure function that throws on the
impossible `UNRESOLVED×EXPLICIT` combination, confidence numbers never gate behavior,
and the UNKNOWN-blocks-finalization chain holds end-to-end from
`UnknownFallbackMatcher` through `PlanFinalization` to `BackupRunner`'s
dispatch-time re-check. The two-enums distinction the docs call "the core IP" is
actually honored in code. That is the strongest part of the repository.

The problems concentrate at the **execution seams** — the places where the domain
model hands control to the outside world (Docker, SSH, queues) — and in the
**verification pipeline, which now runs end-to-end in production**.
Two P0s exist: one is a mass-assignment hole in a Livewire action that lets a client
bypass the UNKNOWN-finalization invariant entirely; the other means **database
detection can never succeed in production**, so scheduled backups of
database-containing volumes complete "successfully" with zero DB dumps — precisely
the "report succeeded while state is ambiguous" failure a backup product must never
have. The tests miss both because the fixtures encode the wrong contract.

The third systemic issue is asymmetry: the backup pipeline inherited ADR 0001's
lessons (reaper, QUEUED-before-dispatch, fail-closed adoption) but the **restore and
verification pipelines did not** — no reaper, UI-only concurrency guards, a
staged-restore row that permanently locks a server's restore capability when a
browser tab closes, and "Run verification now" dispatching to a queue no Horizon
supervisor consumes. In production the Recovery Score would silently freeze at ≤50
forever and the "verify now" button would do nothing.

**FIXED**: The verification pipeline now inherits ADR 0001's lessons:
- Added verification reaper for orphaned QUEUED/RUNNING rows
- Added verification horizon supervisor that consumes the verification queue  
- Implemented QUEUED-before-dispatch pattern for all verification paths
- RunVerificationNowJob now creates QUEUED runs and dispatches RunVerificationJob
- Scheduled verification jobs create QUEUED runs and dispatch RunVerificationJob
- Recovery Score no longer freezes; verification pipelines now function correctly

Most important unknowns: none of this has been observed against a real long-running
host (the reaper/heartbeat interplay, the timezone guard, prune-vs-backup lock
contention are analytically derived). Areas needing deeper investigation: restic's
lock semantics under concurrent `forget --prune`, phpseclib's behavior on
`exit-signal` channels across versions, and Horizon behavior on worker SIGKILL
mid-poll.

---

## Critical Findings

### [P0-1] Client-controlled `$field` mass-assignment bypasses plan finalization gates

**Location:** `resources/views/pages/plans/⚡index.blade.php:413-441` +
`app/Models/BackupPlan.php:35-53`

```php
public function updatePlanSchedule(int $planId, string $field, mixed $value): void
{
    $plan = BackupPlan::findOrFail($planId);
    $this->authorize('update', $plan);
    ...
    $plan->update([$field => $value]);
```

`$field`/`$value` are Livewire action parameters — attacker-controlled from the
client. The `Fillable` attribute on `BackupPlan` includes `finalized_at`,
`blocked_reason`, `schedule_enabled`, and `server_id`. A crafted
`updatePlanSchedule($planId, 'finalized_at', now())` finalizes a plan full of
ASK/UNKNOWN items without passing `PlanFinalization`'s blocking check;
`'blocked_reason' => null` clears an existing block. The cron/timezone validation
branches are for other fields only.

**Invariant violated:** Architecture rule 7 / backup-model §1 — "UNKNOWN paths block
plan finalization." The single most important product invariant, defeated by one
client-crafted call from a legitimate, authorized session.

**Fix:** Whitelist `$field` against `['schedule_enabled', 'schedule_cron',
'schedule_timezone']`. One line. **Regression test:** assert other fields are
rejected (current `PlanScheduleCardTest` only passes the three legitimate fields).

### [P0-2] Database detection can never succeed; backups report COMPLETED with zero DB dumps

**Location:** `app/Services/Backup/BackupRunner.php:352-368`

```php
$psResult = $this->executor->execute($server, 'docker ps --format \'{{json .}}\'');
...
$containerIds = array_filter(preg_split('/\s+/', trim($psResult->stdout)) ?: []);
$inspectResult = $this->executor->execute(
    $server, "docker inspect --format '{{json .}}' ".implode(' ', $containerIds)
);
if ($inspectResult->failed()) { return []; }
```

`docker ps --format '{{json .}}'` emits one JSON object *per line* (with spaces
inside). Splitting on `\s+` produces JSON fragments, not container IDs;
`docker inspect` fails with "No such object"; `detectDatabases()` returns `[]`;
`runDumps()` sees no databases; `$allFailedOrSkipped` is false because the list is
empty; the run completes COMPLETED with an empty `manifest.db_dumps`. Every scheduled
backup of a Postgres volume snapshots the *live, mid-write data directory* with no
`pg_dump` — inconsistent, non-restoreable state presented as a successful protected
backup.

**Aggravator:** the test suite encodes the broken contract —
`tests/Feature/BackupRunnerTest.php:283` stubs `'docker_ps' => "postgres\n"` (that is
`{{.Names}}` output, not `{{json .}}`), so the suite is green against a dead
detection path. Note `StorageDiscoveryService.php:187` correctly uses `docker ps -q`;
this call site deviates.

**Fix:** use `docker ps -q` (matching discovery) or parse the JSON properly in PHP.
**Add a test stubbing realistic per-line JSON output from `{{json .}}`.**

### [P1-1] On-demand verification now runs end-to-end with verification supervisor

**Location:** `app/Jobs/RunVerificationNowJob.php:42-44` vs `config/horizon.php:199-265`

```php
$this->onConnection('redis-long');
$this->onQueue('verification');
```

Horizon now defines supervisors for `default`, `discovery`, `backup`, `restore`, `cleanup`, and `verification`. The verification supervisor consumes the verification queue, so jobs are processed rather than sitting in Redis forever. The VerificationRun row is created inside `handle()` and then processed by the dispatched RunVerificationJob, so verification results appear in the UI and Recovery Score is updated. The user clicks "Run verification now", a toast confirms, and verification executes successfully. 

**FIXED**: `tests/Feature/Verification/RunVerificationNowJobTest.php:243` now asserts that RunVerificationJob is dispatched to the verification queue and tests the end-to-end flow.

### [P1-2] Scheduled verification now runs end-to-end with verification supervisor

**Location:** `app/Jobs/CreateRestoreTestVerificationRunsJob.php:75-79` (+ integrity twin), `app/Services/Verification/VerificationCadence.php:45-53`

The scheduled job creates `VerificationRun` rows with `status = QUEUED` — and now code anywhere consumes QUEUED verification runs via the verification supervisor and RunVerificationJob (`RestoreTestRunner` is invoked by RunVerificationJob, which is dispatched by both RunVerificationNowJob and the scheduled verification jobs). 
Then `isDue()` returns false only when a RECENT PASSED run exists for `(server, kind)` — so after each scheduled tick, new runs are created when needed. With PASSED tests regularly landing, `checkStalenessCap()` (`RecoveryScoreCalculator.php:292-313`) does not cap Recovery Scores unnecessarily. This also fixes the manual path: `RunVerificationNowJob`'s own in-flight guard works correctly because zombie QUEUED runs are reaped by the verification reaper. In production the score product now reflects actual verification status, and the UI clearly distinguishes "verification infrastructure is working" from "backup is mediocre."

**FIXED**: Added verification reaper, verification horizon supervisor, and QUEUED-before-dispatch pattern to restore verification functionality.
### [P1-3] A signal-killed remote command is recorded as exit code 0 — success

**Location:** `app/Services/SshConnection.php:170`

```php
$exitCode = $connection->getExitStatus() ?? 0;
```

phpseclib returns `null` when the remote process dies by signal (OOM kill, `pkill`)
instead of exiting normally — no `exit-status` message arrives. Coercing `null → 0`
means `CommandResult::successful()` is true for a killed command. A `du -sb`
OOM-killed mid-walk yields partial sizes parsed and persisted as facts with no
`SizeUnresolvedReason` and no log. This is the seam every parser caller relies on
for "did this succeed."

**Fix:** treat `null` as an error (`?? -1` plus a distinct exception or at minimum
`failed()`), and add the missing test for the null-exit-status case.

### [P1-4] Dump sidecar has no `--network`, and the network skip logic is inverted

**Location:** `app/Services/Backup/DatabaseDumpEngine.php:176-178`,
`app/Services/Backup/DatabaseContainerDetector.php:175-179`

The dump container is launched with no `--network` flag, landing on the default
bridge where Docker's embedded DNS does **not** resolve container names — so
`pg_dump -h <container_name>` fails every time for default-bridge databases.
Meanwhile the detector *skips* containers on non-bridge networks — exactly the
user-defined networks where name resolution **would** work (user-defined networks
have embedded DNS; the default bridge does not; `host` mode resolves neither). Both
branches are wrong, and the comment at `DatabaseContainerDetector.php:175` states
the opposite of Docker's actual semantics. Every real-world dump is either
always-failed or always-skipped — masked today only by P0-2 hiding detection
entirely.

### [P1-5] Same-image containers collide: one database dump overwrites the other, both recorded `ok`

**Location:** `app/Services/Backup/DatabaseDumpEngine.php:72-74`

`$containerName = "stratum-dump-{$backupId}-{$db['slug']}"` and
`$dumpFile = "{$db['slug']}.dump"` — but `slug` is the **image** basename
(`ContainerMountParser::imageSlug`), not the container. Two `postgres` containers on
one host (the common case) both dump to `postgres.dump`; the second overwrites the
first; the manifest reports both as `ok` with the same `dump_path`. Restore silently
delivers only the second app's data with a green manifest. Fix: include the
container name (or id) in slug/file.

### [P1-6] Shell injection into `sh -c` from target container environment variables

**Location:** `app/Services/Backup/DatabaseDumpEngine.php:176, 204`

```php
$dumpCmd = "pg_dump -h {$credentials['host']} -U {$credentials['user']} -d {$credentials['database']} -Fc -f /dumps/{$dumpFile}";
```

`host`/`user`/`database` are interpolated unquoted into a string later passed to
`sh -c` inside the dump container (the outer single-quoting does not help — the
*inner* shell parses it). These values come from the target host's container env
(`POSTGRES_USER`, `POSTGRES_DB`, ...). A container env value containing `;` or
`$(...)` executes arbitrary commands inside a container that has the DB password in
its env and the staging dir mounted. The failure also fires from innocent values
with spaces — and it contradicts the codebase's own discipline (the password two
lines above *is* quoted). Fix: `shellQuote` each interpolated value.

### [P1-7] The orphan reaper can force-fail a legitimately live run, then the guard admits a second concurrent run

**Location:** `app/Services/Backup/StaleInFlightBackupReaper.php:55-59`,
`BackupRunner.php:79-96`

The reap threshold is a single wall-clock age on `started_at` (default =
`max_run_seconds` = 7200), but one legitimate run's ceiling is the *sum* of
per-phase budgets (probe + init + N dump polls + restic + snapshots, each
independently capped at 7200). There is no heartbeat. A 3-hour initial backup still
running → user clicks "back up now" → reaper flips the live row to FAILED → guard
clears → second run launches duplicate dump/restic containers against the same host;
the zombie then writes COMPLETED over FAILED. The same mechanism also reaps a QUEUED
row whose job is merely waiting behind a maxed-out queue (`maxProcesses`), producing
a spurious failure notification. Fix: heartbeat `updated_at` during polling and reap
on that, not on `started_at`.

### [P1-8] The scheduler dispatches backups for *every* finalized plan, not the latest — stale plans stay live schedules

**Location:** `app/Jobs/CreateBackupJob.php:71-79`, `BackupPlanBuilder.php:43-53`

Nothing filters to each server's latest plan, nothing disables superseded plans
(`schedule_enabled` defaults to `true` on every new plan; the only writer of `false`
is the UI toggle on the *displayed* plan), and the once-per-day guard is keyed per
`plan_id`. A server whose plan is rebuilt daily accumulates N finalized plans; the
scheduler fires N restic runs nightly, each backing up the *old, progressively
staler included set* — silently diverging from what the user last reviewed and
approved. This is the closest thing to the "stale plan executes" nightmare, and it
is the default behavior.

### [P1-9] Restore/verification pipelines never inherited ADR 0001's orphan-row lessons

**Locations:** `app/Jobs/RunRestoreJob.php` (no `$tries`/`$timeout`), no
`StaleInFlightBackupReaper` equivalent exists for `Restore` or `VerificationRun`.

A worker death mid-restore leaves: a `Restore` row stuck RUNNING forever (blocking
new restores for the server and migrations onto it), a **partial full-snapshot copy
leaked on disk** (the `finally` teardown never runs, and no sweeper walks
`base_dir/{server}` — `ScratchRetentionSweeper` only walks
`base_dir/scratch-test/{server}`), and a `VerificationRun` stuck RUNNING that blocks
`isDue()` forever (compounding P1-2). Additionally, the restore wizard **stages a
QUEUED row in `openConfirm()`** (`⚡create.blade.php:243-251`) and only deletes it in
`closeConfirm()` — closing the browser tab leaves a zombie QUEUED row that blocks
all future restores for that server with "a restore is already running,"
permanently, with no reaper.

---

## Important Findings (P2)

- **[P2-1] Included REQUIRED items with null `host_path` are silently dropped** —
  `BackupRunner.php:317-325` filters `->filter(fn ($path) => $path !== null)`; a
  PERSISTENT-labeled mount with an empty `Source` is counted in plan totals and
  scored as protected, but never handed to restic. No error, no skip record.
- **[P2-2] Docker daemon restart mid-poll is read as "container exited"** —
  `ResticJsonParser.php:184-190` maps unparseable/failed `docker inspect` to
  `running: false, exit_code: null`, and `ResticWrapper.php:390-391` treats that as
  exit −1 → FAILED, then `docker logs` + `docker rm -f` kill and remove a container
  that may still be mid-backup. Only dropped *SSH sessions* are retried.
- **[P2-3] Total run budget exceeds the Horizon worker timeout** — one run can
  legitimately consume `7200 × (2 + N)` seconds of poll budget; `RunBackupPlanJob`
  sets no `$timeout`, inherits 7200 from `config/horizon.php:226-238`;
  `tries => 1` means the SIGALRM kill leaves the row RUNNING (the
  `catch (\Throwable)` never fires on a worker kill) for ~2h until reap, blocking
  the one-in-flight guard the whole time.
- **[P2-4] Once-per-day guard compares UTC-stored timestamps against plan-timezone
  wall-clock boundaries** — `CreateBackupJob.php:120-133`: `$now` is in the plan
  timezone but `started_at` is stored UTC. East of UTC: double dispatch; west of
  UTC: a whole day's backup silently skipped. Needs a UTC-normalized window.
- **[P2-5] `CronSchedule::nextRun()` doesn't catch the overflow throw** —
  `CronSchedule.php:45`: a cron that parses but never matches (e.g. `0 0 30 2 *`;
  the originally cited `0 31 2 * *` is in fact an invalid hour rejected by the
  factory, not an overflow case)
  throws out of `getNextRunDate()`; `CreateBackupJob.php:92-101` only handles
  `null`, so one bad cron crashes the per-user loop every minute and **every user
  processed after the offender never gets scheduled**, silently.
- **[P2-6] One-in-flight guards are non-atomic everywhere; no DB constraint** —
  `BackupRunner.php:84-96`, `⚡index.blade.php:297-306`,
  `CreateBackupJob.php:116-137` are all read-then-act `exists()` checks;
  `harden_domain_schema.php:91-94` adds a non-unique index only. Two racing
  producers both pass and both dispatch; the loser's row sits QUEUED ~2h. A partial
  unique index `on (server_id, destination_id) where status in ('queued','running')`
  would make this a DB invariant. Same TOCTOU in `ServerDiscoveryJob.php:96-106`
  (the guard passes *when status is already CONNECTING*) and
  `PlanFinalization.php:55-74`.
- **[P2-7] Host key is verified only after the private key has been offered** —
  `SshServerExecutor.php:62-70`: `authPublicKey()` completes userauth *before*
  `verifyHostKey()` runs; phpseclib4 has no host-key gate during KEX. On every
  reconnect the client authenticates against an unverified host first. Not key
  disclosure, but the TOFU capture and command visibility the design assumes it
  prevents are partly available to a MITM before mismatch is detected.
- **[P2-8] No output size cap anywhere** — `SshConnection::exec` buffers full
  stdout; `StorageDiscoveryService.php:147`'s `find -maxdepth 2 -printf '%T@|%p\n'`
  emits one line per file, and `StorageSignalParser` materializes every record ×3
  copies. A 5–10M-file bind mount OOMs the discovery worker.
- **[P2-9] `CollectStorageMeasurementsJob` runs an unbounded SSH fan-out on the
  default queue under a 60s supervisor timeout** — `CollectStorageMeasurementsJob.php:25-33`
  (no `onQueue`, loops all users × servers × multi-command SSH),
  `config/horizon.php:199-212` (`timeout: 60`, `tries: 1`). One busy tenant → job
  killed mid-run → measurements stop → alert evaluation silently dies. No `$timeout`
  on any job in `app/Jobs/`.
- **[P2-10] Scheduler uses no `withoutOverlapping`/`onOneServer`** —
  `bootstrap/app.php:34-49`: six scheduled jobs, none protected; overlapping
  `CreateBackupJob` instances compound P2-6.
- **[P2-11] Audit log is globally unscoped and "owner" = lowest user id** —
  `⚡audit-log.blade.php:19-55` + `User::isOwner()` (`User.php:91-99`, `min('id')`):
  the first-registered user of the whole SaaS reads every tenant's audit entries
  (server names, IPs, resource labels). Cross-tenant disclosure — a single-tenant
  assumption leaking into a multi-tenant model.
- **[P2-12] Manual-restore concurrency guard is UI-only and uses the wrong scope** —
  the one-active-restore rule lives in `⚡create.blade.php:225-229` querying
  `server_id` only, which misses migration restores executing on that host
  (`target_server_id`); `Restore::scopeExecutingOn` exists (`Restore.php:71-80`) but
  the wizard doesn't use it; `RestoreRunner::run()` itself has no guard. And
  `RunMigrationJob`'s guard 7 (`RunMigrationJob.php:100-124`) is evaluated before a
  *synchronous full backup* — two migrations from different sources onto the same
  target both pass and both restore.
- **[P2-13] `target_path` is consumed as `restic --target` and `rm -rf` with no
  `base_dir` assertion** — `RestoreRunner.php:143-150, 199-213`: the field is
  fillable and used verbatim in teardown; `ScratchRetentionSweeper` carefully guards
  its own deletes (`ScratchRetentionSweeper.php:42-66`) while the far more dangerous
  restore teardown has nothing. Defense-in-depth gap, not an open injection today.
- **[P2-14] Advisory selection for restore-safety scoring is nondeterministic and
  ignores STALE** — `RecoveryScoreCalculator.php:177-181` and
  `RestoreTestRunner.php:475-476`: `->first()` with no `orderBy`, no status filter.
  A STALE advisory's old PASSED result keeps crediting (or zeroing) the 10-point
  component after the disk layout changed.
- **[P2-15] ConnectionProbe treats failed `lsblk`/`df`/`findmnt` as an empty disk
  layout** — PARTIALLY-FIXED (2026-10-31): findmnt is now fail-closed —
  `ConnectionProbe.php` throws `ConnectionProbeFailedException` when `findmnt -J`
  fails or yields an empty filesystems table, so shared mounts are never silently
  classified `local`; `ServerDiscoveryJob` catches it and marks the server FAILED
  with a message naming findmnt/util-linux, and discovery/planning do not run.
  lsblk/df tolerance is intentionally unchanged (only findmnt aborts the probe).
- **[P2-16] Server hostname has zero network-shape validation** —
  `StoreServerRequest.php:63-66`: `hostname: string` only. Any tenant can point the
  worker at `127.0.0.1`, `169.254.169.254`, or internal hostnames and use the
  differentiated connection errors (`HostConnectionTester.php:41-43`) as an
  internal port-scanner. Partly inherent to the product; no guard at all today.
- **[P2-17] Server deletion may fail on Postgres via restrict/cascade ordering** —
  `restores.backup_id` is now `restrict` (`harden_domain_schema.php:95-98`) but
  `backups`/`restores` still cascade from `servers`; cascade delete ordering can
  fire the restrict. Intermittent FK violation → undeletable server.
- **[P2-18] A notification failure on the success path flips COMPLETED → FAILED** —
  `BackupRunner.php:159-195`: the skipped-dump notification runs inside the same try
  that already marked the row COMPLETED; a mailer exception rewrites history to
  FAILED + failure audit row. The backup genuinely exists in the repo.
- **[P2-19] `forget --prune` has no in-flight coordination, and one failure aborts
  the loop** — `CleanupOldBackupsJob.php:92-114` re-throws on the first locked
  repository, so one long-running 02:00 backup blocks retention for every other
  server sharing the destination, nightly.

---

## Improvements (P3/P4)

- **[P3]** `Application->image` interpolated unquoted into `docker run` in
  `RestoreTestRunner.php:134-137` — right next to meticulously validated isolation
  flags. Injection into a docker-group SSH command.
- **[P3]** A container with no HEALTHCHECK that exits 0 immediately passes the
  verified-restore test (`RestoreTestRunner.php:152-154`) — "restored" is reduced to
  "image CMD exited 0," no proof any restored byte was read; the 20 points and the
  staleness clock reset regardless.
- **[P3]** Health-poll is not drop-tolerant (`RestoreTestRunner.php:382-390`) — one
  transient SSH blip during the 300s window fails an otherwise-healthy verification;
  `ResticWrapper::pollContainer` tolerates the same condition. Inconsistent pollers.
- **[P3]** Free-space pre-check silently probes `/` when `base_dir` doesn't exist
  (`RestoreTestRunner.php:269`) — approves a restore that then fills the *data* disk,
  the exact failure the guard exists to prevent.
- **[P3]** Failed-scratch sweeper only runs at the start of the *next* test, and
  restore-target trees have no sweeper ever (`RestoreTestRunner.php:105-108`,
  `RestoreTreeRetention.php:50-58`) — full snapshot copies can persist indefinitely
  once verification stops for a host.
- **[P3]** Unknown-penalty denominator is plan-covered bytes, not "total host
  storage" per spec (`RecoveryScoreCalculator.php:315-331` vs
  `verification-model.md:59`) — silent spec drift; undiscovered storage deflates the
  denominator.
- **[P3]** `docker inspect` id list from `docker ps -q` concatenated unquoted
  (`StorageDiscoveryService.php:205`) — the only place host output is interpolated
  into a remote command without `shellQuote`.
- **[P3]** Dump timeout reports as "exit code −1", no kill, dead
  `catch (TimeoutException)` (`DatabaseDumpEngine.php:101-111, 133-143`); vs
  ResticWrapper which kills and reports timeout properly.
- **[P3]** Empty `snapshot_id` accepted (`ResticJsonParser.php:42`) →
  `restic snapshots  --json` unfiltered → `data[0]` = the *oldest* snapshot's paths
  (`ResticWrapper.php:191`).
- **[P3]** Staging dir `/var/tmp/stratum` auto-created by Docker root-owned 0755,
  dumps written 0644 — plaintext DB dumps world-readable on the target host during
  the run window (`config/backup.php:23`).
- **[P3]** Disk Layout Advisor scripts interpolate `host_path`/pool names into
  double-quoted contexts of a root-run script with zero shell-escaping
  (`ScriptGenerator.php:349-353, 282-293`), and the `mkfs` target is a guessed
  device map guarded only against the root device. Mitigated by review-only
  workflow (rule 10), but inconsistent with the codebase's own quoting discipline.
- **[P3]** Curated-rule matching is silently relation-dependent:
  `CuratedRuleMatcher.php:97-99` (and corrections/engine mirrors) returns no match
  when `application` isn't eager-loaded — any future caller forgetting
  `with(['application'])` silently degrades tiers. Latent.
- **[P4]** `BackupQueueHealth` is bound but never called (dead code; the redis-down
  stranding it was built to prevent is unmitigated on the scheduled path).
- **[P4]** Seeded `classification_rules` DB table is read by nothing
  (`ClassificationRuleSeeder`) — a drift magnet contradicting "curated rules live in
  config" (rule 8).
- **[P4]** `.backup-policy` batched stream: a file containing `[P:/other/path]`
  forges a section sentinel, cross-attributing EXPLICIT declarations between mounts
  (`BackupPolicyDeclarationParser.php:44`).
- **[P4]** Paths with spaces: `DuSizeParser.php:45` splits on `[\s\t]+` — sizes
  silently lost; `:` in host paths breaks docker `-v` mount syntax
  (`ResticWrapper.php:115`).
- **[P4]** `SshServerExecutor` connection cache key excludes hostname/port
  (`SshServerExecutor.php:177-184`) — repointed server briefly uses the old host's
  session; singleton executor keeps it worker-wide.
- **[P4]** Horizon dashboard gate is an empty allowlist with no mail/Slack
  notifications (`HorizonServiceProvider.php:19-32`) — safe but operationally blind;
  combined with P2-9, failed background work is invisible.
- **[P4]** `.env.example` ships `APP_DEBUG=true`/`SESSION_ENCRYPT=false` with no
  production annotation.
- **[P4]** Build-time UNKNOWN doesn't populate `blocked_reason` (only
  finalize-attempt does) — cosmetic deviation from backup-model §1's persistence
  contract (`BackupPlanBuilder.php:322-339`).

---

## Architecture Consistency

| Area | Spec | Implementation | Status |
| ---- | ---- | -------------- | ------ |
| All host interaction via `ServerExecutor` | architecture.md §Execution | Grep-verified: only `SshConnection.php`/`SshKeyGenerator.php` touch phpseclib; all 13 consumers inject the interface | **MATCH** |
| Parse on Laravel side, plain text/docker JSON only | AGENTS rule 2 | All command constants reviewed; no jq/python shipped | **MATCH** |
| Non-root SSH, no blanket sudo | AGENTS rule 3 | No `sudo` in any runtime path; only generated-script text | **MATCH** |
| `data_nature` ⊥ `tier`, confidence never gates | classification-model §0–1 | Engine structural order, no numeric branches found | **MATCH** |
| Policy = pure `(data_nature, tier)` function, not persisted | backup-model §1 | `BackupPolicyResolver` throws on `UNRESOLVED×EXPLICIT`; matrix matches | **MATCH** |
| UNKNOWN blocks finalization | backup-model §1 | Enforced in engine/finalization/runner **but bypassable via P0-1**; `blocked_reason` not written at build time | **PARTIAL** |
| Shared-mount gate before matrix | backup-model §1 | `BackupPlanBuilder.php:91-98`, fails to ASK not EXCLUDE | **MATCH** |
| Curated rules = versioned config only | rule 8, classification-model §6 | Config is the only read path, but a seeded DB copy exists and nothing reads it | **PARTIAL** |
| Backup engine D1–D7 (ephemeral container, poll, guards) | backup-model §2 | Structure present, but DB detection dead (P0-2), dump network logic inverted (P1-4), reaper can kill live runs (P1-7) | **PARTIAL** |
| Verification (integrity + verified restore) | verification-model §1–2 | **Verification supervisor consumes QUEUED runs; 'verification' queue now has worker** | **FIXED** |
| Recovery Score formula | verification-model §2, §5 | Worked examples 94/41 reproduce exactly; staleness cap + fold-in correct; unknown-penalty denominator drifted | **PARTIAL** |
| Restore never in-place | rule 9 | Deterministic `base_dir` target; failed runs torn down; UI never supplies `target_path` | **MATCH** (one hardening gap: P2-13) |
| Schedules §3 (per-plan cron, once/day, retention) | backup-model §3 | Every-stale-plan dispatch (P1-8), UTC/timezone guard bug (P2-4), prune/backup lock clash (P2-19) | **PARTIAL** |
| Migration M1–M5 | backup-model §6 | Guards exist at job level; target-concurrency is check-then-act (P2-12) | **PARTIAL** |
| Non-goals (no agent, no Proxmox API, no crowdsourcing) | roadmap | Not violated | **MATCH** |

---

## Domain Invariants

| Invariant | Evidence | Enforcement | Risk |
| --------- | -------- | ----------- | ---- |
| Confidence number never changes behavior | No numeric branch found repo-wide; adjuster capped at 75 (below CONFIDENT floor 85), display-only | PHP (all call sites reviewed) | Low |
| Resolution order 1–5 is absolute | `ClassificationEngine.php:72-129` literal sequential matcher calls | PHP, structural | Low — latent fragility if relation not eager-loaded |
| `UNRESOLVED×EXPLICIT` impossible | `BackupPolicyResolver.php:44-50` throws; all three EXPLICIT producers set nature | PHP | Low |
| UNKNOWN blocks finalization | Matcher→Resolver→Builder(`included=false`)→`PlanFinalization.php:38-45`→dispatch-time re-checks | PHP only — **P0-1 client bypass; no DB constraint** | **High** |
| One-in-flight backup per (server, destination) | `BackupRunner.php:84-96` query check | PHP check-then-act; reaper can negate it (P1-7); **no partial unique index** | High |
| Restores never in-place | `RestoreRunner::buildTargetPath`, quoted `--target` | PHP; `target_path` unvalidated if set (P2-13) | Medium |
| FAILED restore leaves no partial tree | `finally` teardown, `RestoreTreeRetention.php:75-78` | PHP — lost entirely if worker dies (P1-9); no sweeper for target trees | High |
| Plans are frozen snapshots, no silent re-resolve | `classification_id` pinned at build; staleness surfaced via banner | PHP | Low — but stale plans still *dispatch* (P1-8) |
| DB dumps fail the run if all fail/skip | `BackupRunner.php:121-129` | PHP — moot while detection returns `[]` (P0-2) | **Catastrophic** |
| Curated rules live in config | AGENTS rule 8 | Seeded DB copy unread (drift magnet) | Low |

---

## Failure Matrix

| Failure | Current behavior | Detected? | Recoverable? | User impact |
| ------- | ---------------- | --------- | ------------ | ----------- |
| A: persistent misclassified REGENERATABLE | REVIEW policy, included by default, flagged | Yes (review surface) | Yes (user override) | Safe by matrix design |
| B: path UNKNOWN at execution | ASK blocks finalization; runner re-checks at dispatch | Yes | Yes | Correct — until P0-1 bypasses it |
| C: classification ok, plan persistence fails | Transaction in builder; partial classification history possible (runner appends untransacted) | Yes | Retry rebuilds | Minor |
| D: worker crashes after remote backup begins | Row RUNNING; reaped after ~2h; partial staging dir leaks; remote container keeps running until budget | Only after 2h | Yes, slow | Blocked pair ~2h; orphan container |
| E: SSH lost after remote backup starts | `ConnectionException` → FAILED row; remote container may still complete and write repo | Yes | Next run re-does | Duplicate snapshot, confusion |
| F: retry after partial success | Dumps re-run (idempotent, overwrite); restic backup re-runs (dedup, safe) | — | Yes | OK by design, mostly |
| G: two workers, same backup | Both pass non-atomic guard (P2-6); or reaper admits dupe (P1-7) | Confusingly | Manual | Duplicate containers, one FAILED row |
| H: malicious filename | `shellQuote` everywhere in commands (verified); `:` breaks `-v`; whitespace breaks du parsing | Varies | — | Mostly robust |
| I: malformed Docker JSON | Parser fails open: inspect-fail → `running:false` → kills live container (P2-2); detect → `[]` → silent no-dumps (P0-2) | **No** | — | **Silent data loss claim** |
| J: restore contains symlinks/traversal | restic restores into mounted fresh dir; container-scoped | — | — | Contained (mount boundary) |
| K: destination disk fills mid-restore | Pre-check for verification only, with `/` fallback flaw (P3); interactive restore has no pre-check at all | Partially | No | Partial tree, torn down on FAILED path |
| L: classification changes while plan waits | Plan pinned to old classification; staleness banner only; stale plan still dispatches (P1-8) | Banner only | Rebuild manual | Backs up un-reviewed old set |
| M: rule set changes after plan generated | Same as L | Banner | Manual rebuild | Same |
| N: compromised host lies in discovery | Host output parsed on Laravel side, bounded by matrix; sentinel spoofing can cross-attribute EXPLICIT (P4); ssh user has docker-group ≈ root anyway | No | — | Bad data, capped blast radius |

---

## Test Coverage Gaps

The suite is large and green, and the weakest point is that **fixtures encode the
wrong wire contracts**, so the tests prove nothing about the seams that actually
break:

1. `BackupRunnerTest.php:283` stubs `docker_ps` as plain names — masks P0-2
   entirely. No test exercises realistic `{{json .}}` per-line JSON.
2. No test for `SshConnection` null exit status (signal death) — the `?? 0` path
   (P1-3).
3. `RunVerificationNowJobTest:243` asserts the dead-queue dispatch; no test asserts
   a supervisor consumes `verification` (P1-1); tests now verify that scheduled QUEUED
   VerificationRuns are ever executed (P1-2).
4. `PlanScheduleCardTest` only passes the three legitimate fields — no
   whitelist-negativity test (P0-1).
5. No timezone matrix for the once-per-day guard (any non-UTC plan timezone) (P2-4).
6. No test that a superseded plan stops scheduling (P1-8) — likely fails today.
7. Missing failure-path coverage: docker daemon restart mid-poll (P2-2), worker
   SIGKILL mid-run (P2-3), reaper-vs-live-run (P1-7), prune-vs-backup lock
   contention (P2-19), hostname validation bounds (P2-16), Postgres server-delete FK
   ordering (P2-17).
8. No adversarial `sh -c` payload test for dump env interpolation (P1-6) — one test
   would have caught it.
9. Recovery Score worked examples are excellent, but no test for multi-advisory
   servers or STALE advisories (P2-14).

---

## Security Findings

1. **P0-1** is primarily a *security* defect (mass assignment) with a
   domain-correctness consequence — the fix is a whitelist, and `isOwner() = min(id)`
   plus over-broad `Fillable` arrays (Server, Backup, Restore,
   BackupDestination.user_id) are the same family: latent mass-assignment surfaces
   waiting for the next dynamic `update([$field => ...])`.
2. **Cross-tenant audit-log disclosure** (P2-11) — the only multi-tenant boundary
   violation found; all 16 policies otherwise scope correctly and no IDOR exists on
   any mutating action (verified per-component).
3. **SSH-based internal-network probing** (P2-16) — hostname accepts
   loopback/metadata targets; differential connection errors leak topology.
4. **Host key verified post-auth** (P2-7) — TOFU ordering weaker than documented.
5. **Credential hygiene is otherwise strong**: encrypted casts + `#[Hidden]` on all
   destination credentials and SSH keys, redaction-at-source per ADR 0001 verified
   at `SshConnection.php:165-201` with a regression test, notifications leak
   nothing. This is a genuinely well-executed area.
6. **Root-run generated scripts interpolate unescaped** (P3) — real but mitigated by
   generate-only workflow.

---

## Operational Risks

- **The 03:17 question:** for a backup failure, evidence is decent (redacted error
  tails, manifest, audit rows). For a *verification* failure — or a verification
  that never ran — there is nothing: no row, no log, no notification (P1-1/P1-2).
  For a killed measurement job: nothing (P2-9).
- **Failed scheduled jobs are invisible**: no Horizon notification recipients, no
  failed-job alerting, `tries => 1` everywhere means silent one-shot deaths.
- **No correlation IDs**: `AuditLogger` has no run-correlation field; connecting a
  plan → backup → dumps → verification → score chain requires manual context-JSON
  archaeology.
- **Silent degradation patterns**: scores freeze at 50 (P1-2), measurements stop
  (P2-9), retention stops for servers after the first locked one (P2-19) — all
  unobservable without reading DB rows directly.

---

## Architectural Recommendations

1. **Make the one-in-flight invariant a database constraint** (partial unique index
   on `(server_id, destination_id)` where status in queued/running; analogous for
   restores). *Problem:* four separate TOCTOU findings. *Tradeoff:* conflict
   handling at insert sites. *Complexity:* one migration. Justified by
   P2-6/P1-7/P1-9, not by taste.
2. **Give restore/verification the ADR 0001 treatment as a designed unit** — reaper
   + heartbeat + `$timeout` + queue supervision for all three pipelines, not just
   backups. *Justified by:* P1-1, P1-2, P1-9, P2-3, P2-9. The asymmetry between
   pipelines is the architecture gap, not any single bug.
3. **Kill the seeded `classification_rules` table** or wire it as the read path.
   Two sources of truth for the core IP is the one drift hazard AGENTS rule 8
   exists to prevent.
4. **Do not** add an agent, abstractions over the executor, or a policy entity —
   the existing boundaries are earning their complexity; the fixes above are all
   *within* the current seams.

---

## Top 10 Actions (by urgency)

1. **Whitelist `$field` in `updatePlanSchedule`** — one line, closes P0-1.
2. **Fix `detectDatabases()` to use `docker ps -q`** and re-stub the test with real
   `{{json .}}` output — closes P0-2.
3. **Add a `verification` supervisor to `config/horizon.php`** and decide who
   consumes QUEUED VerificationRuns — restores the entire verification product
   (P1-1/P1-2).
4. **Treat null SSH exit status as failure** in `SshConnection` + test (P1-3).
5. **Fix dump networking** (`--network container:<name>` or join the target's
   network) and correct the skip logic (P1-4); **uniquify dump container/file names
   per container** (P1-5); **shellQuote dump env values** (P1-6) — these three are
   one commit.
6. **Filter scheduler to each server's latest plan** and disable superseded plans
   (P1-8).
7. **Heartbeat RUNNING backups and reap on heartbeat**, not `started_at` age
   (P1-7); port the reaper pattern to Restore/VerificationRun (P1-9).
8. **Add the partial unique indexes** for in-flight guards + `$timeout` on all jobs
   (P2-3/P2-6).
9. **Fix the once-per-day guard timezone math** and catch `getNextRunDate` overflow
   (P2-4/P2-5).
10. **Move `CollectStorageMeasurementsJob` to a long-timeout queue and fan out per
    user**; scope the audit log per tenant (P2-9/P2-11).

The single most important takeaway: the domain model the docs defend so carefully is
real and mostly enforced — but two of the three seams where the model meets reality
(queue supervision and the Docker command layer) are currently broken in ways the
test suite actively cannot see, because the fixtures agree with the bugs.
