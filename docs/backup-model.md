# Backup Model

## 1. Backup planner (Phase 5)

Consumes classification output directly — the planner has no classification logic of its own. The policy for each path is a pure function of the classification's `data_nature` and `tier` (see `classification-model.md` §0), resolved fresh whenever a plan is built rather than stored as a separate persisted "recommendation" record:

```
                         EXPLICIT     CONFIDENT     LIKELY        UNKNOWN
PERSISTENT              REQUIRED     REQUIRED      REQUIRED      REQUIRED
DERIVED                 EXCLUDE      EXCLUDE       ASK           ASK
NOT_BACKABLE            EXCLUDE      EXCLUDE       EXCLUDE       EXCLUDE
REGENERATABLE           REVIEW       REVIEW        ASK           ASK
UNRESOLVED              — *          ASK           ASK           ASK
```

\* `UNRESOLVED×EXPLICIT` cannot occur: every path to EXPLICIT tier (docker label §2.1, `.backup-policy` file §2.1, `UserClassificationCorrection` §3.1) also sets a concrete `data_nature`. The resolver throws if this combination is reached.

Shared mounts are handled as a planner early step keyed on `mount_scope` — a host fact read like `is_tmpfs`, not a `data_nature`. Every `shared_remote` item is SKIP by default (host-managed, not backed up, no review, plan finalizes), regardless of its source host: the mount is host-managed and the consumer must back it up at the host, not here — it is neither backed up nor surfaced for review. A personal `UserClassificationCorrection` on the path is the explicit per-mount opt-in that stands the shared gate down so the normal `(data_nature, tier)` matrix decides (a PERSISTENT personal correction makes the item REQUIRED, with the note `shared mount — personally classified; prefer backing up at the host`); app-declared metadata does not opt in. This gate runs before the matrix lookup, but `NOT_BACKABLE` wins (matrix EXCLUDE) — `mount_scope` is a host fact, the same basis `NOT_BACKABLE` is excluded on, not a tier question.

