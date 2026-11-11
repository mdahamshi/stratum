# ADR 0007 — Stack-level verified restore test

## Status

Accepted

## Context

The verified restore test is the second differentiator feature that proves recovery confidence at the Docker/VPS tier — nothing at this price point has it. The test must verify that a backed-up stack can be fully restored and becomes healthy. The current design (the current per-container verified restore test) needs to be elevated to the compose-project level so that:

1. The unit of verification is meaningful — a compose project with multiple services, not an isolated container.
2. Database-backed applications are properly included, since their data lives in a volume that must also be restored.
3. The test exercises the full stack lifecycle: compose up, DB boot, service health checks, and exit-free execution.
4. The failure taxonomy is aligned with compose-stage concerns rather than per-container concerns.

The verified restore test selects every application that owns at least one PERSISTENT docker-volume storage item, ordered by that application's largest PERSISTENT item's size descending (null counts as 0), and verifies them one at a time in one run, one scratch target at a time; when no PERSISTENT application exists, it falls back to the first application with an image, skipping Stratum-owned rows (per verification-model.md §1).

## Decision

The verified restore test's unit is **one compose project** when it contains at least one application with `PERSISTENT` data; otherwise it is **one standalone application** (no compose project). A compose project is defined by a shared `com.docker.compose.project` label across its services. Grouping is by `(compose_project, compose_working_dir)`, not only the project label. This means:

- If a host runs `app-web`, `app-db`, and `app-cache` all under the same compose project `myapp`, the unit is that single compose project `myapp`.
- If a host runs only a standalone `postgres` container with no compose project, the unit is that single application.
- The unit restores its persistent volumes plus the captured compose files and `.env`, using DB dumps only as a fallback when the restored DB volume is absent or excluded.

The stack launches with these constraints:

- A **unique project slug** `stratum-verify-<server id>-<run id>-<project slug>`.
- **No** `container_name` overrides — let Docker Compose generate names.
- **No** published ports (`ports:` entries are omitted from the launched stack).
- An **internal-only network** — a generated internal network with no egress, not `--network none`.
- **Scratch named volumes** — volumes named with a run-specific prefix that are automatically torn down after the test.
- **Per-service resource caps** — memory and CPU limits per service to prevent a single service from exhausting host resources.

The run passes **only when every service with a healthcheck is healthy** and **no service exits non-zero**. A service without a healthcheck passes while running and fails on a non-zero exit. The test waits for each healthcheck to reach `healthy` within a configurable window before deciding the service is healthy.

A `verification_run_stacks` row records each unit. The schema captures:

- `verification_run_stacks`: `id`, `verification_run_id`, `stack_key`, `display_name`, `status` (pending/passed/failed), `health_check`, `rto_seconds`, `error`, `failure_class`, `started_at`, `completed_at`.
- Per-service rows in the existing `verification_run_apps`, linked by `verification_run_stack_id`: `application_name`, `status`, `health_check`, `rto_seconds`, `error`, `failure_class`.

The five stack failure classes are ADDED alongside the existing seven (`connect`, `restore`, `image_prepare`, `container_create`, `container_start`, `readiness`, `verification`), which stay for standalone applications.

## Isolation rules

The verified restore test operates in a fully isolated scratch environment. The scratch stack uses a generated internal network with no egress, no published ports, and resource caps (memory and CPU limits per service). Each service's named volume is mounted from a host path that is separate from the live host — volumes use a run-specific prefix to avoid collisions with production data. The test does not depend on host networking, DNS, or any external services. If a service has a healthcheck, the test waits for it to reach `healthy` within a configurable window; if the window expires the service is marked unhealthy and the run fails. No service is allowed to exit with a non-zero code — any exit causes the entire run to fail. The isolation ensures that a failure in one service cannot directly affect others, and the test results are repeatable across different host environments.

## Database strategy

When the compose project contains one or more applications with `PERSISTENT` data that include database services, the verified restore test restores the database from its persistent volume snapshot first. The database service then boots inside the scratch target with its data directory mounted from the restored volume. The DB boots from the restored physical volume and waits for its compose healthcheck. If the restored DB volume is absent or excluded, the test falls back to restoring any SQL dump files that were captured during discovery (`.sql` dumps from `pg_dump`/`mysqldump`). The DB boot is tracked as its own failure class (`Database startup failure`) — if the database does not reach a healthy state within the window, the entire run is marked as failed with that class, regardless of whether other services started correctly. This ensures that database-dependent stacks are validated end-to-end, not just the application services that depend on the database.

