# Verification Model — Recovery Score

This is the second differentiator. Nothing at this price point does verified restore + a legible score — CloudCasa proves people pay for the concept, at Kubernetes/enterprise pricing, not the Docker/VPS tier.

## 1. Two distinct checks, not one

Keep these separate internally even though they roll into one score — a backup that checksums clean but has never been booted is not the same risk profile as one that's actually been restored and health-checked:

- **Integrity check** — does the backup data survive a checksum/hash pass (cheap, can run often).
- **Verified restore test** — spin up a scratch container from the application image, restore the snapshot into a scratch target, start it, wait for health check, tear down (expensive, runs on a schedule or on-demand):

```
1. Spin up a scratch container from the application's current image (images are not captured in the backup; the snapshot supplies the data)
2. Restore the snapshot (volumes + dump files) into a scratch target and mount the app's volumes
3. Start container, wait for health check
4. Tear down
5. Report: ✓ verified, RTO 4m12s
```

A logical DB dump rides the snapshot as a file; this test does not import it into a running database.

Tear down covers the scratch **data**, not just the container: a verified restore test materialises a second full copy of the snapshot on the host, so leaving it behind would leak a complete backup per run. A passing test deletes its tree; a failing one keeps it briefly (`restore.scratch_failed_retention_days`, default 7) so the failure stays inspectable, and a retention sweep reaps whatever ages out. The scratch container is booted with no network and hard memory/CPU caps — it exists to prove the data boots, never to serve traffic or be able to take the host down with it. Before a single byte is written, the free space on the scratch base dir's filesystem is checked against the snapshot size plus a configured floor, so an impossible restore fails immediately with the numbers instead of dying halfway through a full disk.

The verified restore test selects every application that owns at least one PERSISTENT docker-volume storage item, ordered by that application's largest PERSISTENT item's size descending (null counts as 0), and verifies them one at a time in one run, one scratch container at a time; when no PERSISTENT application exists, it falls back to the first application with an image.

The scratch container is booted with a memory cap taken from `restore.scratch_memory_limit` (default `1g`, env `RESTORE_SCRATCH_MEMORY_LIMIT`), with no per-application override, while the container still has no network and a CPU cap. The scratch container boots with the owning application's runtime environment captured at discovery time, refreshed by each discovery scan AND each backup run (best-effort), and mounts each of the owning application's storage items that have a non-null `host_path` present in the restored tree, mapping the host-side path to its container-side `mount_path`.

Each application's outcome (health, RTO, error) is recorded and the run passes only when every application passes; the run's RTO is the maximum per-application RTO. A test passes on healthy, on a timeout with a running container that has no healthcheck, or on exit 0 without a healthcheck; it fails on a healthcheck that never reaches healthy within the window, unhealthy, nonzero exit, or launch failure. Each failing application's reason is on its child row and the run's `results.error` names the failed applications, and Verification History shows it on the failed run.

### Failure classes

Each application's verified restore test outcome is classified into one of seven failure classes when the failing stage is known; if the failing stage is unknown, no class is assigned, and the outcome is recorded without a class. The class is derived at the seam that failed, stored per application as `verification_run_apps.failure_class`, and summarized on the run as `results.failure` with class, label, hint, retryable, and application name.

| Class | Label | Stage that emits it | Retryable | Remediation hint |
|---|---|---|---|---|
| `connect` | Infrastructure error | SSH connection / snapshot path resolution | ✅ | Check the SSH connection, credentials, and network reachability to the target host, then retry. |
| `restore` | Restore failure | Restic restore operation | ❌ | Inspect the restic restore logs and repository integrity, then retry the restore. |
| `image_prepare` | Image preparation error | `docker image inspect`, then bounded `docker pull` governed by `restore.image_pull_timeout_seconds` (default 600), then `docker run --pull=never` | ✅ | Verify the container image name and registry credentials, then retry. |
| `container_create` | Docker execution error | `docker run -d` launch (create + start in one call), launch timeout bounded by `restore.container_launch_timeout_seconds` (default 120) | ✅ | Inspect Docker daemon health and available resources, then retry. |
| `container_start` | Container startup failure | Container exiting non-zero after launch (no healthcheck or before reaching healthy). No `docker container start` command. | ❌ | Review the container logs and startup command, then fix and retry. |
| `readiness` | Readiness failure | Health check never reaches healthy within the window, or container exits before healthcheck passes (readiness_exit) | ❌ | Check the image HEALTHCHECK command and the application startup timing, then retry. |
| `verification` | Restore verification failure | Scratch container runs with `--network none`; no data-assertion step is performed yet | ❌ | Review the verification steps and retry the restore test. |
| `compose_stage` | Compose staging error | Verification compose rendering and staging | ✅ | Inspect the captured compose files and the scratch staging path, then retry. |
| `compose_up` | Stack startup failure | `docker compose up -d` launch | ✅ | Inspect the stack launch logs and Docker daemon health, then retry. |
| `db_boot` | Database startup failure | Database service start and readiness | ❌ | Inspect the database service logs and the restored data volume, then retry. |
| `stack_readiness` | Stack readiness failure | A stack service healthcheck | ❌ | Review the unhealthy service logs and its healthcheck, then retry. |
| `service_exited` | Service exited | A stack service exiting non-zero | ❌ | Review the exited service logs and its startup command, then fix and retry. |

