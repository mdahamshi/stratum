# Migration helper

Move an app's data to another host: copy persistent volumes + database dumps, skip cache, then optionally redeploy the compose stack on the target. A migration is **data delivery plus optional deploy** — a one-click move, not a live cutover (`docs/backup-model.md:307`).

## M1–M5: how the migration runs

Five decisions govern the helper (`docs/backup-model.md:309-319`):

- **M1 — transport.** A fresh `BackupRunner::run` on the source server produces the restic snapshot (ephemeral container engine, D1–D7), then a restic restore of that snapshot executes **on the target host**. The restic repository (S3-compatible destination) is the transport — no direct host-to-host streaming, all host interaction through `ServerExecutor` (`docs/backup-model.md:311`).
- **M2 — data model.** No new entity: `Restore` gains a nullable `target_server_id` FK to `servers`. Null = same-host restore (unchanged semantics); non-null = migration to that host, and `server_id` stays the source/owning server (`app/Models/Restore.php:20,36`; `docs/backup-model.md:313`). A completed target restore may carry `Deployment` rows — one per compose project — plus a `__deployment__` sentinel row for whole-run failures not attributable to one project.
- **M3 — scope.** Server-scoped, not per-app. The copy set is the source's latest finalized plan's included items (minus anything skipped by `ComposeStack.excluded_at` or `Application.backup_excluded_at`), plus all detected DB dumps for non-excluded, non-archived applications, plus all detected compose project files for non-excluded, non-archived stacks (`docs/backup-model.md:315`).
- **M4 — freshness + destination.** Two source modes:
  - **Fresh backup (default):** at confirm, a new backup runs on the source and is transported. Destination is the source's `preferred_backup_destination_id` — there is **no destination picker in the wizard** (`docs/backup-model.md:317`).
  - **Existing backup:** pick one COMPLETED backup from the latest 50 (any destination) and reuse that snapshot unchanged — the supported path when the source host is down (`docs/backup-model.md:317`).
- **M5 — safety.** The restore lands in a fresh directory on the target under `restore.base_dir` keyed by target server id; the source is never modified (architecture rule 9). Guards: target and source share a user, target is not the source, target `connection_status` is CONNECTED, stale QUEUED/RUNNING rows on the target are reaped first via `StaleInFlightRestoreReaper::reap()`, then the QUEUED/RUNNING guard refuses an in-flight restore on the target. Fresh mode additionally requires a finalized, unblocked plan, a preferred destination set, and no RUNNING backup for (source, destination). Existing mode requires the chosen backup to belong to the source and user, be COMPLETED, carry a snapshot id, and not be pruned (`docs/backup-model.md:319`).

## Running the job

`RunMigrationJob` owns both source modes — both rows (Backup QUEUED/COMPLETED + Restore QUEUED) are pre-created by `confirmMigration` and adopted here (`app/Jobs/RunMigrationJob.php:62-79`). It runs on the `backup` queue / `redis-long` connection with a 7200s timeout and one attempt (`app/Jobs/RunMigrationJob.php:47-51`), then applies guards 1–3 (shared user, target ≠ source, target CONNECTED), the reap, and guard 7 (no other QUEUED/RUNNING restore on the target; the owned row is exempt) before filling the backup (fresh mode) and dispatching `RunRestoreJob` (`app/Jobs/RunMigrationJob.php:98-176`). Any throwable marks the owned rows FAILED so the history card surfaces the failure (`app/Jobs/RunMigrationJob.php:177-229`).

## Optional stack deploy

When the restore opts in (`deploy_after_restore = true`, `app/Models/Restore.php:24,40`), a completed migration restore optionally deploys its compose projects — wizard checkbox, default **ON**; orchestrator-managed stacks (Coolify/Dokploy) default **OFF**, because they manage their own deployments (`docs/adr/0005-one-click-migration-deploy.md:12-13,40-41`).

Deploy details (`docs/adr/0005-one-click-migration-deploy.md`; `docs/backup-model.md:321-355`):

