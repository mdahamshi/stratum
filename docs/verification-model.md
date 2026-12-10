# Verification Model — Recovery Score

This is the second differentiator. Nothing at this price point does verified restore + a legible score — CloudCasa proves people pay for the concept, at Kubernetes/enterprise pricing, not the Docker/VPS tier.

## 1. Two distinct checks, not one

Keep these separate internally even though they roll into one score — a backup that checksums clean but has never been booted is not the same risk profile as one that's actually been restored and health-checked:

- **Integrity check** — does the backup data survive a checksum/hash pass (cheap, can run often).
- **Verified restore test** — the unit is **one compose project** when it contains at least one application with `PERSISTENT` data; otherwise it is **one standalone application** (no compose project). A compose project is defined by a shared `com.docker.compose.project` label across its services, grouped by `(compose_project, compose_working_dir)`. The test restores the unit's persistent volumes plus the captured compose files and `.env`, using DB dumps only as a fallback when the restored DB volume is absent or excluded. The stack launches in a fully isolated scratch environment with:
  - A **unique project slug** `stratum-verify-<server id>-<run id>-<project slug>`
  - **No** `container_name` overrides — let Docker Compose generate names
  - **No** published ports (`ports:` entries are omitted)
  - An **internal-only network** — a generated internal network with no egress
  - **Scratch named volumes** — volumes named with a run-specific prefix, auto-cleaned on teardown
  - **Per-service resource caps** — memory and CPU limits per service
  - **env_file resolution** — absolute `env_file` entries are rewritten to their staged copy or dropped with a logged reason, because the verification compose helper sees only the deploy tree

Stratum's own scratch and sidecar containers are never discovered or backed up. The verification stack containers and the standalone scratch container (`stratum-restore-test-` prefix) carry `com.stratum.managed` (the stack containers have no container-name prefix, only the label and the compose project slug); the backup/restore sidecar families (restic sidecars, database dump containers) carry no label and are covered by name prefixes only. All are filtered by label and/or by the `stratum-verify-`, `stratum-restore-test-`, `stratum-restic-`, `stratum-dump-`, and `stratum-deploy-` name prefixes.

The database strategy: when the compose project contains applications with `PERSISTENT` data that include database services, the test restores the database from its persistent volume snapshot first. The database service boots inside the scratch target with its data directory mounted from the restored volume, then waits on an engine readiness probe (`pg_isready` / `mysqladmin ping`) inside `StackDatabaseBooter`; the compose healthcheck is polled afterwards at stack level by `StackRestoreTester`. If the restored DB volume is absent or excluded, the test falls back to restoring SQL dump files captured during discovery.

The run passes **only when every service with a healthcheck is healthy** and **no service exits non-zero**. A service without a healthcheck passes while running and fails on a non-zero exit. The test waits for each healthcheck to reach `healthy` within a configurable window. At least one application service must be healthy/running. Services without a healthcheck must hold the ready state for the soak window (default 120s) before the run passes, because time is the only proof a healthcheck-less service has.

An excluded `PERSISTENT` path is not a restore failure. When the backup plan excludes a unit's `PERSISTENT` bind path (it lies outside every snapshot root) or its named volume (absent from the snapshot), the subject is recorded `unverifiable` — unless an `ok` database dump for the owning application covers the excluded database volume (the dump is a real fallback). An unverifiable subject does not fail the run. A run passes only when at least one verifiable unit passed and no unit failed; a run whose units are all unverifiable fails with a no-verifiable-units message that summarizes the units' actual distinct reasons — excluded PERSISTENT paths, compose files not captured at backup time, or built-image drift — rather than assuming any one of them (amended 2026-12-10, run-117). The remedy is to provide the excluded path as an excluded-mount source when deploying the restored stack.

Tear down covers the scratch **data**, not just the containers: a verified restore test materialises a full copy of the snapshot on the host, so leaving it behind would leak a complete backup per run. A passing test deletes its tree (scratch volumes and network); a failing one keeps it briefly (`restore.scratch_failed_retention_days`, default 7) so the failure stays inspectable, and a retention sweep reaps whatever ages out. An orphaned run — one whose process died before the test's own teardown ran — has its scratch **stack** stopped and removed by the stale-run reaper (containers by their `com.stratum.managed`/`com.stratum.run` labels, volumes and networks by the run's `stratum-verify-<server>-<run>-` name prefix), and the retention sweep removes any containers, volumes and networks a reaped tree still has left. The tree itself always belongs to the retention window — the stack teardown never removes scratch data. The test operates on an internal network with per-service resource caps — it exists to prove the data boots, never to serve traffic or be able to take the host down with it. Before a single byte is written, the free space on the scratch base dir's filesystem is checked against the snapshot size plus a configured floor, so an impossible restore fails immediately with the numbers instead of dying halfway through a full disk.

The verified restore test selects every subject unit (compose project with at least one PERSISTENT application, otherwise standalone application with an image), ordered by the unit's largest PERSISTENT item's size descending (null counts as 0), and verifies them one at a time in one run, one scratch target at a time.