**Stack / application backup exclusions** are a planner early step keyed on the stack unit `(compose_project, compose_working_dir)`. A `ComposeStack` record exists for an excluded or renamed stack — `excluded_at` is non-null only when the stack is excluded — plus a standalone `Application.backup_excluded_at` timestamp on each application — a standalone application has no compose project, so this flag is its exclusion. The `ComposeStack` record also carries `name_override` for the stack display name (see `architecture.md`), making it the **single backup-layer stack record** replacing the former `BackupExclusion`. When `ComposeStack.excluded_at` is set, the exclusion wins: all storage items belonging to that stack/application become `SKIP` with the exact reason suffix ` — excluded from backups (stack <project>) — not backed up; re-enable backups to restore` for a stack and ` — excluded from backups (application <display name>) — not backed up; re-enable backups to restore` for a standalone application; compose project files are not staged for that stack, and database dumps are skipped for containers in that stack/application. Precedence: `NOT_BACKABLE` still wins first, then the exclusion gate — the exclusion wins over `PERSISTENT`/`REQUIRED` and over the shared gate and the `(data_nature, tier)` matrix, and is **non-blocking for UNKNOWN** paths (UNKNOWN inside an excluded stack does not block plan finalization). The `plan_skip` override still applies inside included stacks (it is evaluated after the exclusion gate). The exclusion survives re-discovery (it is not part of the discovery upsert's update arrays). Two audit actions are emitted: `backup_exclusion.exclude` when the exclusion is set and `backup_exclusion.include` when it is cleared, for both stack and standalone scope, each carrying the stack/application display name and the acting user.

**Archived (dismissed) applications** — those with `Application.archived_at` set — keep only stale storage items: dismissal requires no non-stale `StorageItem` rows (the dismissal guard), so an archived application's items are not in the plan at all. The archived application's exclusions are compose file staging and database dumps — its compose files are not captured and its containers' database dumps are not attempted.

A user-level per-path override (`StorageItem.plan_skip`, a boolean column) is a further early step that runs after the `NOT_BACKABLE` check: when true the item is treated as a manual skip — policy `SKIP`, `included = false`, reason suffixed ` — skipped by you — not backed up; unskip in the plan to restore`. It wins over the shared auto-skip and the `(data_nature, tier)` matrix; `NOT_BACKABLE` still wins first; the personal-correction note does not apply to a manually skipped item. Clearing `plan_skip` restores the matrix (or, for a shared mount, the shared SKIP) policy. The override is non-blocking and is preserved across re-discovery (it is not part of the discovery upsert's update array).

The originally documented rows and the inferred additions:

| Combination | Policy | Rationale |
|---|---|---|
| PERSISTENT + any tier | REQUIRED | Original user data — always backed up (`classification-model.md` §0.1) |
| DERIVED + CONFIDENT | EXCLUDE | Known cheap-to-rebuild path, matched by curated rule |
| DERIVED + LIKELY | ASK | Heuristic-only match — confirm before excluding |
| REGENERATABLE + CONFIDENT | REVIEW | Expensive to rebuild — surface rebuild cost, default INCLUDE (`classification-model.md` §0.1) |
| REGENERATABLE + LIKELY | ASK | Heuristic match, rebuild cost potentially significant but classification uncertain |
| UNRESOLVED + any tier (except EXPLICIT) | ASK | No signal on what the data is — always ask |
| DERIVED + EXPLICIT | EXCLUDE | User declared disposable via label/file — respect intent |
| DERIVED + UNKNOWN | ASK | No rule, no confirmation |
| NOT_BACKABLE + any tier | EXCLUDE | Never copyable (device nodes, sockets, single-file bind mounts) — an EXPLICIT host fact, nothing to copy (`classification-model.md` §0.1) |
| `ComposeStack.excluded_at` for stack `(compose_project, compose_working_dir)` or `Application.backup_excluded_at` set | SKIP | stack/application excluded from backup — items SKIP with reason suffix ` — excluded from backups (stack <project>) — not backed up; re-enable backups to restore` (stack) or ` — excluded from backups (application <display name>) — not backed up; re-enable backups to restore` (standalone); compose files not staged; DB dumps skipped; non-blocking for UNKNOWN; survives discovery; `NOT_BACKABLE` wins first |
| REGENERATABLE + EXPLICIT | REVIEW | EXPLICIT doesn't override the rebuild-cost argument — REVIEW is why REGENERATABLE exists separately from DERIVED |
| REGENERATABLE + UNKNOWN | ASK | No rule, no confirmation |
| `mount_scope = shared_remote` (default) | SKIP | shared mount from <source> — host-managed; skipped from this consumer — back up at the host (does not block finalization) |
| `mount_scope = shared_remote` + personal `UserClassificationCorrection` (PERSISTENT) | matrix decides (REQUIRED) | shared mount — personally classified; prefer backing up at the host |
| manual `plan_skip` per item (user-level per-path override) | SKIP | wins over the matrix and the shared auto-skip; `NOT_BACKABLE` still wins first; non-blocking; unskip restores the matrix policy |

`REGENERATABLE` defaulting to include-with-a-warning rather than silent exclude is the point of splitting it out from `DERIVED` in the first place — data that's technically re-creatable but expensive to lose (large-library thumbnails, re-encoded transcodes, ML embeddings) shouldn't be dropped from a backup plan with the same confidence as a `.next/cache` directory. This distinction lives entirely in the classification model; the planner just reads it.

Output is a manifest, reviewable before the first run:

```
Backup plan
Required (persistent):        318 GB
Excluded (derived, confident): 541 GB
Review (regeneratable):         38 GB
Unknown:                        23 GB
```

UNKNOWN paths block plan finalization by default — the plan can be saved as "review pending," but a scheduled backup shouldn't silently start excluding or including data no rule has confirmed. `REGENERATABLE` paths default to included but are flagged for review; they don't block finalization the way UNKNOWN does, since a safe default (keep it) already exists. Review pending is persisted as `finalized_at` null. A plan with blocking ASK items keeps `blocked_reason` null at build time; the finalization attempt writes the ASK reasons into `blocked_reason` and refuses. Unclassified and orphaned-REQUIRED blockers are written at build time.

### 1.1 Plan item provenance

Every line in the manifest carries its own reasoning, not just an in/out flag:

```
BackupPlanItem
├── storage_item_id
├── classification_id
├── policy        (REQUIRED | EXCLUDE | REVIEW | ASK | SKIP)
├── included
├── size_bytes
└── reason         e.g. "Jellyfin /cache/transcodes — DERIVED / CONFIDENT — rule: jellyfin-transcode"
```

This is what answers "why wasn't this 180 GB directory backed up?" directly from the plan, and it's the same data the Recovery Score's "cache correctly excluded" component checks against — no separate recommendation-history table needed for v1; the plan item's `reason` string is the audit trail.

### 1.2 Plan diffing

`BackupPlan` as specified only stored aggregate totals, which is enough to display one plan but not enough to answer "what changed since last time" or to inspect UNKNOWN paths across a plan's history without re-deriving everything. This doesn't need a new entity — `BackupPlanItem` already carries per-path detail (§1.1). It needs two small additions so items are diffable across runs:

```
BackupPlanItem: add a unique constraint on (plan_id, storage_item_id)
BackupPlan:     add previous_plan_id  (nullable FK → BackupPlan)
```

A diff between the current plan and its predecessor is then a join on `storage_item_id` between `current_plan.items` and `previous_plan.items`, comparing `policy`/`included`/`reason`/`excludes` per row — no separate diff table, no snapshot duplication. The per-plan UNKNOWN (ASK) counts and sizes over the `previous_plan_id` chain remain queryable directly over `BackupPlanItem` rows (the roadmap beta metric "Classification accuracy — UNKNOWN rate trending down over time"), so the dedicated `PlanDiffService::unknownPileOverTime()` helper and its plan-page trend display were removed on 2026-11-30. The diff is implemented as `PlanDiffService::diff()` returning `PlanItemChange` rows joined on `storage_item_id`.

Implementation: `app/Services/BackupPlanBuilder.php` (§1), `app/Services/BackupPolicyResolver.php` (the `(data_nature, tier)` → policy pure function), `app/Services/PlanFinalization.php` (finalization + UNKNOWN blocking), `app/Services/PlanDiffService.php` (§1.2), `app/Services/PlanItemChange.php` / `app/Services/PlanItemSnapshot.php` (diff DTOs).

### 1.3 Exclude subpaths from classification rules

A classification rule may declare `exclude_subpaths` (see
`classification-model.md` §6): subpaths of a matched mount that should not be
backed up (e.g. Immich `thumbs`). At plan-build time these are resolved to host
paths on the plan item's `excludes` (host_path + subpath) and passed to restic
as `--exclude`. They are subpaths of the included item, not separate plan items,
and do not create their own manifest rows.

An existing classification must be re-run before a new rule's excludes appear on a plan — the classifications page's Re-classify action runs `ClassificationRunner` and `BackupPlanBuilder`. The plan's Required size still includes auto-excluded bytes because the subpath size is not measured, while restic's walk excludes them.


## 2. Backup engine (Phase 6)

Wrap restic; don't reinvent dedup/encryption/destination handling:

```
Classification → Backup manifest → restic → S3-compatible destination
```

Supported destinations: S3, B2, R2, Wasabi, MinIO, Hetzner, RustFS (whatever restic already speaks).

Database handling: `pg_dump`/`mysqldump` run for any detected database **before** the volume snapshot, so the dump is consistent and small, rather than relying on a raw data-directory snapshot. This dump is what `verification-model.md`'s "DB dump integrity" score component checks.

### Execution locus (decided)

The following decisions (D1–D6 from str-013) govern the backup engine's execution model:

- **D1: Host-side restic via ephemeral Docker container** — restic runs on the target server as a throwaway `restic/restic` container, driven entirely through `ServerExecutor`. Nothing executes on the stratum host. Credentials and repo config pass only via `-e` environment variables on the transient container; they are never written to host files or shipped as persistent artifacts.

- **D2: Never a blocking long command through SSH** — phpseclib's `exec()` has a 30s default read timeout. Every backup/dump step uses the detached-launch + poll pattern: (1) `docker run -d --name <name> ...` returns the container ID immediately; (2) short `docker inspect --format '{{json .State}}' <name>` polls (each `backup.poll_interval_ms`, default 5s) until `Running:false` or max wall-clock budget (configurable, default 2h) → then `docker kill <name>` + mark FAILED; (3) on exit, `docker logs <name> 2>&1` captures restic's `--json` output, parsed on the Laravel side, then `docker rm -f <name>` best-effort. Container names are deterministic: `stratum-restic-<serverId>-<backupId>` / `stratum-dump-<backupId>-<sanitized target container name>`. At run start, best-effort `docker rm -f` cleans up leftovers. The destination probe (GF-26) follows the same bounded-cap discipline: 10s for the docker preflight and 50s for the restic probe, 60s worst case, instead of one 60s window.

- **D3: RESTIC_PASSWORD + env contract** — The `backup_repositories.repository_password` column is encrypted at rest via the model's `encrypted` cast. It feeds `RESTIC_PASSWORD`. Restic env: `RESTIC_REPOSITORY`, `RESTIC_PASSWORD`, plus per-backend creds (S3-compatible: `AWS_ACCESS_KEY_ID`/`AWS_SECRET_ACCESS_KEY`, and `AWS_DEFAULT_REGION` when the resolved region is non-empty; B2: `B2_ACCOUNT_ID`/`B2_ACCOUNT_KEY`). Region defaults per driver: S3 and RustFS `us-east-1`, R2 `auto`, Wasabi/MinIO/Hetzner unset unless the user sets a region; B2 never sends `AWS_DEFAULT_REGION`. Passed only via `-e` on the transient container. The command string inherently carries the env assignments and is briefly visible in the remote process table and session logs — accepted for v1. Never persisted beyond the transient container lifetime, never written to host files, never logged by the application. Repository bootstrapping is idempotent: probe with `restic cat config`; exit 0 → exists; non-zero → `restic init`. A probe reporting an existing repository with a different password refuses init and surfaces the purge-first guidance. An explicit endpoint scheme is preserved (http:// becomes s3:http://..., https:// becomes s3:https://..., a schemeless endpoint stays s3:host/...). The repository path and password come from the `BackupRepository` row; the repository's pinned `driver`, `endpoint`, `bucket`, and `region` (copied from the account at creation) are used to build the `RESTIC_REPOSITORY` URL; the account's `BackupDestination` supplies only the current `access_key` and `secret_key` values. The `RESTIC_REPOSITORY` env var is set to the repository's immutable path.

The on-demand destination "Test connection" probe (GF-26) runs the same `restic cat config` but as a two-phase, bounded probe: a DOCKER preflight (`docker version --format '{{.Server.Version}}'`, 10s cap) followed by the RESTIC probe (50s cap), 60s worst case. A preflight timeout is reported as phase SSH, a preflight non-zero exit as phase DOCKER, a restic timeout as phase RESTIC; the restic-timeout message names the endpoint scheme (http vs https), DNS from the target host, and bucket access. Every FAILED result calls `Log::warning('backup_destination.probe_failed', ...)` with driver, endpoint, bucket, region, phase, elapsed_ms, and a redacted error string (no access_key, secret_key, repository_password, or raw command); `discardProbeContainer()` failures are logged at debug. D2 applies: neither phase blocks through the SSH read window without its own cap.

- **D4: Database dumps before volume snapshot** — Detect DB containers by parsing `docker ps -q` + `docker inspect --format '{{json .}}'` in PHP (image base: `postgres`, `mysql`/`mariadb`), after Stratum-owned containers are excluded before the inspect output is parsed. Dump into per-run host staging dir (`config('backup.staging_dir')/{serverId}/{backupId}/dumps`, default `/var/tmp/stratum`). Use sidecar dump containers (`docker run -d ...`), NOT `docker exec`, to avoid blocking `exec` timeout; they are removed by the run's best-effort `docker rm -f` cleanup rather than `--rm`. Credentials derived from container env (`POSTGRES_USER`/`POSTGRES_DB`, `MYSQL_USER`/`MYSQL_DATABASE`/`MYSQL_ROOT_PASSWORD`); fallbacks per engine. Non-derivable creds or a missing container ID → record `skipped` with reason; any container network mode is supported by joining the target's network namespace. Per-container status (`ok`/`skipped`/`failed`) in `Backup.manifest.db_dumps`. If ALL detected DB dumps failed/skipped → run FAILED. That mapping is deliberate: failing the run rather than quietly backing up an un-dumped database follows the same philosophy as UNKNOWN paths blocking plan finalization — safe by default — and the per-container skip reasons surface on the Plans screen and via the completion notification (gf19h/gf19i). Staging dir mounted into restic container at its own absolute path (`-v <stagedir>:<stagedir>:ro`) and backed up; cleaned up after run. The staging tree `<staging_dir>/<serverId>/<backupId>` is pre-created by BackupRunner before the first container mounts it (mkdir -p + non-recursive chown of the run directory via the RootTree root container); when that boundary preparation fails, the run FAILS before any host container launches — a completed backup never carries a staging manifest that was silently broken by an unwritable tree (amended 2026-12-10, run-117). Hosts carrying root-owned staging trees from runs before this fix need a one-time operator remediation: `sudo rm -rf /var/tmp/stratum` (staging is transient; snapshots live in the restic repo) or `sudo chown -R <ssh_user> /var/tmp/stratum`.

- **D4.1: Compose project files before volume snapshot** — Detect compose project files by parsing `docker inspect` labels `com.docker.compose.project`, `com.docker.compose.project.working_dir`, `com.docker.compose.project.config_files` on each container. Stage files into per-run host staging dir (`config('backup.staging_dir')/{serverId}/{backupId}/compose/{project}`). The `.env` sibling of the working dir is captured when readable directly or via the docker sidecar read; a missing one is optional. Files are never classified, never tier-affecting, never plan-blocking. Per-project status in `Backup.manifest.compose_files` with entry shape: `{project, working_dir, files, status: verified|failed, reason}` — status `verified` when every listed file staged, `failed` with reason when one was unreadable. A failure of the BASE compose staging directory (its `mkdir -p`) is infrastructure, not a per-project capture gap: the engine throws and the run FAILS rather than completing with a manifest whose every stack later verifies as "compose files not captured" (amended 2026-12-10, run-117 — same safe-by-default philosophy as D4's all-dumps-failed mapping). Staging dir mounted into restic container at its own absolute path (`-v <stagedir>:<stagedir>:ro`) and backed up; cleaned up after run. **Consumers:** the verified restore test (`verification-model.md` §1) reads the captured compose files and `.env` to launch the scratch stack; the migration helper (Phase 11) uses them to redeploy the stack on a target host.

- **D5: restic invocation + parsing** — `docker run -d --name ... -e <env> -v <path>:/host/path:ro ... restic/restic backup --json /host/path ... <dump-path>`. Parse final `summary` JSON line (message_type: "summary") for wire keys: `snapshot_id`, `files_new`, `data_added`, `total_files_processed`, `total_bytes_processed` → `Backup.manifest` (e.g. `manifest.snapshot`, `manifest.db_dumps`, `manifest.compose_files`). Wire-to-manifest mapping:
  - `data_added` (wire) → `manifest.snapshot.bytes_added`
  - `total_files_processed` (wire) → `manifest.snapshot.total_files`
  - `total_bytes_processed` (wire) → `manifest.snapshot.total_bytes`
  - `snapshot_id` (wire) → `manifest.snapshot.snapshot_id`
  - `files_new` (wire) → `manifest.snapshot.files_new`

  Verified against restic/restic `internal/ui/backup/json.go` (summaryOutput struct, tag v0.17.0). STATUS lines (message_type: "status") carry `bytes_done`/`files_done` — distinct from summary's `data_added`/`total_files_processed`/`total_bytes_processed`. Stderr tail (capped 4KB) → `manifest.error` on failure. Exit code 0 → `COMPLETED` + `snapshot_id` + `completed_at`; non-zero/killed → `FAILED` + `completed_at` + error.

- **D6: One-in-flight guard + row lifecycle** (reconciled 2026-09-29, amended 2026-10-03 P1-7, amended 2026-10-21 [RUN APPROVED 2026-10-21], see `docs/adr/0001`) — `BackupRunner` refuses to start when a `QUEUED` or `RUNNING` backup exists for the same `(server_id, repository_id)`; a run that was handed a row is exempt from its own guard. Before the guard, an **orphan reaper** force-fails stale in-flight rows for the same `(server_id, repository_id)` so a dead run can't strand the plan: a `RUNNING` row with `updated_at` (heartbeat age) older than the reap threshold is flipped to `FAILED` (`completed_at=<the row's original start time>`, `manifest.error='orphaned run — process died mid-poll; auto-reaped'`); likewise a `QUEUED` row older than the same threshold on `created_at` is flipped to `FAILED` with a distinct manifest error (`queued run never picked up — reaped`) — a row whose job was lost (Horizon restart) must not block the plan forever. The reap threshold is its own knob, `backup.reap_threshold_seconds`, distinct from the poll budget `backup.max_run_seconds` that bounds a live run (split in GF-34a, 2026-10-01); left unset it follows the poll budget at read time, so an unset key behaves exactly as it did while the two were one knob. The runner heartbeats during polling — every poll iteration of `DatabaseDumpEngine`'s dump loop and `ResticWrapper`'s init probe/init/backup/snapshots loops touches the backup row's `updated_at` BEFORE its `docker inspect`, so a timed-out round trip (caught and retried) still refreshes it (`BackupRunner` passes the row id into `initIfNeeded()`, `backup()` and `snapshotPaths()`) — so a live multi-hour initial backup that respects every phase budget keeps its age fresh and is not reaped. `reap_threshold_seconds` must therefore exceed the heartbeat-free gap, not just `backup.poll_interval_ms`: a live row's heartbeat age is bounded below by one poll interval (`poll_interval_ms / 1000` s) plus the longest heartbeat-free window in a run — several sequential SSH round trips (worst: the stretch from the row flipping RUNNING to the first heartbeat write — the staging `mkdir -p`, two `docker ps`/`docker inspect` pairs (runtime-env refresh and DB detection), the cleanup `rm -f` and `docker run -d`), each capped by the ~30s SSH read timeout — ~2 minutes at the 5s poll default, and unset it follows `max_run_seconds` (7200 s). Row lifecycle: **both paths create the row `QUEUED` (no `started_at`) BEFORE dispatching** (GF-25c) — the manual trigger (`runBackupNow`) and the scheduled path (`CreateBackupJob`) alike — so the run is visible in history even if no worker ever picks it up; both pass the row id to `RunBackupPlanJob(planId, destinationId, queuedBackupId)`, and `BackupRunner` ADOPTS it (flip to `RUNNING` + `started_at=now`, never a second row — its ID names the containers). Adoption is fail-closed: a non-QUEUED row, or one belonging to a different `(server, repository, plan)`, is refused (`InvalidArgumentException`). Migration fresh mode adopts a confirm-created QUEUED row through the same handed-off-row parameter; the create-in-runner path remains the legacy fallback for `RunBackupPlanJob` when no id is handed. Either way the row is updated to `COMPLETED`/`FAILED` + `completed_at` + manifest at end, and any throwable marks the row `FAILED` (try/finally). `RunBackupPlanJob` delegates to `BackupRunner` and, on any throwable, re-reads its row fresh: `FAILED` → notify only (the runner already flipped it); `RUNNING`, or `QUEUED` with `started_at` set → flip to `FAILED` + 4KB error tail + notify; `QUEUED` with `started_at` null → deliberately untouched (the run was blocked before adoption — refused, not failed).

[RUN APPROVED 2026-10-21] **CANCELED terminal status**: an operator cancel action writes `CANCELED` (distinct from `FAILED` — 'stopped by operator' vs 'went wrong'). Three invariants make it safe:
  (a) A `CANCELED` row does **not** satisfy the one-in-flight guard and sits outside the partial unique index predicate (`status in ('queued','running')`), so the `(server, repository)` pair is free again immediately.
  (b) A `CANCELED` run does **not** block the once-per-day scheduler guard — same treatment as `FAILED`.
  (c) The stale-row reaper's scope stays `QUEUED`+`RUNNING` and never touches `CANCELED` rows.

- **D7: Scope** — `BackupRunner::run(Server, BackupDestination, BackupPlan)` requires finalized plan (`finalized_at` set, `blocked_reason` null). Included paths = `$plan->items()->where('included', true)->storageItem.host_path`. The runner throws a `LogicException` when two included paths are path-boundary nested or identical (`A === B` or `B` starts with `A.'/'` — the identical-path case included), naming both paths (sibling-guard register). `RunBackupPlanJob` (ShouldQueue) resolves server via plan, delegates to `BackupRunner`. New `BackupDriver` enum (`s3`/`b2`/`r2`/`wasabi`/`minio`/`hetzner`/`rustfs`) is a pure value type; restic behavior lives behind the `BackupDriverDefinition` interface and `DriverRegistry` (`app/Services/Backup/Drivers/`). New `config/backup.php` (`restic_image`, `pg_image`, `mysql_image`, `staging_dir`, `poll_interval_ms`, `max_run_seconds`, `reap_threshold_seconds`).

- **D8: Progress telemetry (2026-10-30)** — backups.phase is a nullable string CHECK-constrained to the BackupPhase enum values DUMPING_DATABASES, STAGING_COMPOSE, BACKING_UP, FINALIZING, written by BackupRunner at the four call boundaries; both backups and restores carry nullable `progress_percent decimal(5,2)`, `progress_bytes_done`, `progress_total_bytes`, `progress_files_done`, `progress_total_files`; both wrappers run `docker logs --tail 20 <container> 2>&1` once per poll, parse the last restic `message_type=status` line with `ResticJsonParser::parseLatestStatus()`, and persist best-effort (try/catch, never fail the run); `progress_percent` is monotonic `max(previous, round(percent_done*100, 2))`; restore runs `restore --json <snapshot> --target <target>`; the UI renders the progress bar only when `progress_percent` is non-null, so pre-restic phases show phase text without a bar, and scans are excluded because they are not restic runs.

**Tracked gap:** Credentials reach the transient container through `-e` on the command string rather than an env file — a command-string gap explicitly deferred to Phase 12 (Security & hardening). Additionally, `SshConnection`'s failure exception messages embed the full command string — including `-e` credential assignments — which can flow into `manifest.error` (persisted) and the app log, violating the never-logged clause in D3. Standing rule (`docs/adr/0001`): exception messages that may embed commands are redacted at the source (`-e KEY=value` → `-e KEY=***`); no secondary scrubber at manifest-write time.

Implementation: `app/Services/Backup/BackupRunner.php`, `app/Services/Backup/ResticWrapper.php`, `app/Services/Backup/ResticJsonParser.php`, `app/Services/Backup/DatabaseDumpEngine.php`, `app/Services/Backup/DatabaseContainerDetector.php`, `app/Services/Backup/ComposeStagingEngine.php`, `app/Services/Backup/ResticRepository.php`, `app/Jobs/RunBackupPlanJob.php`, `app/Enums/BackupDriver.php`, `config/backup.php`.

## 3. Schedules & retention (Phase 7)

```
Every day, 02:00
Retention: 7 daily / 4 weekly / 12 monthly
```

Standard Horizon job queue: `CreateBackupJob`, `CleanupOldBackupsJob`. Nothing classification-specific here — this is plumbing.

Implementation (scheduling, §3.1–§3.3): `app/Jobs/CreateBackupJob.php`, `app/Jobs/CleanupOldBackupsJob.php`, `app/Support/CronSchedule.php` (`nextRun()`), `app/Enums/BackupStatus.php`.

### 3.1 Per-plan schedule

Each `BackupPlan` carries its own schedule configuration:

- `schedule_enabled` (bool, default `true`) — master on/off switch. A plan rebuild
  (`BackupPlanBuilder::build`) sets `schedule_enabled = false` on the superseded
  previous plan (the new plan keeps the default), and the scheduler dispatches only
  each server's most recent finalized plan — a replaced plan never keeps firing.
- `schedule_cron` (string, default `'0 2 * * *'`) — standard cron expression
- `schedule_timezone` (string, nullable) — timezone for the cron; when null, inherits the app timezone (`config('app.timezone')`)

The Plans page shows a **Schedule card** with:
- Enable/disable toggle
- Cron expression input (pre-filled with default)
- Timezone input (optional)
- **Next scheduled run** line computed from the cron via `CronSchedule::nextRun()` — shows "—" when disabled, the cron is invalid, or the cron has no computable next run (e.g. Feb 30)

The `CreateBackupJob` runs every minute via Laravel Scheduler and:
- Iterates the user(s)' finalized plans (`finalized_at` set, `blocked_reason` null) — there is no authenticated
  user in the scheduler/CLI context, so the job iterates every user (an explicit `userId` constructor argument
  restricts it to one)
- Checks if the plan's cron is due (using `CronSchedule::nextRun()` against today's start in the plan's timezone)
- Enforces a once-per-day guard on **success or an in-flight run**: skips if a `COMPLETED` **or `RUNNING`** `Backup` row was started in the current calendar day, or if a `QUEUED` row was created today (prevents double-dispatch while a queued run waits). The `RUNNING` arm is load-bearing: the cron due-gate stays "due" for the rest of the calendar day, so without it the first tick after a run starts would write a phantom `QUEUED` row that D6's one-in-flight guard refuses, and that phantom would then block every remaining tick of the day (the orphan reaper cannot clear it — it runs at the `runBackupNow` dispatch site and inside `BackupRunner::run()`, and a scheduler tick reaches neither). A `FAILED` run does **not** block — the next scheduler tick of the same day retries it (the job runs `everyMinute()`, so a persistently failing plan re-dispatches each minute; no retry counter, no backoff), so one transient failure can't leave the plan unprotected for 24h. [RUN APPROVED 2026-10-21] A `CANCELED` run does **not** block either — same treatment as `FAILED`: the next tick retries it, because an operator cancel is a deliberate stop, not a protection event.
- Requires the plan's server to have a `preferred_backup_destination_id` set
- Creates the plan's `Backup` row `QUEUED` and dispatches `RunBackupPlanJob(planId, destinationId, queuedBackupId)` for eligible plans
- A scheduled run on a plan without a resolvable preferred destination skips and sends the user a once-per-day mail notification (cache key `schedule-skip-notified:{plan_id}:{Y-m-d}`, TTL to end of day); schedule stays enabled; no synthetic Backup row

### 3.2 Per-repository retention

Each `BackupRepository` has its own retention policy, copied from the account's `BackupDestination` defaults at creation:

- `keep_daily` (unsigned int, default `7`)
- `keep_weekly` (unsigned int, default `4`)
- `keep_monthly` (unsigned int, default `12`)

The retention editor is a row action that opens a modal prefilled from the repository's current keep values. Validation: integer, min 0, max 366 for daily / max 52 for weekly / max 12 for monthly. An explicit `0/0/0` daily/weekly/monthly set is rejected; a full deletion must go through the typed-path Purge action. The account form's retention card is the default for new repositories; the repository row is editable.

The `CleanupOldBackupsJob` runs daily at 03:30 via Laravel Scheduler and:

- For each `BackupRepository` the user owns with retention values set **and at least one backup** (`whereHas('backups')`)
- Runs `restic forget --keep-daily N --keep-weekly N --keep-monthly N --prune` via the `BackupRunner`'s restic wrapper (ephemeral container, detached + poll pattern), once per repository — no `--host` flag, pruning the whole repository
- Logs the pruned snapshot count and stamps `pruned_at = now()` on the affected `Backup` rows (those whose `snapshot_id` is in the returned list); `Backup::scopeRestorable()` excludes those rows from the restore and migration pickers.

Per-run deletion also forgets that run's snapshot from the repository index (`BackupRunDeleter::delete()` calls `ResticWrapper::forgetSnapshot()` with no `--prune` before the DB transaction), so the snapshot stops being listed; the underlying data is reclaimed by the next scheduled cleanup above. Repository deletion and account deletion remain record-only by default (hide/tombstone): the repository row may be hidden or retained with its path and password so that re-assigning the server to the account can resume the same repository, and the remote repository and snapshots remain untouched. The explicit **Forget permanently** outcome hard-deletes the repository row; the remote restic repository and its snapshots remain on the storage backend and must be removed manually or via the recovery kit. They never touch the remote repository as a side effect of default deletion.

### 3.3 Preferred destination per server — per-repository model

Each `Server` has a nullable `preferred_backup_destination_id` FK → `backup_destinations` (nullOnDelete). The Server create/edit form includes a dropdown of the user's own destinations (scoped to `user_id`), labeled "Preferred Backup Destination" (helper text: "Used by the daily scheduled backup. Only your own destinations are shown."), with a "— none —" option. A server with no resolvable preferred destination has its scheduled jobs skipped with a once-per-day mail notification.

The scheduler (`DuePlanScheduler`) resolves the server's `preferred_backup_destination_id`, then checks for a `BackupRepository` where `backup_destination_id = preferred_backup_destination_id` AND `server_id = current_server_id`. If none exists, the repository row is auto-created defensively (lazy, idempotent); the first backup run probes with `restic cat config` and runs `restic init` if missing. The repository's `path` is derived once at creation as `<path_prefix>/server-<server id>` (or `server-<id>` when the prefix is empty) and stored immutably; its `retention` values are the defaults copied from the account's `BackupDestination` at creation time. The `Backup` row is then created with `repository_id` (the FK to `BackupRepository`) instead of `destination_id`. Retention values on the repository are editable; the cleanup job runs only for repositories with at least one backup (`whereHas('backups')`), reads repository values, and runs one job per repository, pruning the whole repository with no `--host` filter.

## 4. Restore (Phase 8)

Selective and always into a fresh location alongside the original — never in-place:

**Purge cutoff:** If a repository has been purged (`purged_at` set), backups completed at or before `purged_at` are not restorable (the restore page and migration picker hide them). A backup completed after the purge remains restorable and can be used for restore or migration even though the repository was purged.

```
☑ Database   ☑ Persistent files   ☐ Cache (never backed up anyway)
```

"Cache" is greyed out / unavailable by design, not just unchecked — reinforces to the user that excluded data was never a restore option, which matters for the Proxmox restore-safety conversation below.

A FAILED run never leaves its partial restored tree behind: `RestoreRunner`'s teardown removes the tree at `target_path` (`App\Services\Restore\RestoreTreeRetention`, the same policy a verified restore test uses for its scratch tree), because a partial copy of a whole snapshot can never be delivered and is a full-snapshot disk leak. A COMPLETED run keeps its tree — that IS the user's restored data. The retention window `restore.scratch_failed_retention_days` applies to a failed *verified restore test*'s scratch tree, which is kept for inspection and reaped by `ScratchRetentionSweeper`; it never keeps a failed restore's target.

### 4.1 Explicit include_paths mode

`Restore.include_paths` (nullable JSON array) selects explicit paths from the snapshot, replacing the component-preset include derivation entirely.

- **`include_paths === null`** (default) → component-preset behavior byte-identical: database-only restores the dump dir; persistent-only restores all snapshot paths except the dump dir; both restores everything (empty include list). The compose staging dir (`backup.staging_dir/<server id>/<backup id>/compose`) is a snapshot path, so it automatically rides persistent-only and both component presets (only the dump dir is filtered from persistent-only); database-only restores exclude it.
- **`include_paths === []`** (empty array) → `InvalidArgumentException` — an explicit selection of nothing is an error, never "restore everything".
- **`include_paths` non-null, non-empty** → each path is validated against the SNAPSHOT (not the user string):
  - Must be absolute (starts with `/`)
  - Must not contain `..` segments
  - Must exist as a listed node in the snapshot: the existence proof runs a `ResticWrapper::listDirectory` probe on the path's parent and accepts the path only when that listing succeeds and names its basename. A path not in the snapshot throws `InvalidArgumentException` listing every rejected path — never best-effort; a listing that cannot run (repository locked/busy, timeout) propagates and fails the row instead of validating the path
  - Duplicate paths are deduplicated
  - The explicit selection is capped at `restore.browse_max_selected` (default 50); an over-cap list is rejected with `InvalidArgumentException`
- **Glob literal handling**: restic `--include` arguments are treated as glob patterns (`*`, `?`, `[`, `]` are metacharacters). The runner backslash-escapes these metacharacters in each validated path BEFORE shell-quoting, so restic receives literal paths. Proven live against pinned `restic/restic` (0.19.1): a sibling path that merely matches the unescaped glob is restored, while the escaped form restores only the literal path. The escape sequence is: `\` → `\\`, `*` → `\*`, `?` → `\?`, `[` → `\[`, `]` → `\]` (order matters: escape backslash first to avoid double-escaping).
- **`--target` is always `buildTargetPath()`** — a user-supplied `target_path` is never used (P2-13); selecting paths never changes the target.
- **Audit**: `include_paths_count` (int) is added to the `restore.run` audit context in BOTH the SUCCESS and FAILURE arms — count only, no paths, no secrets.
- **Restic materializes the parent directory chain** of an included path under the target (e.g. including `/srv/app/data` creates `target/srv/app/data` with all intermediate directories). This is restic's documented restore behavior and is relied upon here.

Implementation: `app/Services/Restore/RestoreRunner.php`, `app/Jobs/RunRestoreJob.php`, `app/Enums/RestoreStatus.php`. The `compose_files` manifest section is restored per the component presets above.

## 5. Relationship to the Disk Layout Advisor (Phase 4.5)
 
The Disk Layout Advisor is not a separate backup path — it's a **script generator** that acts on classification output to change where cache data physically lives, so restic/vzdump never sees it in the first place:
 
```
DERIVED/REGENERATABLE path flagged (see classification-model.md §4)
        │
        ▼
Disk Layout Advisor generates a reviewable shell script:
  1. Create new disk (scsi1), mark backup=0
  2. mkfs + mount at /mnt/cache
  3. Stop affected containers
  4. rsync cache paths to new mount, bind-mount back into containers
  5. Restart containers
        │
        ▼
User reviews and runs manually — never automatic (Phase 4.5 v1 scope)
```
 
This changes the *input* to Phase 6 (smaller vzdump backups) but doesn't change the backup engine itself — restic still only ever sees what the planner tells it to see. The migration script is generation-only in v1; live Proxmox API execution is explicitly deferred.
 
The restore-side procedure this creates an obligation for (recreating the excluded disk empty, remounting, letting the app regenerate cache) is documented and scored in `verification-model.md`, not here — this file only covers the forward backup path.
 
### 5.1 Two-script split (hypervisor vs. guest)
 
The Disk Layout Advisor's output is **two separate scripts**, not one, because the platform's `ServerExecutor`/SSH connection reaches the Docker guest only — it has no established connection to the Proxmox hypervisor itself (no live Proxmox API integration in v1, per `architecture.md` non-goals). Presenting one combined script implies an access level the platform doesn't have and invites a user to try running hypervisor commands inside the guest shell, where they'll simply fail.
 
```
HYPERVISOR SCRIPT                          GUEST SCRIPT
(user runs manually on PVE host,           (user runs manually inside the VM/LXC,
 platform has no access here)               over the platform's existing SSH connection)
─────────────────────────────              ─────────────────────────────
1. Allocate disk on chosen storage         1. mkfs + mount new disk
   pool, size = classified path size       2. Stop affected containers
   + headroom, attach as new scsi/         3. rsync cache path to new mount
   virtio device, backup=0                 4. Rebind mount into containers
2. Confirm attach                          5. Restart containers
```
**Sequencing:** the UI gates the guest script behind explicit host confirmation (`host_confirmed_at` on the advisory, set by `confirmHostRun` action). The two scripts are stored separately (`host_script_content` / `guest_script_content`); `confirmRun` still transitions to USER_CONFIRMED_RUN. This is a hard dependency — the guest script's `mkfs` target device won't exist otherwise. Legacy rows with a single `script_content` blob render as-is in the host step card without heuristic re-splitting.

**LXC persistent mounting (follow-up fix, 2026-09-11):** For LXC guests, `/etc/fstab` is not how Proxmox containers mount block devices. The guest script emits a visible warning flagging that persistent LXC mounting must be done via the container config (`pct set <id> --mp0 …`), per the guest-type branch. The advisor does not invent an LXC mechanism — it flags the correct next manual step.

### 5.2 Inputs the Advisor must source dynamically (not hardcode)

Two values in the hypervisor script can't be placeholder constants:

- **Disk size** — computed from the flagged path's actual measured size (from `du`, already gathered in discovery, §3) plus headroom (e.g. current size × 1.3–1.5, rounded up), not a fixed guess like `20G`.
- **Storage pool name** — Proxmox pool naming varies (`local-lvm`, `local-zfs`, custom). This must come from a host fact gathered during Proxmox-guest detection (see `architecture.md`'s `host.proxmox_storage_pools` fact) or be asked of the user at Advisor-generation time — never hardcoded to `local-lvm`.

**Pool sourcing rule (follow-up fix, 2026-09-11):** When `host.proxmox_storage_pools` returns a non-empty list (ZFS- or LVM-backed guests), the UI presents a dropdown (`<flux:select>`) seeded with those pools. When the list is empty (VM guests whose disks are not LVM-VG/ZFS-backed, so no pool is visible from inside the guest), the UI renders a required free-text input (placeholder "Enter the zfs or lvm pool name on which we can create new volume here") and the **Generate** button stays disabled until the user enters a value. No fallback to `local-zfs` or `local-lvm` is ever used. The selected/typed pool name flows into `ScriptGenerator::generate()` and appears verbatim in the emitted commands.

Implementation: §5 is `app/Services/DiskLayout/ScriptGenerator.php`; pool sourcing reads the host fact from `app/Models/HostFact.php`.

### 5.3 Restore-safety warning placement
  
Both scripts should end with an explicit restore-safety reminder, not just the guest script — since a user may run the hypervisor step, get interrupted, and come back later having forgotten the guest step exists. The reminder text should point at the same restore-safety documentation `verification-model.md` §3 scores against.

## 6. Migration helper (Phase 11)

Given classification data, moving an app to a new host is: copy persistent volumes + db, skip cache. A migration optionally deploys the stack as well: the helper imports the captured database dumps, remaps named volumes, and starts the compose projects from the captured files - a one-click move. Orchestrator-managed stacks (Coolify/Dokploy) default to data-only delivery and can opt in.

The following decisions (M1–M5 from str-065) govern the migration helper:

- **M1 transport** — migration = a fresh `BackupRunner::run` on the source server (restic snapshot via the existing D1–D7 ephemeral-container engine) followed by a restic restore of that snapshot executed ON the target host. The restic repository (S3-compatible destination) is the transport; no direct host-to-host streaming (architecture rule 1 + decision D2 forbid it); all host interaction stays through `ServerExecutor`.

- **M2 data model** — no new entity: `Restore` gains a nullable `target_server_id` FK to `servers` (nullOnDelete). Null = same-host restore (existing semantics, unchanged); non-null = migration to that host. `server_id` stays the source/owning server. This is a column addition to an existing RECOVERY-layer entity, the same documented evolution pattern as `previous_plan_id` (§1.2) and `preferred_backup_destination_id` (§3.3) — no new entity, no boundary move, frozen `architecture.md` is untouched. A completed target restore may additionally carry `Deployment` rows — one per compose project as the stack record, plus a `__deployment__` sentinel row for whole-run failures that cannot be attributed to a specific project (e.g., missing compose files, planner exception). The sentinel is written with `FAILED` status on whole-run failure; a subsequent successful retry removes it. `Restore` remains the data record.

- **M3 scope** — server-scoped, not per-app/stack: `Application` rows are per-container (slug = image basename via `ContainerMountParser::imageSlug`), compose-project grouping stays out of the classification model; the deployer groups by compose project at deploy time, but compose project FILES ride the copy set per-container exactly like DB dumps — captured at discovery from docker inspect labels `com.docker.compose.project`, `com.docker.compose.project.working_dir`, `com.docker.compose.project.config_files`, plus a `.env` sibling of the working dir when present; never classified, never tier-affecting, never plan-blocking; no compose-project entity **in the classification model** — the `ComposeStack` record keyed on `(compose_project, compose_working_dir)` is the deliberate backup-layer exception (not a classification entity), carrying both `name_override` for display and `excluded_at` for exclusion. The copy set = the source server's latest finalized plan's included items **minus any items skipped by `ComposeStack.excluded_at` or `Application.backup_excluded_at`** plus all detected DB dumps **for non-excluded and non-archived applications** plus all detected compose project files **for non-excluded and non-archived stacks** — exactly what a snapshot already contains.

- **M4 freshness + destination** — the wizard offers two source modes. Fresh backup (default): at confirm the migration runs a NEW backup (copies current state; restic incremental makes it cheap when the server is already backed up) and the transport destination is the source server's `preferred_backup_destination_id` (no destination picker in the wizard). Existing backup (added 2026-10-25): the user picks one COMPLETED backup (latest 50, any destination) and the migration reuses that snapshot unchanged — the supported path when the source host is down — with the chosen backup's destination as the transport destination.

- **M5 safety** — the restore lands in a fresh directory on the target (`restore.base_dir`, keyed by target server id); the source is never modified (architecture rule 9 — never in-place). Shared guards: target owned by the same user; target not the source; target `connection_status` CONNECTED; a reap-before-guard sequence clears stale QUEUED/RUNNING rows on the target via `StaleInFlightRestoreReaper::reap()`, then the QUEUED/RUNNING guard enforces no in-flight restore on the target. Fresh-backup mode additionally requires: source latest plan finalized (`finalized_at` set, `blocked_reason` null); preferred destination set; no RUNNING Backup for (source, destination). Existing-backup mode instead requires: the chosen backup belongs to the source and the same user, is COMPLETED, carries a snapshot id, and is not pruned (`pruned_at` null).

### 6.1 Excluded-mount deploy source contract

When a migration restore opts into deployment (`deploy_after_restore = true`), mounts that were excluded from the backup plan (policy `SKIP` or `EXCLUDE`) may still need to be present in the deployed stack. The following contract governs how these mounts are sourced on the target server.

**Persisted source path.** Each `BackupPlanItem` carries a nullable `deploy_source_path` column. For plan items that require a deploy source, the migration wizard captures this path (defaulting to the storage item's original `host_path`) and persists it on the plan item. The path is stored at wizard-confirm time (defaulting to the storage item's host_path) and is available at deploy time without re-discovery.

**When a deploy source is required.** A plan item requires a deploy source path when **all** of the following are true (implemented in `DeploySourceRequirement::get()`):

- Policy is `SKIP` or `EXCLUDE`
- Mount type is `BIND` or `VOLUME` (TMPFS is excluded)
- The owning application's compose project has a staged compose entry in the backup manifest whose capture status is not `failed` (a missing status counts as staged)
- The application is not archived (`archived_at` is null)
- The application is not backup-excluded (`backup_excluded_at` is null)
- The item is one the planner applies: database volumes (VOLUME mount type on a database application) of **labelled** projects are excluded from the planner (only unlabelled projects include database volumes), so they do **not** require a deploy source.

**Block on missing or uncreatable source.** At deploy time (`MigrationDeployer::resolveExcludedSourcePaths()`), for every plan item that requires a deploy source:

- Regenerable and derived excluded mounts (classification `data_nature` = `REGENERATABLE` or `DERIVED`) need no deploy source: both are rebuildable by design (classification-model.md §0.1), so they are auto-resolved to `<deployRoot>/excluded-sources/<storage_item_id>`, a fresh system-owned empty directory under the deploy root (`deploy_source_path` is ignored even when a stale value is persisted). Persistent and unclassified (null/missing classification) mounts keep the user-path requirement. A stale item of any nature needs no deploy source — the mount no longer exists, so demanding its location is meaningless; staleness dominates classification, mirroring the wizard's filter.
- If a persistent item's `deploy_source_path` is not set (null or empty), the deployment is blocked.
- For every required item (persistent with a provided path, regenerable/derived with the auto path), resolution follows exists-or-create truth: an existing path of ANY type (directory, file, socket) on the target satisfies the requirement with no creation attempted; a missing directory mount is created with plain `mkdir -p` over `ServerExecutor`, falling back to `RootTree::prepare()` (boundary prep through a root container) when plain `mkdir -p` fails; a missing file mount blocks truthfully (the source probe reported a file for <host_path>; the path does not exist on the target — place the file there; auto-creation of a file bind is never attempted). The auto path is created like any required path; plain mkdir -p creates the excluded-sources base implicitly, with RootTree::prepare() as the fallback.
- Probe vocabulary: a missing path is probed on the SOURCE server; the probe must answer exactly `dir`, `file`, or `missing` (a `missing` answer follows the directory branch; an unanswerable probe blocks with no `mkdir` attempted). A missing path with a null `host_path` is never probed: an auto-resolved item (`requiresUserDeploySource()` false) takes the directory branch directly, and a user-path item blocks truthfully with the 'no source-side path to probe' reason.

A block throws `DeploymentExcludedMountsUnresolvedException`, which names every unresolved mount with its application, mount path, host path, and reason. Reasons use the current vocabulary: `missing source path (deploy_source_path not set)`; `the excluded mount has no source-side path to probe for <mount_path> (host_path is null)`; `cannot create <path>: mkdir failed (<detail>); boundary prep (root container) also failed`; `the source probe reported a file for <host_path>; the path does not exist on the target — place the file there`; or `cannot determine the excluded mount type for <host_path> (source probe returned: <observed stdout, or the exit code when empty>)`. The deployment does not proceed until all required sources are resolved.

**Live provided path — never staged, moved, or deleted.** When a valid `deploy_source_path` is provided, the deployment planner (`StackProjectPlanBuilder`) mounts it **live** into the deployed stack:

- For bind mounts (BIND): the compose override sets `source = destination = provided path` with `move = true` (a bind mount, not a copy).
- For named volumes (VOLUME): the compose override sets `source = destination = provided path` (the provided host path is bind-mounted as the volume's source).

The provided path is **never staged, copied, moved, or deleted** by the system. It is a live bind mount directly into the target containers. The user retains full ownership and lifecycle control of the path; the platform only references it in the generated compose override.

**Consistency with ADR.** This contract is mirrored in `docs/adr/0005-one-click-migration-deploy.md` decision 4.

Implementation: `app/Jobs/RunMigrationJob.php` owns both source modes (sourceServerId, targetServerId, backupId, restoreId — both rows pre-created by confirmMigration); `app/Services/Restore/RestoreRunner.php` (migration code path behind `target_server_id`), `app/Jobs/RunRestoreJob.php` (dispatch with target server), `app/Models/Restore.php` (new FK), migration for `restores.target_server_id`.
Deploy implementation: app/Services/Deploy/DeploymentPlanner.php (pure plan), app/Services/Deploy/DeployBundleBuilder.php, app/Services/Deploy/DatabaseImporter.php, app/Services/Deploy/ComposeStackLauncher.php, app/Services/Deploy/MigrationDeployer.php; trigger app/Jobs/RunDeploymentJob.php; decision docs/adr/0005-one-click-migration-deploy.md. StaleInFlightDeploymentReaper reaps stale deployment rows whose updated_at heartbeat is older than the deploy.reap_threshold_seconds (8100) knob, called from RunDeploymentJob before work and retryDeployment before its refusal guard.

## 7. Run provenance

Backups carry a `trigger` and `triggered_by` (migration `database/migrations/2026_10_24_120000_add_trigger_to_backups_table.php`: nullable string + nullable users FK with `nullOnDelete`). `App\Enums\BackupTrigger` stores `scheduled`, `manual`, and `migration`; labels are `Scheduled`/`Manual`/`Migration`.

- Scheduled rows are created by `app/Services/DuePlanScheduler.php` (`QUEUED`, trigger `SCHEDULED`, `triggered_by` null).
- Manual rows are created by the server plan page's run-backup action (`resources/views/pages/servers/⚡plan.blade.php` — `QUEUED`, trigger `MANUAL`, `triggered_by` `Auth::id()`), consumed by `app/Jobs/RunBackupPlanJob.php`.
- Migration rows are created by `app/Models/Backup.php::createQueuedRow()` called from `confirmMigration` (`QUEUED`, trigger `MIGRATION`, `triggered_by` `Auth::id()`).
- Rows created through `app/Services/Backup/BackupRunner.php::createBackupRow()` carry neither value, so run history renders `—`.

## 8. Backup savings model

- `baseline` = `app/Services/Measurements/DiskFootprintCalculator.php::forServer()` — newest df row per `mount_target`; only filesystems hosting an included plan item or `config('backup.staging_dir')` count; `overlay`/`tmpfs`/`devtmpfs`/`proc`/`sysfs`/`cgroup`/`lxcfs`/`loop` and `nfs`/`nfs4`/`cifs`/`smbfs`/`9p` are excluded; `MAX` `used_bytes` per filesystem, summed; mount target `/` hosts every absolute path.
- `scanned` = `manifest.snapshot.total_bytes` (restic `total_bytes_processed`).
- `stored` = `manifest.snapshot.stored_bytes` from `restic stats --mode raw-data` `total_size`.
- `reduction_pct` = `round((baseline − stored)/baseline × 100)` when both > 0.
- `coverage_pct` = `round(scanned/baseline × 100)` when both > 0.
- `excluded_bytes` = the latest finalized unblocked plan's `excluded_size_bytes`.

`0%` is a real result; a null (rendered `—`) means genuinely missing data. Defined by `app/Services/Backup/BackupSavings.php`.

Consumers: the report page + HTML/Markdown/JSON exports, the dashboard card, the server show card, and the metrics card.