The `verification` class is reserved because the scratch container runs with `--network none` and there is no data-assertion step, so 'app responds but data is invalid' is not detectable yet.

## 2. Recovery Score components

| Component | Weight | Pass condition | Applies to |
|---|---|---|---|
| Backup completed | 20 | Latest completed restic backup (scheduled or manual) succeeded | all |
| DB dump integrity | 20 | `pg_dump`/`mysqldump` ran and the dump directory is present in the restic snapshot | hosts with a detected DB |
| Persistent volumes backed up | 20 | All `PERSISTENT` paths with `policy = required` present in snapshot (`PERSISTENT` is `REQUIRED` at any tier — see `backup-model.md` §1) | all |
| Derived data correctly excluded | 10 | No `DERIVED`-classified bytes present in the snapshot (`REGENERATABLE` bytes are allowed to be present — they default to included, see `backup-model.md` §1) | all |
| Restore-safety procedure verified | 10 | See §3 | Proxmox guests with a DERIVED/REGENERATABLE path escalated to the Disk Layout Advisor |
| Verified restore test passed | 20 | Every subject application's scratch-container boot + health check passed within the test-schedule window | all |

Sums to 100 before the modifiers in §4. When a row doesn't apply — restore-safety (no Proxmox, no escalated cache path) or DB dump integrity (no detected DB) — its weight folds back into "verified restore test passed" (10 and 20 points respectively) so the denominator stays 100 without a separate scoring path.



Implementation: persistable state owned by `app/Models/RecoveryScore.php` and `app/Models/VerificationRun.php`; run-kind/status tracked via `app/Enums/VerificationRunKind.php` / `app/Enums/VerificationRunStatus.php`. The scoring calculator (`app/Services/Verification/RecoveryScoreCalculator.php`) is implemented in Phase 8.

## 3. Restore-safety procedure check (Proxmox-specific)

This exists because the roadmap is explicit that the restore-safety documentation matters more than the migration script itself: an excluded disk is not recreated from an empty state automatically or consistently across VM vs. LXC, and LXC mount points can be wiped on restore. A user should never rediscover this the hard way through your product.

Pass condition, branching on `host.proxmox_guest_type` (from `architecture.md`):

```
IF host.proxmox_guest_type == vm:
    no excluded path leaked into the restored tree AND the scratch container's
    health check passed
IF host.proxmox_guest_type == lxc:
    no excluded path leaked into the restored tree AND the mount outcome is
    SURVIVED (mount present) or RECREATED_PER_PROCEDURE (mount absent but the
    container booted healthy); mount absent + unhealthy = SILENTLY_WIPED
```

This check only runs as part of a verified restore test on a host that has an escalated cache path — it isn't a standing daily check, since it exercises the same expensive scratch-restore machinery as the main verified restore test.

Implementation: `app/Services/Verification/RestoreTestRunner.php` (scratch restore) and `app/Services/Verification/RestoreSafetyChecker.php` (the §3 branch), `app/Models/DiskLayoutAdvisory.php` (its `last_restore_safety_result_id` is the persisted hook §3 reads).

## 4. Modifiers (applied after the weighted sum)

- **Staleness cap:** if the verified restore test hasn't passed within 2× the scheduled test interval (or has never run), cap the total score at 50 regardless of every other component. A green checksum with no boot test should never read as "safe."
- **Unknown-data penalty:** subtract 1 point per 5% of total host storage still classified UNKNOWN, capped at −15. This keeps the classification engine and the Recovery Score honestly coupled — a host with a large UNKNOWN pile shouldn't score as if everything's accounted for.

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
only erosion is the unknown-data penalty: ~32% of the host's storage still UNKNOWN → −6
(1 point per 5%, floored, §4) → exactly 94. (RTO is displayed on the card but does not feed
the score.)

Right: backup 20 + DB 0 + persistent 20 + derived-excluded 10 + restore-safety 0 + verified
restore 0 = 50. The restore test has never passed, so the staleness cap applies:
min(50, 50) = 50. Then the unknown-data penalty: 62 GB UNKNOWN on a ~130 GB host ≈ 48% →
−9 (floored, §4) → exactly 41. (Whether restore-safety scores 0 here or is N/A and folds
into the already-zero verified restore, the sum is the same 50.)

These weights are a starting point, not a locked spec — refine against real beta data (Phase 14) once "classification accuracy" and "verified-restore pass rate" numbers exist to tune against.

## 6. Cadence

Runs on-demand or weekly on schedule per server; one run covers every subject application sequentially.