Each unit's outcome (health, RTO, error) is recorded in `verification_run_stacks`; each service's outcome is recorded in `verification_run_apps` linked by `verification_run_stack_id`. The run's RTO is the maximum per-service RTO across the unit. A run passes only when every service with a healthcheck is healthy and no service exits non-zero; it fails on any unhealthy service, non-zero exit, or launch failure. Failed services retain their error messages and failure classes on their child rows.

### Failure classes

The failure taxonomy has two tracks:

**Standalone application track** (existing seven classes, for units without a compose project):

| Class | Label | Stage that emits it | Retryable | Remediation hint |
|---|---|---|---|---|
| `connect` | Infrastructure error | SSH connection / snapshot path resolution | ✅ | Check the SSH connection, credentials, and network reachability to the target host, then retry. |
| `restore` | Restore failure | Restic restore operation | ❌ | Inspect the restic restore logs and repository integrity, then retry the restore. |
| `image_prepare` | Image preparation error | `docker image inspect`, then bounded `docker pull` governed by `restore.image_pull_timeout_seconds` (default 600), then `docker run --pull=never` | ✅ | Verify the container image name and registry credentials, then retry. |
| `container_create` | Docker execution error | `docker run -d` launch (create + start in one call), launch timeout bounded by `restore.container_launch_timeout_seconds` (default 120) | ✅ | Inspect Docker daemon health and available resources, then retry. |
| `container_start` | Container startup failure | Container exiting non-zero after launch (no healthcheck or before reaching healthy). No `docker container start` command. | ❌ | Review the container logs and startup command, then fix and retry. |
| `readiness` | Readiness failure | Health check never reaches healthy within the window, or container exits before healthcheck passes (readiness_exit) | ❌ | Check the image HEALTHCHECK command and the application startup timing, then retry. |
| `verification` | Restore verification failure | Scratch container runs with `--network none`; no data-assertion step is performed yet | ❌ | Review the verification steps and retry the restore test. |

**Stack track** (five classes added by ADR 0007, for compose project units):

| Class | Label | Stage that emits it | Retryable | Remediation hint |
|---|---|---|---|---|
| `compose_stage` | Compose staging error | `docker compose up` preparation / config resolution | ✅ | Inspect the captured compose files and the scratch staging path, then retry. |
| `compose_up` | Stack startup failure | Services failing to start after `docker compose up` | ✅ | Inspect the stack launch logs and Docker daemon health, then retry. |
| `db_boot` | Database startup failure | Database service not reaching healthy state within the window | ❌ | Inspect the database service logs and the restored data volume, then retry. |
| `stack_readiness` | Stack readiness failure | Health check never reaches `healthy` within the window | ❌ | Review the unhealthy service logs and its healthcheck, then retry. |
| `service_exited` | Service exited | At least one service exited with non-zero code | ❌ | Review the exited service logs and its startup command, then fix and retry. |
| `offline_boot` | Boot-time network dependency | Service init installs packages from the network at boot; the isolated scratch network has no egress, so readiness is unreachable | ❌ | A service installs packages from the network at boot; the isolated restore network blocks this. Bake the packages into the image or drop the boot-time install, then retry. |

