# Schedules & retention

## Schedules

Each `BackupPlan` carries its own schedule (`docs/backup-model.md` §3.1):
- `schedule_enabled` (bool, default `true`)
- `schedule_cron` (string, default `'0 2 * * *'`)
- `schedule_timezone` (string, nullable; inherits `config('app.timezone')` when null)

A rebuild sets `schedule_enabled = false` on the superseded plan. The scheduler dispatches only each server's most recent finalized plan. The Plans page shows a Schedule card with enable toggle, cron input, timezone input, and a **Next scheduled run** line computed via `CronSchedule::nextRun()` (`app/Support/CronSchedule.php:25-57`), showing "—" when disabled, invalid, or no computable next run.

`CreateBackupJob` runs every minute via Laravel Scheduler (`bootstrap/app.php:36`), iterates finalized plans, checks cron due-ness, enforces a once-per-day guard on success or in-flight run, and requires a `preferred_backup_destination_id` on the server; otherwise skips and sends a once-per-day mail (cache key `schedule-skip-notified:{plan_id}:{Y-m-d}`). The per-plan work lives in `app/Services/DuePlanScheduler.php` (`app/Jobs/CreateBackupJob.php:53`): newest finalized plan per server (`:49` — `BackupPlan::latestFinalizedFor($server)`); when no finalized plan exists but the latest plan by id is review-pending (`finalized_at` null) with `schedule_enabled` true, scheduled backups pause and the user is mailed once per day (cache key `schedule-paused-notified:{server_id}:{Y-m-d}` at `:69`); cron due-ness with invalid-tz/invalid-cron skips (`:95`, `:110`), requires a resolvable preferred destination else skips with the once-per-day mail (`:186`, cache key `schedule-skip-notified:{plan_id}:{Y-m-d}` at `:186`), in-flight guard (`:157`).

## Retention

Each `BackupRepository` has its own retention: `keep_daily` (default 7), `keep_weekly` (default 4), `keep_monthly` (default 12) (`database/migrations/2026_11_01_000001_create_backup_repositories_table.php:17-19`). Validation: integer, min 0, max 366 (daily) / 52 (weekly) / 12 (monthly); explicit 0/0/0 rejected (`docs/backup-model.md` §3.2). `CleanupOldBackupsJob` handles cleanup (`app/Jobs/CleanupOldBackupsJob.php`).

## Links

- `docs/backup-model.md` §3
- `app/Jobs/CreateBackupJob.php`
- `app/Jobs/CleanupOldBackupsJob.php`
- `app/Support/CronSchedule.php`
