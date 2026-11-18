# Queues & supervisors

Stratum runs jobs through **Laravel Horizon** backed by Redis. Six supervisors are defined in `config/horizon.php`; long-running jobs (backup, restore, verification, discovery, cleanup) run on the `redis-long` connection (`retry_after` 8100s) so a live run is never re-reserved mid-flight, while `supervisor-1` handles the `default` queue on the `redis` connection (`retry_after` 90s, 60s timeout). `.env.example` runs `QUEUE_CONNECTION=redis` (`.env.example:46`).

## Supervisors (`config/horizon.php`)

| Supervisor | Connection | Queue | Timeout | maxProcesses (default / production / local / *) |
|---|---|---|---|---|
| `supervisor-1` | redis | `default` | 60s | 1 / 10 / 3 / 3 |
| `discovery` | redis-long | `discovery` | 7200s | 1 / 10 / 3 / 3 |
| `backup` | redis-long | `backup` | 7200s | 1 / 10 / 3 / 3 |
| `restore` | redis-long | `restore` | 7200s | 1 / 10 / 3 / 3 |
| `cleanup` | redis-long | `cleanup` | 7200s | 1 / 10 / 3 / 3 |
| `verification` | redis-long | `verification` | 7800s | 1 / 10 / 3 / 3 |

Source: [`config/horizon.php`](https://git.l/mdahamshi/stratum/src/branch/main/config/horizon.php:197-411) (`defaults` at `:197-276`, `production` overrides `:278-310`, `local` `:312-331`, `*` fallback `:333-412`). All six share balance `auto`, `autoScalingStrategy` `time`, `maxTime` 0, `maxJobs` 0, `memory` 128, `tries` 1, `nice` 0 (`config/horizon.php:201-209` pattern repeated per supervisor).

Environment overrides:

- `production`: `maxProcesses` 10, `balanceMaxShift` 1, `balanceCooldown` 3 on every supervisor (`config/horizon.php:279-309`).
- `local`: `maxProcesses` 3 on every supervisor (`config/horizon.php:312-331`).
- `*`: full default block with `maxProcesses` 3 (`config/horizon.php:333-412`).

Other `config/horizon.php` knobs: `name` → `HORIZON_NAME`, `domain` → `HORIZON_DOMAIN`, `path` → `HORIZON_PATH` (`horizon`), `use` `default`, `prefix` → `HORIZON_PREFIX`, `waits.redis:default` 60s (LongWaitDetected threshold), `trim` recent/pending/completed 60 min, failed/recent_failed/monitored 10080 min, `memory_limit` 64 MB, `fast_termination` false (`config/horizon.php:18-184`).

## Jobs → queues (`app/Jobs/`)

Jobs route themselves with `$this->onConnection('redis-long')` + `$this->onQueue('<name>')` in their constructor (pattern verified in `ServerDiscoveryJob.php:94-95` and repeated across the long-running jobs below).

| Job | Queue | Connection | Timeout | Notes |
|---|---|---|---|---|
| `RunBackupPlanJob` | `backup` | redis-long | 7200s | Dispatches the restic backup run (`app/Jobs/RunBackupPlanJob.php:50-51`) |
| `ServerDiscoveryJob` | `discovery` | redis-long | 7200s | SSH scan + storage discovery per server (`:94-96`, `$timeout = 7200` at `:74`) |
| `RunRestoreJob` | `restore` | redis-long | 7200s | restic restore execution (`app/Jobs/RunRestoreJob.php:39-40`) |
| `RunDeploymentJob` | `restore` | redis-long | 7200s | compose deployment after restore (`app/Jobs/RunDeploymentJob.php:48-49`) |
| `RunMigrationJob` | `backup` | redis-long | 7200s | one-click migration dispatched on the backup queue (`app/Jobs/RunMigrationJob.php:77-78`) |
| `RunVerificationJob` | `verification` | redis-long | 7800s | single entry point for all verification runs (`app/Jobs/RunVerificationJob.php:50-51`) |
| `RunVerificationNowJob` | `verification` | redis-long | 60s | on-demand verification trigger (`app/Jobs/RunVerificationNowJob.php:44-45`) |
| `CleanupOldBackupsJob` | `cleanup` | redis-long | 7200s | daily 03:30 prune (`app/Jobs/CleanupOldBackupsJob.php:22`, dispatch `:30-31`) |
| `PurgeBackupRepositoryJob` | `cleanup` | redis-long | 7000s | repository purge (`app/Jobs/PurgeBackupRepositoryJob.php:29`, dispatch `:46-47`) |
| `CleanupBackupRepositoryJob` | `cleanup` | redis-long | 7000s | repository cleanup (`app/Jobs/CleanupBackupRepositoryJob.php:22`, dispatch `:30-31`) |
| `CollectStorageMeasurementsJob` | `cleanup` | redis-long | 3600s | storage measurement snapshots (`app/Jobs/CollectStorageMeasurementsJob.php:29`, dispatch `:42-46`) |
| `RecordDailyMetricsJob` | `cleanup` | redis-long | 300s | daily rollup metrics (`app/Jobs/RecordDailyMetricsJob.php:32`, dispatch `:45-49`) |
| `SweepRestoreTreesJob` | `cleanup` | redis-long | 7200s | removes failed-run restore trees (`app/Jobs/SweepRestoreTreesJob.php:34`, dispatch `:42-43`) |
| `SweepScratchRetentionJob` | `cleanup` | redis-long | 7200s | reaps aged failed verified-restore scratch trees (`app/Jobs/SweepScratchRetentionJob.php:35`, dispatch `:43-44`) |
| `CreateBackupJob` | `default` | redis | 60s | scheduler trigger, no explicit queue → `supervisor-1` (`app/Jobs/CreateBackupJob.php:33`, `:28`) |
| `CreateIntegrityVerificationRunsJob` | `default` | redis | 60s | scheduler trigger → `supervisor-1` (`app/Jobs/CreateIntegrityVerificationRunsJob.php:41`) |
| `CreateRestoreTestVerificationRunsJob` | `default` | redis | 60s | scheduler trigger → `supervisor-1` (`app/Jobs/CreateRestoreTestVerificationRunsJob.php:41`) |

The three `Create*Job`s are trigger-only (timeout 60s, one attempt); they create DB rows and dispatch the real work jobs above, which carry the long ceilings.

## Connections (`config/queue.php`)

| Connection | Driver | `retry_after` | `queue` default |
|---|---|---|---|
| `database` | database | `DB_QUEUE_RETRY_AFTER` (90) | `default` |
| `redis` | redis | `REDIS_QUEUE_RETRY_AFTER` (90) | `default` |
| `redis-long` | redis | `REDIS_LONG_QUEUE_RETRY_AFTER` (8100) | `default` |

Source: `config/queue.php:32-83`. `redis-long`'s 8100s `retry_after` exceeds the longest supervisor ceiling (verification 7800s, `config/verification.php:51`) so a run mid-flight is never duplicated by a re-reserve (`config/verification.php:44-46`).

## See also

- [`site/architecture/job-queue-topology.md`](../architecture/job-queue-topology.md) — job/queue topology (summarizes `docs/` architecture; link rather than duplicate).
- [`config/horizon.php`](https://git.l/mdahamshi/stratum/src/branch/main/config/horizon.php) — supervisor definitions (source of truth for the table above).
- [`site/reference/config-and-env.md`](./config-and-env.md) — `QUEUE_CONNECTION`, `REDIS_LONG_QUEUE_RETRY_AFTER`, `HORIZON_*` env vars.
- [`site/reference/enums.md`](./enums.md) — `RunState`, `RunType` used by the activity feed.