## Result model

A `verification_run_stacks` row records each unit. The schema captures:

- `verification_run_stacks`: `id`, `verification_run_id`, `stack_key`, `display_name`, `status` (pending/passed/failed), `health_check`, `rto_seconds`, `error`, `failure_class`, `started_at`, `completed_at`.
- Per-service rows in the existing `verification_run_apps`, linked by `verification_run_stack_id`: `application_name`, `status`, `health_check`, `rto_seconds`, `error`, `failure_class`.

Each service's outcome is recorded individually. The RTO for the run is the maximum per-application RTO across all services. Failed services retain their error messages and failure classes on their child rows.

## Failure classes

The five stack failure classes are ADDED (the existing seven stay for standalone applications):

| Class | Label | Stage that emits it | Retryable |
|---|---|---|---|
| `compose_stage` | Compose staging error | `docker compose up` preparation / config resolution | ✅ |
| `compose_up` | Stack startup failure | Services failing to start after `docker compose up` | ✅ |
| `db_boot` | Database startup failure | Database service not reaching healthy state within the window | ❌ |
| `stack_readiness` | Stack readiness failure | Health check never reaches `healthy` within the window | ❌ |
| `service_exited` | Service exited | At least one service exited with non-zero code | ❌ |

Each service in the run is assigned exactly one of these five classes (or no class if the run passes). The class is derived at the seam that failed, stored per service as `verification_run_apps.failure_class`, and summarized on the run. The five stack classes are added; they do not replace the previous seven-class taxonomy.

## Alternatives considered

| # | Alternative | Rationale for rejection |
|---|---|---|
| 1 | **Keeping per-container verification** | Per-container tests lose the compose-project context — a DB container might pass while its dependent web service fails, or vice versa. The unit of verification must be the project so that all services in a stack are validated together. |
| 2 | **Excluding DB-backed apps** | Databases are first-class citizens in a storage-aware backup platform. Excluding them from verification would leave the most critical data path untested. DB boot is its own failure class (`Database startup failure`) within the stack. |
| 3 | **Generating a compose file from Application records** | Applications may have stale or incomplete compose metadata. Generating a synthetic compose file loses the original `working_dir`, `config_files`, and `.env` context. The test must use the captured compose files from discovery, not synthetic reconstructions. |
| 4 | **Booting the stack on the live network** | Booting on the live network risks interfering with running services, exposes the test to network-dependent healthcheck flakiness, and does not exercise the scratch/isolated environment that proves the data is truly portable. The scratch stack with an internal network is the v1 requirement. |

## Consequences

- **Wider test scope per run**: One compose project may contain 1–10 services, so a single verified restore test bootstraps more code paths than a per-container test, catching integration failures (service-to-service communication, volume ordering, network configs) that container-level tests miss.
- **DB boot as critical path**: Databases are now verified as part of the stack. The `Database startup failure` failure class ensures that a failed database startup is distinctly tracked and retried separately from compose or service-level failures.
- **Isolated network by default**: An internal network with no egress per scratch stack means the test does not depend on host networking, DNS, or external services. This makes the test repeatable across different host environments.
- **Scratch volume lifecycle**: Named volumes are created with a run-specific prefix and auto-cleaned up on test completion (or after the retention window on failure). This prevents volume accumulation across runs.
- **Resource caps as safety net**: Per-service memory/CPU caps prevent a misbehaving service from OOM-killing the scratch container and masking other failures. The caps are generous enough for typical workloads but hard enough to catch runaway processes.
- **Unique project slug**: `stratum-verify-<server id>-<run id>-<project slug>` avoids name collisions when multiple stacks on the same host have similar compose project names.
- **No published ports**: Omitting `ports:` from the launched compose config ensures the test only validates the internal stack topology, not host-port mapping. This also eliminates a source of non-determinism (port conflicts on the host).
- **Five failure classes provide granular remediation**: Each class maps to a specific remediation path. The five stack classes are added alongside the existing seven, which remain for standalone applications.