Build-only one-shot services (compose services with a build section and no image) map to the conventional <project>-<service> image when it exists on the source host (confirmed at verification staging via a read-only docker image inspect); when it does not, the service is excluded from the scratch stack with a logged reason and the remaining services boot without it.
The stack pull stage inspects each service image on the source host and pulls only the missing ones, so locally built images are never pulled from a registry.
Locally built images are verified against the backup-time image id recorded in the manifest; when the host image no longer matches it (rebuilt or pruned), the unit is recorded unverifiable with that reason - push built images to a registry to make restores verifiable.
A stack whose compose definition was not captured at backup time (capture status failed - for example Coolify Docker-Compose resource deployments keep the source in Coolify's database) is recorded unverifiable with the capture reason, like an excluded persistent path.

Each service in the run is assigned exactly one failure class from the applicable track (or no class if the run passes). The class is derived at the seam that failed, stored per service as `verification_run_apps.failure_class`, and summarized on the run. The `verification` class is reserved because the standalone scratch container runs with `--network none` and there is no data-assertion step, so 'app responds but data is invalid' is not detectable yet.

## 2. Recovery Score components

| Component | Weight | Pass condition | Applies to |
|---|---|---|---|
| Backup completed | 20 | Latest completed restic backup (scheduled or manual) succeeded | all |
| DB dump integrity | 20 | `pg_dump`/`mysqldump` ran and the dump directory is present in the restic snapshot | hosts with a detected DB |
| Persistent volumes backed up | 20 | All `PERSISTENT` paths with `policy = required` present in snapshot (`PERSISTENT` is `REQUIRED` at any tier — see `backup-model.md` §1) | all |
| Derived data correctly excluded | 10 | No `DERIVED`-classified bytes present in the snapshot (`REGENERATABLE` bytes are allowed to be present — they default to included, see `backup-model.md` §1) | all |
| Restore-safety procedure verified | 10 | See §3 | Proxmox guests with a DERIVED/REGENERATABLE path escalated to the Disk Layout Advisor |
| Verified restore test passed | 20 | Every subject unit's stack boot and service health checks passed within the test-schedule window | all |

Sums to 100 before the modifiers in §4. When a row doesn't apply — restore-safety (no Proxmox, no escalated cache path) or DB dump integrity (no detected DB) — its weight folds back into "verified restore test passed" (10 and 20 points respectively) so the denominator stays 100 without a separate scoring path.



Implementation: persistable state owned by `app/Models/RecoveryScore.php` and `app/Models/VerificationRun.php`; run-kind/status tracked via `app/Enums/VerificationRunKind.php` / `app/Enums/VerificationRunStatus.php`. The scoring calculator (`app/Services/Verification/RecoveryScoreCalculator.php`) is implemented in Phase 8.

## 3. Restore-safety procedure check (Proxmox-specific)

This exists because the roadmap is explicit that the restore-safety documentation matters more than the migration script itself: an excluded disk is not recreated from an empty state automatically or consistently across VM vs. LXC, and LXC mount points can be wiped on restore. A user should never rediscover this the hard way through your product.

Pass condition, branching on the advisory's `proxmox_guest_type` (mirrored host fact per `architecture.md:201-206`):

```
IF host.proxmox_guest_type == vm:
    no excluded path leaked into the restored tree AND the stack's application
    service health check passed
IF host.proxmox_guest_type == lxc:
    no excluded path leaked into the restored tree AND the mount outcome is
    SURVIVED (mount present) or RECREATED_PER_PROCEDURE (mount absent but the
    stack's application service booted healthy); mount absent + unhealthy = SILENTLY_WIPED
```

This check only runs as part of a verified restore test on a host that has an escalated cache path — it isn't a standing daily check, since it exercises the same expensive scratch-restore machinery as the main verified restore test.

Implementation: `app/Services/Verification/RestoreTestRunner.php` (scratch restore) and `app/Services/Verification/RestoreSafetyChecker.php` (the §3 branch), `app/Models/DiskLayoutAdvisory.php` (its `last_restore_safety_result_id` is the persisted hook §3 reads).

## 4. Modifiers (applied after the weighted sum)

- **Staleness cap:** if the verified restore test hasn't passed within 2× the scheduled test interval (or has never run), cap the total score at 50 regardless of every other component. A green checksum with no boot test should never read as "safe."
- **Unknown-data penalty:** subtract 1 point per 5% of the plan's covered bytes (`total_size_bytes`) still classified UNKNOWN (`unknown_size_bytes` — the numerator is the plan's UNKNOWN bytes, the denominator is the plan's covered bytes), capped at −15. This keeps the classification engine and the Recovery Score honestly coupled — a plan with a large UNKNOWN pile shouldn't score as if everything's accounted for. Because the denominator is what the plan covers rather than total host storage, the penalty is conservative: when the plan covers only a subset of the host it reads the UNKNOWN share against a smaller base, so the score lands on the lower side (a host-storage measurement is deferred post-release).

## 5. Worked examples (sanity check against the two illustrative cards in the roadmap)

```
RECOVERY SCORE            RECOVERY SCORE
     94/100                    41/100
Backup          ✓        Backup          ✓
Database        ✓        Database        ✗
Persistent data ✓        Persistent data ✓
Derived excluded ✓       Restore tested  Never
Last test       ✓        Unknown data    62 GB
RTO  4m32s
```

Left: a host with a detected DB and no Proxmox guest. The restore-safety row does not apply,
so its 10 points fold into "verified restore test passed" (§2). All applicable components
pass: backup 20 + DB 20 + persistent 20 + derived-excluded 10 + verified restore 30 (20 +
the folded 10) = 100. The restore test passed within the window, so no staleness cap. The
only erosion is the unknown-data penalty: ~32% of the plan's covered bytes still UNKNOWN → −6
(1 point per 5%, floored, §4) → exactly 94. (RTO is displayed on the card but does not feed
the score.)

Right: backup 20 + DB 0 + persistent 20 + derived-excluded 10 + restore-safety 0 + verified
restore 0 = 50. The restore test has never passed, so the staleness cap applies:
min(50, 50) = 50. Then the unknown-data penalty: 62 GB UNKNOWN of the plan's ~130 GB covered bytes ≈ 48% →
−9 (floored, §4) → exactly 41. (Whether restore-safety scores 0 here or is N/A and folds
into the already-zero verified restore, the sum is the same 50.)

These weights are a starting point, not a locked spec — refine against real beta data (Phase 14) once "classification accuracy" and "verified-restore pass rate" numbers exist to tune against.

## 6. Cadence

Runs on-demand or weekly on schedule per server; one run covers every subject unit sequentially.
