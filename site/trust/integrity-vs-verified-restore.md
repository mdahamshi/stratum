# Integrity vs verified restore

A backup that checksums clean is not the same thing as a backup that actually boots. Storvanta keeps these two checks separate internally even though they roll into one score — a green checksum with no boot test should never read as "safe."

## Integrity check

- **What it proves:** the backup data survives a checksum/hash pass. Cheap, can run often.
- **What it doesn't prove:** that the restored stack actually starts or serves traffic.

## Verified restore test

- **What it proves:** the unit's persistent volumes plus captured compose files and `.env` restore into a fully isolated scratch environment, and every service with a healthcheck reaches `healthy` with no non-zero exits.
- **Unit definition:** one compose project when it contains at least one application with `PERSISTENT` data; otherwise one standalone application (no compose project). Compose projects are grouped by `(compose_project, compose_working_dir)` via the shared `com.docker.compose.project` label.
- **Isolation:** unique project slug `stratum-verify-<server id>-<run id>-<project slug>`; no `container_name` overrides; no published ports; internal-only network; scratch named volumes with a run-specific prefix (auto-cleaned on teardown); per-service memory/CPU caps.
- **Database strategy:** restore the DB from its persistent volume snapshot first and boot it on an engine readiness probe (`pg_isready` / `mysqladmin ping`) inside `StackDatabaseBooter`; fall back to captured SQL dumps when the volume is absent or excluded.
- **Pass condition:** every service with a healthcheck is healthy and no service exits non-zero; at least one application service must be healthy/running.

## How they roll into the score

- **Backup completed** (20) — latest completed restic backup succeeded (`app/Services/Verification/RecoveryScoreCalculator.php:60-63`).
- **Verified restore test passed** (20) — every subject unit's stack boot and service health checks passed within the test-schedule window (`docs/verification-model.md` §2; `RecoveryScoreCalculator.php:223-247`).

## See also

- [`docs/verification-model.md`](https://github.com/mdahamshi/stratum/blob/main/docs/verification-model.md) §1, §2.
- [The Recovery Score](./recovery-score.md) · [The staleness cap](./staleness-cap.md)
