# Backup Engine Rules

These rules codify the D1–D7 decisions from str-013 for the backup engine (build-order §5 items 1-2). Future rounds must inherit these conventions.

## D1 — Execution locus: host-side restic via ephemeral Docker container

- restic runs ON THE TARGET SERVER as an ephemeral `restic/restic` container, driven entirely through `ServerExecutor`.
- Nothing executes on the stratum host.
- Credentials/repo config must NOT be written to host files or shipped as persistent artifacts — they go only via `-e` env vars on the transient container.
- The target is by definition a Docker host (Docker volumes) → `docker` is guaranteed present.

## D2 — Never a blocking long command through SSH (critical)

`SshConnection` has a 30s default read timeout and phpseclib `exec()` is blocking-read-until-close. A multi-minute `restic backup` WOULD time out. Therefore every backup/dump step uses this pattern:

1. **Launch detached**: `docker run -d --name <name> ...` (or `docker exec -d` for nothing — see D4) → returns the container id immediately, well under the SSH budget.
2. **Poll**: short `docker inspect --format '{{json .State}}' <name>` calls (each ~1s) until `Running:false`, or until a max wall-clock budget (config, default 2h) → then `docker kill <name>` + mark FAILED.
3. **Finalize**: on exit, `docker logs <name> 2>&1` (captures restic's `--json` output), parse on the Laravel side, then `docker rm -f <name>` best-effort.

Container names are deterministic: `stratum-restic-<serverId>-<backupId>` / `stratum-dump-<backupId>-<slug>`. At the START of a run, best-effort `docker rm -f` leftovers naming `stratum-restic-`/`stratum-dump-` (via `docker ps -aq --filter name=stratum-restic-` etc.) so a crashed app can't leave a zombie container squatting on the next run.

## D3 — RESTIC_PASSWORD + env contract

- restic env: `RESTIC_REPOSITORY`, `RESTIC_PASSWORD`, plus per-backend creds (S3-compatible: `AWS_ACCESS_KEY_ID`/`AWS_SECRET_ACCESS_KEY`; B2: `B2_ACCOUNT_ID`/`B2_ACCOUNT_KEY`). Passed only via `-e` on the transient container. Never in the command string as literal where avoidable, definitely never logged.
- Repository bootstrapping is idempotent: probe with `restic cat config` (`docker run --rm <env> restic/restic cat config`); exit 0 → exists; non-zero → `restic init` first.
- `backup_destinations.repository_password` column stores the passphrase (plaintext at rest — tracked Phase-12 gap for encryption).

## D4 — Database dumps before the volume snapshot

- Detect DB containers by parsing `docker ps --format '{{json .}}'` + `docker inspect --format '{{json .}}'` in PHP (reuse `ContainerMountParser` style). Image base name match: `postgres` and `mysql`/`mariadb`.
- Dump into a deterministic per-run HOST staging dir: `config('backup.staging_dir')/{serverId}/{backupId}/dumps` (default base `/var/tmp/stratum`).
- Use a **sidecar dump container** (NOT `docker exec` — output redirection inside `exec` writes inside the container FS, and blocking `exec` risks the 30s timeout): `docker run --rm -d --name stratum-dump-<backupId>-<slug> -e PGPASSWORD=<pw> -v <stagedir>:/dumps <pgImage> pg_dump -h <containerName> -U <user> -d <db> -Fc -f /dumps/<slug>.dump`; mysql equivalent with `mysqldump` + `MYSQL_PWD`. DB image bases from config (`backup.pg_image`, `backup.mysql_image`). Poll as in D2.
- Credentials: read `POSTGRES_USER`/`POSTGRES_DB` and `MYSQL_USER`/`MYSQL_DATABASE`/`MYSQL_ROOT_PASSWORD` from the inspected container env; sane fallbacks per engine (`postgres`/container name). If a dump can't be attempted (no creds derivable, container on a non-default network) record `db_dumps[].status ="skipped"` + reason, do NOT guess wildly.
- Dump failures are recorded per-container in `Backup.manifest.db_dumps` (`ok`/`skipped`/`failed`). If EVERY detected DB dump failed/skipped → the run is FAILED (the spec promises dumps before the snapshot; the verification "DB dump integrity" component would fail anyway). Partial failure (some ok) → complete but record warnings.
- The staging dump dir is mounted into the restic container (`-v <stagedir>:/dumps:ro`) and backed up. After the run, `rm -rf` the staging dir (best-effort) — the data lives in the repo.

## D5 — restic invocation + parsing (parse on Laravel side, never on host)

- `docker run -d --name ... -e <env> -v <path>:/host/path:ro ... restic/restic backup --json /host/path ... <dump-path>` — every included mount path gets a matching `-v path:path:ro`; restic args are the same paths.
- `restic backup --json` emits one JSON object per line (status/summary messages). AFTER `docker logs`, parse the FINAL `summary` message: `snapshot_id`, `files_new`, `bytes_added`, `total_files`, `total_bytes`. Put it in `Backup.manifest` (e.g. `manifest.snapshot`), and stderr tail (capped, e.g. last 4KB) into `manifest.error` on failure.
- Exit-code contract: container `State.ExitCode` 0 → `BackupStatus::COMPLETED` + `snapshot_id` + `completed_at`; non-zero or killed → `BackupStatus::FAILED` + `completed_at` + error.

## D6 — One-in-flight guard + row lifecycle

- `BackupRunner` refuses to start when a `QUEUED` **or** `RUNNING` backup already exists for the same `(server_id, destination_id)`. A run that was handed a row is exempt from its own guard (`whereKeyNot`).
- Row lifecycle: the **manual trigger** (`runBackupNow`) creates the `Backup` row `QUEUED`, `started_at = null`, BEFORE `RunBackupPlanJob::dispatch()`, and hands the row id to the job — so the run shows in history even when no worker picks the job up. `BackupRunner::run($server, $destination, $plan, ?Backup $queuedBackup = null)` **adopts** that row (flip to `RUNNING` + `started_at = now`) instead of `Backup::create`; a mismatched/non-QUEUED row is refused (`InvalidArgumentException`, fail-closed). The **scheduled path** (`CreateBackupJob`) dispatches without an id and still gets the create-in-runner row (RUNNING, started_at=now) whose id names the containers. Update to COMPLETED/FAILED + completed_at + manifest at the end; a thrown exception still marks the row FAILED (try/finally-ish; wrap the whole run).

## D7 — Scope line

- `BackupRunner::run(Server $server, BackupDestination $destination, BackupPlan $plan)` — plan MUST be finalized (`finalized_at` set, `blocked_reason` null) else throw a `LogicException`/`InvalidArgumentException` with a message naming the blocker. Included paths = `$plan->items()->where('included', true)` → `storageItem.host_path`. The runner also throws a `LogicException` when two included paths are path-boundary nested (sibling-guard register).
- `RunBackupPlanJob implements ShouldQueue` (`handle(BackupRunner $runner)`) → resolves the server via the plan, resolves the handed-off row when `backupId` is set, delegates to `BackupRunner`, and on any throwable ensures *its own* row (if created/adopted) is FAILED. This job is what the manual-trigger UI dispatches. Do not build schedules (`CreateBackupJob`/`CleanupOldBackupsJob` are §6).
- New enum `App\Enums\BackupDriver` (backed string): `s3`, `b2`, `r2`, `wasabi`, `minio`, `hetzner`. New service dir `app/Services/Backup/`.
- New `config/backup.php`: `restic_image` (`restic/restic:latest`), `pg_image`, `mysql_image`, `staging_dir` (`/var/tmp/stratum`), `poll_interval_ms` (5000), `max_run_seconds` (7200).

## Parser conventions

- All parsing happens on the Laravel side — never on the remote host. No `jq`, Python, or Go scripts on the target host. Remote commands return raw plain-text POSIX/coreutils output (or `--format '{{json .}}'` for Docker). Parse all output in PHP.
- `ResticJsonParser` handles:
  - restic `--json` line stream → last `summary` message
  - `docker inspect --format '{{json .State}}'` → `running` + `exit_code`
- `DatabaseContainerDetector` parses `docker ps --format '{{json .}}'` + `docker inspect` → detected DB containers with env creds.
- Fixture-tested against real tool output shapes (see `tests/Unit/Backup/`).

## Tracked gap

- `repository_password` is stored plaintext at rest; encryption is explicitly deferred to Phase 12 (Security & hardening). Do not add encryption in this phase — flag clearly in docs and report.

## D8 — Schedules & retention (str-017)

- **Schedule lives on the Plan** — `backup_plans` table has `schedule_enabled` (bool, default true), `schedule_cron` (string, default `'0 2 * * *'`), `schedule_timezone` (string, nullable). No separate Schedule model/table.
- **Retention lives on the Destination** — `backup_destinations` table has `keep_daily` (uint, default 7), `keep_weekly` (uint, default 4), `keep_monthly` (uint, default 12).
- **Preferred destination per server** — `servers.preferred_backup_destination_id` nullable FK → `backup_destinations`, nullOnDelete. Only the user's own destinations are offered.
- **Two scheduled jobs via Laravel Scheduler (`bootstrap/app.php` `withSchedule`)**:
  - `CreateBackupJob` every minute: iterates user's finalized plans, checks cron due, once-per-day guard, requires server to have preferred destination, dispatches `RunBackupPlanJob`.
  - `CleanupOldBackupsJob` daily at 03:30: for each destination with retention set, finds most recent backing server, runs `restic forget --keep-daily --keep-weekly --keep-monthly --prune` via `BackupRunner::forget()` (ephemeral container, detached + poll).
- **CronSchedule helper** — `App\Support\CronSchedule::nextRun(string $cron, ?string $tz, ?CarbonInterface $from)` computes next run; used by Plans UI for next-run display and by `CreateBackupJob` for due-gating.
- **Queue connection** — `QUEUE_CONNECTION=redis` in `.env` for Horizon; `phpunit.xml` keeps `QUEUE_CONNECTION=sync` for deterministic tests.