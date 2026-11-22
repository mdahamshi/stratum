# Job / queue topology

Storvanta's web container never runs a long step: it writes a row and pushes a job to Redis,
and a separate `php artisan horizon` service is the only process that consumes the queue
(`docs/roadmap.md:314-330`). The scheduler has the same rule — schedules dispatch to the
queue rather than running inline (`docs/roadmap.md:327-329`).

The per-job inventory (every job, queue, timeout and dispatch site) lives in the
[Queues & supervisors reference](../reference/queues-and-supervisors.md). This page
covers the topology and the invariants behind it.

## Connections and supervisors

Two queue connections carry the work (`config/queue.php:71`, `:76-80`):

- `redis` — `retry_after` 90s. Hosts short trigger jobs.
- `redis-long` — `retry_after` 8100s. Hosts every long-running run.

The 8100s window is deliberately longer than the longest supervisor ceiling (verification,
7800s), so a live run is never re-reserved and duplicated while a worker is still running
it (`config/queue.php:80`; `config/horizon.php:273`).

Six supervisors are defined in `config/horizon.php:197-276`, one queue each:

| Supervisor | Connection | Queue | Timeout |
|---|---|---|---|
| `supervisor-1` | `redis` | `default` | 60s |
| `discovery` | `redis-long` | `discovery` | 7200s |
| `backup` | `redis-long` | `backup` | 7200s |
| `restore` | `redis-long` | `restore` | 7200s |
| `cleanup` | `redis-long` | `cleanup` | 7200s |
| `verification` | `redis-long` | `verification` | 7800s |

All six share `balance: auto`, `autoScalingStrategy: time`, `maxTime: 0`, `maxJobs: 0`,
`memory: 128`, `tries: 1`, `nice: 0` (`config/horizon.php:201-209`, repeated per
supervisor). Process counts differ by environment: `production` runs `maxProcesses: 10`
with `balanceMaxShift: 1` / `balanceCooldown: 3`, `local` runs 3, and the `*` fallback
repeats the full block at 3 (`config/horizon.php:278-412`).

## Job families

**Trigger-only jobs** run on `default` (`supervisor-1`). They create rows and dispatch the
real work, with a 60s timeout and a single attempt:

- `CreateBackupJob` runs every minute, iterates users and dispatches due plans
  (`bootstrap/app.php:36`; `app/Jobs/CreateBackupJob.php:33-36`, `:55-57`).
- `CreateIntegrityVerificationRunsJob` runs hourly (`bootstrap/app.php:39`;
  `app/Jobs/CreateIntegrityVerificationRunsJob.php:41`).
- `CreateRestoreTestVerificationRunsJob` runs daily at 04:00 (`bootstrap/app.php:45`;
  `app/Jobs/CreateRestoreTestVerificationRunsJob.php:41`).

None of the three calls `onQueue()`, so they land on `supervisor-1`.

**Long-running jobs** set both the connection and the queue in their constructor
(`onConnection('redis-long')` + `onQueue(...)`). By family:

| Family | Jobs | Queue | Timeout |
|---|---|---|---|
| Discovery | `ServerDiscoveryJob` | `discovery` | 7200s (`app/Jobs/ServerDiscoveryJob.php:74`, `:94-95`) |
| Backup | `RunBackupPlanJob`, `RunMigrationJob` | `backup` | 7200s (`RunBackupPlanJob.php:40`, `:50-51`; `RunMigrationJob.php:48`, `:77-78`) |
| Restore | `RunRestoreJob`, `RunDeploymentJob` | `restore` | 7200s (`RunRestoreJob.php:31`, `:39-40`; `RunDeploymentJob.php:37`, `:48-49`) |
| Verification | `RunVerificationJob` | `verification` | 7800s (`app/Jobs/RunVerificationJob.php:45`, `:50-51`) |
| Verification trigger | `RunVerificationNowJob` | `verification` | 60s — manual "run now" (`app/Jobs/RunVerificationNowJob.php:38`, `:44-45`) |
| Cleanup | `CleanupOldBackupsJob`, `CleanupBackupRepositoryJob`, `PurgeBackupRepositoryJob`, `CollectStorageMeasurementsJob`, `RecordDailyMetricsJob`, `SweepRestoreTreesJob`, `SweepScratchRetentionJob` | `cleanup` | 7200s / 7000s / 7000s / 3600s / 300s / 7200s / 7200s (`app/Jobs/` — exact lines in the reference) |

`RunMigrationJob` running on `backup` and `RunDeploymentJob` running on `restore` are
intentional: a migration is a backup-then-restore flow and each leg shares its leg's queue
(`app/Jobs/RunMigrationJob.php:78`, `app/Jobs/RunDeploymentJob.php:49`).

## Scheduler

The schedule is declared in `bootstrap/app.php:34-58`:

- every minute — `CreateBackupJob` (`withoutOverlapping`)
- hourly — `CreateIntegrityVerificationRunsJob`; `CollectStorageMeasurementsJob`
- daily 04:00 — `CreateRestoreTestVerificationRunsJob`
- daily 05:00 — `RecordDailyMetricsJob`
- daily 03:30 — `CleanupOldBackupsJob` (`withoutOverlapping`)
- daily 03:45 — `SweepRestoreTreesJob`
- daily 03:50 — `SweepScratchRetentionJob`

## Invariants

- **Long work is never queued onto the 60s supervisor.** Discovery, backup, restore,
  verification and cleanup each have their own long-timeout supervisor so a run is not
  killed mid-`du` or mid-restic by `supervisor-1`'s default (`app/Jobs/ServerDiscoveryJob.php:81-95`).
- **The queue is not the concurrency guard.** One-in-flight is enforced by partial unique
  indexes in PostgreSQL, not by queue deduplication — a second dispatch attempts an insert
  and loses at the database (see
  [Models & relations](./models-and-relations.md#lifecycle-state-machines) and
  `database/migrations/2026_10_02_000002_partial_unique_indexes_in_flight_guards.php`).
- **One consumer service.** The Horizon worker is the only process that consumes the
  queue; the web container and the scheduler only push (`docs/roadmap.md:323-330`). A
  live scan therefore stays in `CONNECTING` until a worker picks it up.
- **SSH cleanup is the job's responsibility.** Queue workers do not fire `terminating`
  between jobs, so long-running jobs must release cached SSH sessions explicitly — see
  [The ServerExecutor seam](./server-executor.md) and
  `app/Providers/AppServiceProvider.php:151-160`.

## See also

- [Queues & supervisors](../reference/queues-and-supervisors.md) — full job → queue table, connection settings and Horizon knobs.
- [`config/horizon.php`](https://github.com/mdahamshi/stratum/blob/main/config/horizon.php) — supervisor source of truth.
- [`docs/roadmap.md`](https://github.com/mdahamshi/stratum/blob/main/docs/roadmap.md) §Deployment topology — what runs where.
- [Models & relations](./models-and-relations.md) — the run state machines these jobs drive.
- [The ServerExecutor seam](./server-executor.md) — the host interaction every long job goes through.
