# ADR 0005: One-click migration deploy — compose stack redeploy from captured files

Date: 2026-10-27
Status: Accepted

## Context

Migration helpers stopped at data delivery because the orchestrator redeployed; named volumes start empty on a blind compose up; captured dumps were delivered as files only.

## Decision

1. **Optional compose deploy on completed migration restore.** A completed migration restore optionally deploys its compose projects (wizard checkbox, default ON; orchestrator-managed stacks default OFF).

2. **Deployment rows as stack record.** `Deployment` rows are the stack record per (restore, compose project); `Restore` remains the data record.

3. **Staging layout.** Data moves to `$HOME/stratum/apps/stratum-<targetServerId>-<restoreId>-<slug(project)>` (`DEPLOY_BASE_DIR` override via `config/deploy.php`'s `base_dir`). The deploy path uses a restore-scoped identity so retries preserve ownership.

4. **Excluded-mount deploy source contract.** Mounts with policy `SKIP` or `EXCLUDE` that require a deploy source (BIND or VOLUME mount type, belonging to a compose project with a staged manifest entry whose capture status is not `failed` (a missing status counts as staged), excluding archived and backup-excluded applications, and excluding database volumes of labelled projects) must have a `deploy_source_path` persisted on the `BackupPlanItem` **only when their classification `data_nature` is neither `REGENERATABLE` nor `DERIVED`**: regenerable and derived excluded mounts need no deploy source and are auto-resolved to `<deployRoot>/excluded-sources/<storage_item_id>` (a fresh system-owned empty directory under the deploy root). Both natures are rebuildable by design (classification-model.md §0.1); the deploy auto-resolve covers regenerable AND derived excluded mounts, while persistent and unclassified mounts keep the user-path requirement. The wizard captures the path for persistent items; the deploy planner validates it at deploy time. If a required persistent source is missing (`deploy_source_path` not set), the deployment is blocked with `DeploymentExcludedMountsUnresolvedException`. For each required path (a provided persistent path or an auto path), resolution follows exists-or-create truth: an existing path of ANY type (directory, file, socket) satisfies the requirement with no creation attempted; a missing directory mount is created with plain `mkdir -p` over `ServerExecutor`, falling back to `RootTree::prepare()` (boundary prep through a root container) when plain `mkdir -p` fails; a missing file mount blocks truthfully (auto-creation of a file bind is never attempted). The auto path is created like any required path; plain mkdir -p creates the excluded-sources base implicitly, with RootTree::prepare() as the fallback. Probe vocabulary: a missing path is probed on the SOURCE server and must answer exactly dir/file/missing (a missing answer follows the directory branch; an unanswerable probe blocks with no mkdir); a missing path with a null host_path is never probed — auto-resolved items take the directory branch directly, user-path items block with 'no source-side path to probe'. Unresolved mounts are named (application, mount path, host path, reason). The provided user path is mounted **live** into the deployed stack (for binds: `source = destination = provided path, move = true`; for volumes: `source = destination = provided path`) — it is **never staged, moved, or deleted** by the system; system-created auto paths are system-owned. The path is a live bind mount into the target containers; the user retains full ownership and lifecycle control of provided paths. Amended 2026-11-14 (task-952): stale items of any data_nature are also auto-resolved — staleness dominates classification.

5. **Volume remapping.** Named volumes become bind-backed volumes through a generated override; database-service volumes are excluded from the override.

6. **Database import.** Databases are imported from captured dumps with credentials from `Application.runtime_env`; a non-empty target refuses the import.

7. **Compose execution.** Compose runs through a pinned `docker:cli` helper container so the host needs no compose plugin.

8. **Failure behavior.** A failed deployment records a `Deployment` row with `FAILED` status. Manual retry (via the UI) runs `docker compose down` without `-v` to preserve ownership of staged volumes, removes only database volumes the deployment owns (those with the restore-scoped `<slug>_<key>` naming for non-explicit, non-external volumes), then re-runs the deploy phases. A whole-run failure that cannot be attributed to a specific project (e.g., missing compose files, planner exception) writes a `__deployment__` sentinel row with `FAILED` status; a subsequent successful retry removes this sentinel.

9. **Terminal env_file semantics.** On the **deploy path** (`rewrite()` / `resolveServiceEnvFileForDeploy()` at `app/Services/Deploy/DeployComposeRewriter.php:693-697`), an absolute `env_file` path not matched against staged files causes the migration to abort immediately with a `RuntimeException` naming the unmatched absolute path — this occurs BEFORE any half-deployment begins, because a half-deployed migration is worse than a clear abort. On the **verification path** (`resolveServiceEnvFile()` at `app/Services/Deploy/DeployComposeRewriter.php:720-732`), unmatched absolute `env_file` entries are dropped with a logged warning (`Log::warning('verification env_file entry dropped', ...)`) so the Recovery Score reflects what actually ran rather than failing the entire restore. Rationale: a half-deployed migration leaves inconsistent state; verification must score reality even when data is absent.

## Consequences

- `backup-model.md` section 6 amended to reflect the deploy path.
- New `config/deploy.php` keys: `base_dir`, `compose_helper_image`, `db_ready_timeout_seconds`, `db_poll_interval_ms`, `up_timeout_seconds`, `log_tail_lines`.
- `Restore` remains the data record; `Deployment` rows carry the stack record.
- Non-root SSH unchanged (architecture rule 3).
- Only compose projects with staged files deploy.

## Alternatives Considered

| Alternative | Rejected Because |
|-------------|------------------|
| Always deploy on migration | Orchestrator-managed stacks (Coolify/Dokploy) manage their own deployments; forced redeploy breaks their model |
| Auto-retry on deploy failure | Deploy failures often need operator investigation (missing env, port conflicts); silent retry masks root cause |
| Roll back data on deploy failure | Data is the user's asset; a failed compose up doesn't corrupt the staged volumes — leave them intact for manual recovery |
| Ship a Go agent for compose | SSH + `docker:cli` helper container meets v1 latency; agent is deferred until latency is a proven bottleneck (docs/roadmap.md "Deliberately deferred") |