- **Staging.** Data moves to `$HOME/stratum/apps/stratum-<targetServerId>-<restoreId>-<slug(project)>`, overridable via `DEPLOY_BASE_DIR` (`config/deploy.php:10`; `docs/adr/0005-one-click-migration-deploy.md:16`).
- **Excluded-mount contract.** Mounts with policy `SKIP`/`EXCLUDE` that require a deploy source (BIND or VOLUME, belonging to a compose project with a staged manifest entry whose capture status is not `failed` — missing status counts as staged — excluding archived, backup-excluded applications, and database volumes of labelled projects) need a `deploy_source_path` persisted on the `BackupPlanItem` **only when their `data_nature` is neither `REGENERATABLE` nor `DERIVED`**. REGENERATABLE/DERIVED excluded mounts are rebuildable by design and auto-resolve to `<deployRoot>/excluded-sources/<storage_item_id>`, a fresh system-owned empty directory under the deploy root (`docs/adr/0005-one-click-migration-deploy.md:18`; `docs/backup-model.md:327-338`).
- **Resolution.** Each required path follows exists-or-create truth: an existing path of any type satisfies the requirement; a missing directory is created with `mkdir -p` over `ServerExecutor`, falling back to `RootTree::prepare()` (root container boundary prep); a missing file mount blocks truthfully — auto-creating a file bind is never attempted. A block throws `DeploymentExcludedMountsUnresolvedException` naming every unresolved mount (`docs/backup-model.md:340-343`).
- **Live provided path.** A valid `deploy_source_path` is mounted live into the stack — bind for BIND mounts, source for VOLUME mounts — never staged, copied, moved, or deleted by the system (`docs/backup-model.md:345-350`).
- **Volume remapping.** Named volumes become bind-backed volumes via a generated compose override; database-service volumes are excluded from the override (`docs/adr/0005-one-click-migration-deploy.md:20`).
- **Database import.** Databases import from captured dumps with credentials from `Application.runtime_env`; a non-empty target refuses the import (`docs/adr/0005-one-click-migration-deploy.md:22`).
- **Compose execution.** Compose runs through a pinned `docker:cli` helper container — the host needs no compose plugin (`config/deploy.php:19`; `docs/adr/0005-one-click-migration-deploy.md:24`).
- **Failure behavior.** A failed deployment records a `Deployment` row with `FAILED` status. Manual retry runs `docker compose down` without `-v` (to preserve ownership of staged volumes), removes only database volumes the deployment owns, then re-runs the deploy phases. A whole-run failure writes the `__deployment__` sentinel row with `FAILED`; a successful retry removes it (`docs/adr/0005-one-click-migration-deploy.md:26`).
- **env_file staging.** When a stack's compose references an absolute `env_file` that is not among the migration's staged files, the migration aborts cleanly before deploying anything and names the path (`app/Services/Deploy/DeployComposeRewriter.php:693-697`).

Deploy config keys (`config/deploy.php`): `base_dir`, `compose_helper_image` (default `docker:cli`), `db_ready_timeout_seconds` (120), `db_poll_interval_ms` (2000), `up_timeout_seconds` (900), `import_timeout_seconds` (900), `log_tail_lines` (200), `reap_threshold_seconds` (8100).

## What this page does not claim

- **No Coolify/Dokploy detection exists yet.** Grepping `app/` for Coolify/Dokploy finds only a remedy string (`app/Services/Verification/RestoreTestRunner.php:446`) — no detector class. Phase 15 (Coolify/Dokploy *detection*) is Month-4 roadmap work (`site/advanced/coolify-dokploy.md:9-11`), so do not claim detection works; the Coolify/Dokploy guidance stands as: orchestrator-managed stacks default to data-only migration delivery with opt-in deploy (`docs/backup-model.md:307`; `docs/adr/0005-one-click-migration-deploy.md:40`).
- **`app/Services/Migration/` does not exist** — referenced by this page's Draft callout, but v1 deployment logic lives under `app/Services/Deploy/` (`DeploymentPlanner`, `DeployBundleBuilder`, `DatabaseImporter`, `ComposeStackLauncher`, `MigrationDeployer`, job `RunDeploymentJob`).

## Links

- `docs/backup-model.md` §6 (migration helper M1–M5, deploy source contract), §6.1
- `docs/adr/0005-one-click-migration-deploy.md`
- `app/Jobs/RunMigrationJob.php`, `app/Models/Restore.php`, `app/Services/Deploy/`
- `config/deploy.php`
- [Restore](../using/restore)
- [Coolify / Dokploy notes](../advanced/coolify-dokploy)
