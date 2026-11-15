# Backup Engine Rules

These rules codify the D1–D7 decisions from str-013 for the backup engine (build-order §5 items 1-2). Future rounds must inherit these conventions.

## D1 — Execution locus: host-side restic via ephemeral Docker container

- restic runs ON THE TARGET SERVER as an ephemeral `restic/restic` container, driven entirely through `ServerExecutor`.
- Nothing executes on the stratum host.
- Credentials/repo config must NOT be written to host files or shipped as persistent artifacts — they go only via `-e` env vars on the transient container.
- **Redact `-e KEY=value` → `-e KEY=***` in any exception message that embeds a command string** (e.g. `SshConnection` timeout/closed/unavailable messages). That message flows into `manifest.error` (persisted) and the app log — redaction happens at the SOURCE seam, never a secondary scrubber at manifest-write time (ADR 0001).
- The target is by definition a Docker host (Docker volumes) → `docker` is guaranteed present.

## D2 — Never a blocking long command through SSH (critical)

`SshConnection` has a 30s default read timeout and phpseclib `exec()` is blocking-read-until-close. A multi-minute `restic backup` WOULD time out. Therefore every backup/dump step uses this pattern:

1. **Launch detached**: `docker run -d --name <name> ...` (or `docker exec -d` for nothing — see D4) → returns the container id immediately, well under the SSH budget.
2. **Poll**: short `docker inspect --format '{{json .State}}' <name>` calls (each ~1s) until `Running:false`, or until a max wall-clock budget (config, default 2h) → then `docker kill <name>` + mark FAILED. A poll belonging to a backup run heartbeats that row's `updated_at` on every iteration, written BEFORE the round trip so a timed-out poll is retried without going dark — see D6 for which loops pass the row id and why.
3. **Finalize**: on exit, `docker logs <name> 2>&1` (captures restic's `--json` output), parse on the Laravel side, then `docker rm -f <name>` best-effort.

Container names are deterministic: `stratum-restic-<serverId>-<backupId>` / `stratum-dump-<backupId>-<slug>`. At the START of a run, best-effort `docker rm -f` leftovers naming `stratum-restic-`/`stratum-dump-` (via `docker ps -aq --filter name=stratum-restic-` etc.) so a crashed app can't leave a zombie container squatting on the next run.

## D3 — RESTIC_PASSWORD + env contract

- restic env: `RESTIC_REPOSITORY`, `RESTIC_PASSWORD`, plus per-backend creds (S3-compatible: `AWS_ACCESS_KEY_ID`/`AWS_SECRET_ACCESS_KEY`; B2: `B2_ACCOUNT_ID`/`B2_ACCOUNT_KEY`). Passed only via `-e` on the transient container. Never in the command string as literal where avoidable, definitely never logged.
- Repository bootstrapping is idempotent: probe with `restic cat config` (`docker run --rm <env> restic/restic cat config`); exit 0 → exists; non-zero → `restic init` first.
- `backup_repositories.repository_password` column stores the passphrase (encrypted at rest via the model's `encrypted` cast). The `backup_destinations` table no longer has a password column. Retention values (`keep_daily`, `keep_weekly`, `keep_monthly`) live on the `backup_repositories` table; the account's `BackupDestination` values serve only as creation defaults for new repositories.

## D4 — Database dumps before the volume snapshot

- Detect DB containers by parsing `docker ps --format '{{json .}}'` + `docker inspect --format '{{json .}}'` in PHP (reuse `ContainerMountParser` style). Image base name match: `postgres` and `mysql`/`mariadb`.
- Dump into a deterministic per-run HOST staging dir: `config('backup.staging_dir')/{serverId}/{backupId}/dumps` (default base `/var/tmp/stratum`).
- Use a **sidecar dump container** (NOT `docker exec` — output redirection inside `exec` writes inside the container FS, and blocking `exec` risks the 30s timeout): `docker run -d --name stratum-dump-<backupId>-<slug> -e PGPASSWORD=<pw> -v <stagedir>:/dumps <pgImage> pg_dump -h <containerName> -U <user> -d <db> -Fc -f /dumps/<slug>.dump` — no `--rm`; the run's best-effort `docker rm -f` cleanup removes sidecars; mysql equivalent with `mysqldump` + `MYSQL_PWD`. Postgres sidecar image = `postgres:<probed source major>-alpine` (probed via `SHOW server_version_num` through the db container's netns; config `backup.pg_image` runs the probe and serves as the fallback); mysql/mariadb sidecar image from `backup.mysql_image`. Poll as in D2.
- Credentials: read `POSTGRES_USER`/`POSTGRES_DB` and `MYSQL_USER`/`MYSQL_DATABASE`/`MYSQL_ROOT_PASSWORD` from the inspected container env; sane fallbacks per engine (`postgres`/container name). If a dump can't be attempted (no creds derivable, container on a non-default network) record `db_dumps[].status ="skipped"` + reason, do NOT guess wildly.
- Dump failures are recorded per-container in `Backup.manifest.db_dumps` (`ok`/`skipped`/`failed`). If EVERY detected DB dump failed/skipped → the run is FAILED (the spec promises dumps before the snapshot; the verification "DB dump integrity" component would fail anyway). Partial failure (some ok) → complete but record warnings.
- The staging dump dir is mounted into the restic container (`-v <stagedir>:/dumps:ro`) and backed up. After the run, `rm -rf` the staging dir (best-effort) — the data lives in the repo.

## D5 — restic invocation + parsing (parse on Laravel side, never on host)

- `docker run -d --name ... -e <env> -v <path>:/host/path:ro ... restic/restic backup --json /host/path ... <dump-path>` — every included mount path gets a matching `-v path:path:ro`; restic args are the same paths.
- `restic backup --json` emits one JSON object per line (status/summary messages). AFTER `docker logs`, parse the FINAL `summary` message (message_type: "summary") for wire keys: `snapshot_id`, `files_new`, `data_added`, `total_files_processed`, `total_bytes_processed`. Put it in `Backup.manifest` (e.g. `manifest.snapshot`). Wire-to-manifest mapping:
  - `data_added` (wire) → `manifest.snapshot.bytes_added`
  - `total_files_processed` (wire) → `manifest.snapshot.total_files`
  - `total_bytes_processed` (wire) → `manifest.snapshot.total_bytes`
  - `snapshot_id` (wire) → `manifest.snapshot.snapshot_id`
  - `files_new` (wire) → `manifest.snapshot.files_new`

  Verified against restic/restic `internal/ui/backup/json.go` (summaryOutput struct, tag v0.17.0). STATUS lines (message_type: "status") carry `bytes_done`/`files_done` — distinct from summary's `data_added`/`total_files_processed`/`total_bytes_processed`. Stderr tail (capped, e.g. last 4KB) → `manifest.error` on failure.
- Exit-code contract: container `State.ExitCode` 0 → `BackupStatus::COMPLETED` + `snapshot_id` + `completed_at`; non-zero or killed → `BackupStatus::FAILED` + `completed_at` + error.

## D6 — One-in-flight guard + row lifecycle (reconciled 2026-09-29, ADR 0001)

- `BackupRunner` refuses to start when a `QUEUED` **or** `RUNNING` backup already exists for the same `(server_id, repository_id)`. A run that was handed a row is exempt from its own guard (`whereKeyNot`).
- **The guard is ALSO enforced at the database layer** (P2-6, str-171): partial unique indexes — `(server_id, repository_id)` on backups, `(server_id, kind)` on verification_runs, and the two `executingOn`-mirroring indexes on restores (`target_server_id` when set, else `server_id`) — all `where status in ('queued','running')`. Every check-then-act producer catches `UniqueConstraintViolationException` and takes the same "already in flight" branch (friendly toast / log-and-skip), so a race can no longer double-create. Discovery has no in-flight table row (its guard is the `servers.connection_status` state machine), so no index applies there.
- **Orphan reaper runs BEFORE the guard**, scoped to the same `(server_id, repository_id)` and taking a `BackupRepository` as its scope argument: a `RUNNING` row whose **heartbeat** — `updated_at` — is older than the reap threshold is force-failed (`completed_at=now`, `manifest.error='orphaned run — process died mid-poll; auto-reaped'`); a `QUEUED` row older than the same threshold is force-failed with a distinct error (`queued run never picked up — reaped`). A lost job must never strand the plan behind the guard. **The RUNNING arm keys on heartbeat age (`updated_at`), never `started_at`**: a legitimate ceiling is the SUM of per-phase budgets (dumps + restic), so a multi-hour initial backup that respects every budget outlives `max_run_seconds` on `started_at` and would be force-failed mid-run. **The heartbeat writers are every poll iteration of `ResticWrapper::pollContainer()` (init probe, init, backup, snapshots — every one of them takes an optional `?int $backupId`) and `DatabaseDumpEngine::pollContainer()` (the dump poll, which takes a non-nullable `int`), each written BEFORE its `docker inspect` so an iteration whose round trip times out (caught, then retried) is still covered**; the runner passes `$backup->getKey()` into `initIfNeeded()`, `backup()` and `snapshotPaths()`, and the reaper reads `ResticWrapper::restore()`/`forget()`'s loops as heartbeat-free (they run outside a backup run). `Backup::whereKey($backupId)->update(['updated_at' => now()])` is the ONLY write those loops make — never another column, so the final COMPLETED/FAILED write still wins. **The reap threshold is its OWN knob, `backup.reap_threshold_seconds`** — separate from the poll budget `ResticWrapper`/`DatabaseDumpEngine` read from `backup.max_run_seconds` (GF-34a split the two). Left null/unset it FOLLOWS `backup.max_run_seconds` at read time, which is the pre-split behavior; set it to reap more or less aggressively without re-tuning — or starving — a live run's wall-clock ceiling. Read it with `config('backup.reap_threshold_seconds') ?? config('backup.max_run_seconds', 7200)`, **never** `config(key, default)`: the key exists in `config/backup.php` with a null value when the env var is unset, and Laravel only falls back to a default for an ABSENT key — a present-null 2-arg read yields `null`, which Carbon coerces to 0, collapsing the threshold to `now()` and reaping every in-flight row (a live run's own included). **It must also exceed the heartbeat-free gap, not just `backup.poll_interval_ms`** (default 5000): heartbeat age can only ever be as old as one poll interval (`poll_interval_ms / 1000` s) PLUS the longest heartbeat-free window a run takes — several sequential SSH round trips (worst: the stretch from the row flipping RUNNING to the first heartbeat write, four round trips — `docker ps`, `docker inspect`, the cleanup `rm -f` and `docker run -d`), each capped by the ~30s SSH read timeout — so the worst heartbeat-free window is ~2 minutes at the 5000ms default and a threshold at or below it reaps live rows. The key ships `null` and follows `max_run_seconds` (7200 s) at read time, ~60× that window. A `QUEUED` row is never adopted, so it has **no `started_at`** — key its age on `created_at` (filtering on `started_at` silently matches nothing).
- Row lifecycle: **both paths create the row `QUEUED`, `started_at = null`, BEFORE dispatch** (GF-25c) — the manual trigger (`runBackupNow`) AND the scheduled path (`CreateBackupJob`) — and both hand the row id to `RunBackupPlanJob(planId, repositoryId, queuedBackupId)`, so the run shows in history even when no worker picks the job up. `BackupRunner::run($server, $repository, $plan, ?Backup $queuedBackup = null)` **adopts** that row (flip to `RUNNING` + `started_at = now`) instead of `Backup::create`; a mismatched/non-QUEUED row is refused (`InvalidArgumentException`, fail-closed). The create-in-runner path (RUNNING, started_at=now) is a legacy fallback only. Update to COMPLETED/FAILED + completed_at + manifest at the end; a thrown exception still marks the row FAILED (try/finally-ish; wrap the whole run).
- `RunBackupPlanJob`'s catch re-reads the handed row fresh: `FAILED` → notify only (the runner already flipped it); `RUNNING` or `QUEUED` with `started_at` set → flip FAILED + 4KB tail + notify; `QUEUED` with `started_at` null → deliberately untouched (blocked before adoption — refused, not failed).

## D7 — Scope line

- `BackupRunner::run(Server $server, BackupRepository $repository, BackupPlan $plan)` — plan MUST be finalized (`finalized_at` set, `blocked_reason` null) else throw a `LogicException`/`InvalidArgumentException` with a message naming the blocker. Included paths = `$plan->items()->where('included', true)` → `storageItem.host_path`. The runner also throws a `LogicException` when two included paths are path-boundary nested (sibling-guard register).
- `RunBackupPlanJob implements ShouldQueue` (`handle(BackupRunner $runner)`) → resolves the server via the plan, resolves the handed-off row when `backupId` is set, delegates to `BackupRunner`, and on any throwable ensures *its own* row (if created/adopted) is FAILED. This job is what the manual-trigger UI dispatches. Do not build schedules (`CreateBackupJob`/`CleanupOldBackupsJob` are §6).
- New enum `App\Enums\BackupDriver` (backed string): `s3`, `b2`, `r2`, `wasabi`, `minio`, `hetzner`. New service dir `app/Services/Backup/`.
- New `config/backup.php`: `restic_image` (`restic/restic:0.19.1`), `pg_image`, `mysql_image`, `staging_dir` (`/var/tmp/stratum`), `poll_interval_ms` (5000), `max_run_seconds` (7200), `reap_threshold_seconds` (null → follows `max_run_seconds`; read only by `StaleInFlightBackupReaper`).

## Parser conventions

- All parsing happens on the Laravel side — never on the remote host. No `jq`, Python, or Go scripts on the target host. Remote commands return raw plain-text POSIX/coreutils output (or `--format '{{json .}}'` for Docker). Parse all output in PHP.
- `ResticJsonParser` handles:
  - restic `--json` line stream → last `summary` message
  - `docker inspect --format '{{json .State}}'` → `running` + `exit_code`
- `DatabaseContainerDetector` parses `docker ps --format '{{json .}}'` + `docker inspect` → detected DB containers with env creds.
- Fixture-tested against real tool output shapes (see `tests/Unit/Backup/`).

## Tracked gap

- The `SshConnection` command-embedding gap is **closed**: `App\Support\CommandRedactor` masks every `-e KEY=value` (and `--password`) at the four `SshConnection::exec()` throw sites, and `ResticJsonParser::tailErrorOutput()` scrubs an already-stored tail. Keep it that way — no key allowlist, because an allowlist drifts the moment a backend adds one and a drifted allowlist fails *silently* (redaction is the security control; leaking is the default).

## D8 — Schedules & retention (str-017)

- **Schedule lives on the Plan** — `backup_plans` table has `schedule_enabled` (bool, default true), `schedule_cron` (string, default `'0 2 * * *'`), `schedule_timezone` (string, nullable). No separate Schedule model/table. A rebuild (`BackupPlanBuilder::build`) sets `schedule_enabled = false` on the superseded previous plan, and `CreateBackupJob` dispatches only each server's most recent finalized plan (`generated_at` desc, id desc tie-break) — a replaced plan never keeps firing nightly (P1-8, str-168).
- **Retention lives on the Repository** — `backup_repositories` table has `keep_daily` (uint, default 7), `keep_weekly` (uint, default 4), `keep_monthly` (uint, default 12). The account's `BackupDestination` values serve only as creation defaults for new repositories.
- **Preferred destination per server** — `servers.preferred_backup_destination_id` nullable FK → `backup_destinations`, nullOnDelete. Only the user's own destinations are offered.
- **Two scheduled jobs via Laravel Scheduler (`bootstrap/app.php` `withSchedule`)**:
  - `CreateBackupJob` every minute: iterates user's finalized plans, checks cron due, once-per-day guard on **success or an in-flight run** (a `RUNNING` or `COMPLETED` row started today OR a `QUEUED` row created today), requires server to have preferred destination, creates the plan's `QUEUED` row and dispatches `RunBackupPlanJob(planId, repositoryId, queuedBackupId)`. The `RUNNING` arm is load-bearing: the cron due-gate stays "due" for the rest of the calendar day, so without it the first tick after a run starts writes a phantom `QUEUED` row that D6's one-in-flight guard refuses, and that phantom then blocks every remaining tick of the day (the orphan reaper cannot clear it — it runs at the `runBackupNow` dispatch site and inside `BackupRunner::run()`, and a scheduler tick reaches neither). A `FAILED` run does NOT block — the next tick the same day retries it (the job runs `everyMinute()`, so a persistently failing plan re-dispatches each minute; no retry counter/backoff); a transient failure must not leave the plan unprotected for 24h.
  - `CleanupOldBackupsJob` daily at 03:30: for each repository with retention set that has at least one backup (`whereHas('backups')`), runs `restic forget --keep-daily --keep-weekly --keep-monthly --prune` once per repository via `BackupRunner::forget()` (ephemeral container, detached + poll).
- **CronSchedule helper** — `App\Support\CronSchedule::nextRun(string $cron, ?string $tz, ?CarbonInterface $from)` computes next run; used by Plans UI for next-run display and by `CreateBackupJob` for due-gating.
- **Queue connection** — `QUEUE_CONNECTION=redis` in `.env` for Horizon; `phpunit.xml` keeps `QUEUE_CONNECTION=sync` for deterministic tests.

## D9 — Restore glob-literal technique (task-135)

- Restic `--include` patterns are glob patterns where `*`, `?`, `[`, `]` are metacharacters. To pass a literal path, the runner backslash-escapes these characters BEFORE shell-quoting: `\` → `\\`, `*` → `\*`, `?` → `\?`, `[` → `\[`, `]` → `\]` (order matters: escape backslash first).
- Proven live against pinned `restic/restic` (0.19.1): the unescaped glob matched sibling directories; the escaped form restored ONLY the literal path. Tripwire test: snapshot contains `/data/test*glob`, `/data/test?glob`, `/data/test[bracket]glob`; restoring with include_paths `['/data/test*glob']` produces `--include '/data/test\*glob'` and restores ONLY the literal `test*glob` directory.
- `--include-file` also treats patterns as globs; same escaping applies when writing the include file.
- The file-browser knobs are the `browse_*` keys in `config/restore.php` (`browse_timeout_seconds`, `browse_poll_interval_ms`, `browse_max_entries`, `browse_max_output_bytes`); the glob-literal technique above is documented for maintainers in `.ai/rules/restore.md`.