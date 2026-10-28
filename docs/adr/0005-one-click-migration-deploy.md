# ADR 0005: One-click migration deploy — compose stack redeploy from captured files

Date: 2026-10-27
Status: Accepted

## Context

Migration helpers stopped at data delivery because the orchestrator redeployed; named volumes start empty on a blind compose up; captured dumps were delivered as files only.

## Decision

1. **Optional compose deploy on completed migration restore.** A completed migration restore optionally deploys its compose projects (wizard checkbox, default ON; orchestrator-managed stacks default OFF).

2. **Deployment rows as stack record.** `Deployment` rows are the stack record per (restore, compose project); `Restore` remains the data record.

3. **Staging layout.** Data moves to `$HOME/stratum/apps/stratum-<targetServerId>-<restoreId>-<slug(project)>` (`DEPLOY_BASE_DIR` override via `config/deploy.php`'s `base_dir`). The deploy path uses a restore-scoped identity so retries preserve ownership.

4. **Volume remapping.** Named volumes become bind-backed volumes through a generated override; database-service volumes are excluded from the override.

5. **Database import.** Databases are imported from captured dumps with credentials from `Application.runtime_env`; a non-empty target refuses the import.

6. **Compose execution.** Compose runs through a pinned `docker:cli` helper container so the host needs no compose plugin.

7. **Failure behavior.** A failed deployment records a `Deployment` row with `FAILED` status. Manual retry (via the UI) runs `docker compose down` without `-v` to preserve ownership of staged volumes, removes only database volumes the deployment owns (those with the restore-scoped `<slug>_<key>` naming for non-explicit, non-external volumes), then re-runs the deploy phases. A whole-run failure that cannot be attributed to a specific project (e.g., missing compose files, planner exception) writes a `__deployment__` sentinel row with `FAILED` status; a subsequent successful retry removes this sentinel.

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