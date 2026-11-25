# The Recovery Score

The Recovery Score is the product's core trust mechanism: one number (0–100) summarizing whether a server's backups are actually recoverable.

## Components and weights

| Component | Weight | Pass condition | Applies to |
|---|---|---|---|
| Backup completed | 20 | Latest completed restic backup (scheduled or manual) succeeded | all |
| DB dump integrity | 20 | `pg_dump`/`mysqldump` ran and the dump directory is present in the restic snapshot | hosts with a detected DB |
| Persistent volumes backed up | 20 | All `PERSISTENT` paths with `policy = required` present in snapshot | all |
| Derived data correctly excluded | 10 | No `DERIVED`-classified bytes present in the snapshot (`REGENERATABLE` allowed) | all |
| Restore-safety procedure verified | 10 | See [Restore-safety](./restore-safety.md) | Proxmox guests with an escalated cache path |
| Verified restore test passed | 20 | Every subject unit's stack boot and service health checks passed within the test-schedule window | all |

Sums to 100 before the modifiers in [The staleness cap](./staleness-cap.md) and [The unknown-data penalty](./unknown-data-penalty.md). Source: `docs/verification-model.md` §2; weights in code `app/Services/Verification/RecoveryScoreCalculator.php` (20 at `backupCompletedScore` line 62, 20 at `dbDumpIntegrityScore` return line 94, 20 at `persistentVolumesScore`, 10 at `derivedExcludedScore`, 10 at `restoreSafetyScore`, 20+folded at `verifiedRestoreScore`).

## Weight fold-back

When a row doesn't apply — restore-safety (no Proxmox, no escalated cache path) or DB dump integrity (no detected DB) — its weight folds into "verified restore test passed" (10 and 20 points respectively) so the denominator stays 100. Implemented in `calculateFoldedWeight` (`RecoveryScoreCalculator.php:515-532`).

## Modifiers (applied after the weighted sum)

- **Staleness cap** — if the verified restore test hasn't passed within 2× the scheduled interval (or never run), cap total at 50. See [The staleness cap](./staleness-cap.md).
- **Unknown-data penalty** — subtract 1 per 5% of the plan's covered bytes still `UNKNOWN`, capped at −15. See [The unknown-data penalty](./unknown-data-penalty.md).

A run's details also list configuration files that were not staged — unmatched absolute `env_file` entries the verification helper container ran without (`app/Services/Deploy/DeployComposeRewriter.php:608-632`).

## Cadence

Runs on-demand or weekly on schedule per server; one run covers every subject unit sequentially (`docs/verification-model.md` §6).

## See also

- [`docs/verification-model.md`](https://github.com/mdahamshi/stratum/blob/main/docs/verification-model.md) §2.
- [Integrity vs verified restore](./integrity-vs-verified-restore.md)
