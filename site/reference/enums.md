# Enums

Storvanta has **32 backed string enums** in `app/Enums/`, one file per enum, each declaring every case exactly as listed below (read from source at the time of writing). Enums are the source of truth for state sets; migration-level CHECK constraints read these cases via `app/Support/Database/EnumCheckConstraints.php` (`docs/reference/models-and-relations.md` §5.3).

## Enum index (32)

| Enum | Cases (exact) | Used by |
|---|---|---|
| `AlertType` | VOLUME_GROWTH, DISK_USAGE, REQUIRED_MOUNT_GONE, BACKUP_FAILED, RESTORE_FAILED, VERIFICATION_FAILED, RESTORE_COMPLETED | `alerts.alert_type` |
| `AuditAction` | SERVER_CREATE, SERVER_UPDATE, SERVER_DELETE, SSH_KEY_GENERATE, SSH_KEY_REVOKE, DESTINATION_CREATE, DESTINATION_UPDATE, DESTINATION_DELETE, PLAN_FINALIZE, BACKUP_RUN, RESTORE_CREATE, RESTORE_RUN, MIGRATION_RUN, VERIFICATION_RUN_NOW, VERIFICATION_RUN, ADVISORY_CONFIRM_RUN, ADVISORY_REGENERATE, REPORT_GENERATED, REPORT_DELETED, REPORT_EXPORTED, RECOVERY_KIT_DOWNLOAD, APPLICATION_RENAME, APPLICATION_DISMISS, STACK_RENAME, BACKUP_EXCLUSION_EXCLUDE, BACKUP_EXCLUSION_INCLUDE, REPOSITORY_PURGE, REPOSITORY_DELETE, REPOSITORY_PASSWORD_REVEAL, REPOSITORY_RETENTION_UPDATE, AUTH_LOGIN, AUTH_LOGOUT, AUTH_LOGIN_FAILED, AUTH_LOCKOUT | `audit_logs.action` |
| `AuditResult` | SUCCESS, FAILURE | `audit_logs.result` |
| `BackupDriver` | S3, B2, R2, WASABI, MINIO, HETZNER, RUSTFS | `backup_destinations.driver`, `backup_repositories.driver` |
| `BackupPhase` | DUMPING_DATABASES, STAGING_COMPOSE, BACKING_UP, FINALIZING | `backups.phase` (CHECK) |
| `BackupStatus` | QUEUED, RUNNING, COMPLETED, FAILED, CANCELED | `backups.status` (CHECK) |
| `BackupTrigger` | SCHEDULED, MANUAL, MIGRATION | `backups.trigger` (CHECK) |
| `CompletedAtStamp` | OriginalStart, Now | completed_at stamp choice on backfill |
| `DataNature` | PERSISTENT, REGENERATABLE, DERIVED, NOT_BACKABLE, UNRESOLVED | `classifications.data_nature`, `user_classification_corrections.data_nature` (CHECK) |
| `DeploymentPhase` | VOLUMES, DUMPS, IMAGES, START | `deployments.phase` (CHECK) |
| `DeploymentStatus` | PENDING, RUNNING, SUCCEEDED, FAILED, SKIPPED | `deployments.status` (CHECK) |
| `DestinationCheckStatus` | INITIALIZED, UNINITIALIZED, FAILED | `BackupRepository::recordCheck()` (`app/Models/BackupRepository.php:125`) |
| `DestinationProbePhase` | SSH, DOCKER, RESTIC, INTERPRET | destination probe failure phase (`app/Services/Backup/DestinationConnectionTester.php:163`) |
| `DiskLayoutAdvisoryStatus` | DETECTED, SCRIPT_GENERATED, USER_CONFIRMED_RUN, RESTORE_VERIFIED, STALE | `disk_layout_advisories.status` (CHECK) |
| `LxcMountOutcome` | SURVIVED, RECREATED_PER_PROCEDURE, SILENTLY_WIPED | LXC restore-safety verdict |
| `MountType` | BIND, VOLUME, TMPFS | `storage_items.mount_type`, `user_classification_corrections.mount_type` |
| `Policy` | REQUIRED, EXCLUDE, REVIEW, ASK, SKIP | `backup_plan_items.policy` (CHECK) — no INCLUDE case |
| `ProxmoxGuestType` | VM, LXC | `host_facts.proxmox_guest_type`, `disk_layout_advisories.proxmox_guest_type` |
| `RestoreSafetyResult` | PASS, FAIL, NEUTRAL | restore-safety verdict |
| `RestoreStatus` | QUEUED, RUNNING, COMPLETED, FAILED, CANCELED | `restores.status` (CHECK) |
| `RestoreTestFailureClass` | Connect, Restore, ImagePrepare, ContainerCreate, ContainerStart, Readiness, Verification, ComposeStage, ComposeUp, DbBoot, StackReadiness, OfflineBoot, ServiceExited | `verification_run_apps.failure_class`, `verification_run_stacks.failure_class` |
| `RestoreTestSubjectKind` | Stack, Application | verification subject typing |
| `RestoreTreeKind` | SCRATCH_TEST, RESTORE_TARGET | host tree kind under `restore.base_dir` |
| `RunState` | IN_FLIGHT, SUCCEEDED, FAILED, CANCELED, SKIPPED | activity-feed display state (`app/Services/Activity/RunFeed.php:70`) |
| `RunType` | BACKUP, RESTORE, VERIFICATION, DEPLOYMENT | activity-feed run type |
| `ServerConnectionStatus` | PENDING, CONNECTING, DISCOVERING, CONNECTED, FAILED, HOST_KEY_MISMATCH | `servers.connection_status` (CHECK) |
| `SizeUnresolvedReason` | DOCKER_INTERNAL_PATH, DU_NO_DATA, DU_TIMED_OUT, DF_TIMED_OUT, VOLUME_MISSING_FROM_DF, VOLUME_NAME_NULL, TMPFS | `storage_items.size_unresolved_reason` |
| `StackPlanIssueKind` | UndeclaredVolume, ExternalVolume, MissingDump, CredentialDerivation, AmbiguousExcludedSource | stack-plan issue taxonomy |
| `Tier` | EXPLICIT, CONFIDENT, LIKELY, UNKNOWN | `classifications.tier`, `user_classification_corrections.original_tier` (CHECK) |
| `VerificationRunApplicationStatus` | PENDING, PASSED, FAILED, UNVERIFIABLE | `verification_run_apps.status`, `verification_run_stacks.status` |
| `VerificationRunKind` | INTEGRITY, RESTORE_TEST, RESTORE_SAFETY | `verification_runs.kind` |
| `VerificationRunStatus` | QUEUED, RUNNING, PASSED, FAILED, CANCELED | `verification_runs.status` (CHECK) |

Source: `app/Enums/*.php` (32 files, read at the time of writing); case/usage cross-check against `docs/reference/models-and-relations.md` §5.1.

## data_nature and tier are separate enums

`DataNature` (`app/Enums/DataNature.php:7-11`: PERSISTENT / REGENERATABLE / DERIVED / NOT_BACKABLE / UNRESOLVED) answers *what* the data is. `Tier` (`app/Enums/Tier.php:7-10`: EXPLICIT / CONFIDENT / LIKELY / UNKNOWN) answers *how sure* the engine is. They are stored as separate columns and never merged — there is no shortcut enum collapsing the two (`docs/classification-model.md` §0; architecture rule 4).

Key separation points:

- `DataNature::UNRESOLVED` ≠ `Tier::UNKNOWN`. UNRESOLVED means "we don't know what this is" (→ ASK). UNKNOWN means "no rule matched with enough confidence" (→ always ask, never auto-exclude).
- `NOT_BACKABLE` is a fifth `data_nature` case (device nodes, sockets, pipes, single-file bind mounts) — it is not `UNRESOLVED`, and the early EXCLUDE step for it lives at `app/Services/BackupPolicyResolver.php:86-89`.
- `Policy` is a pure function of `(data_nature, tier)` at plan-build time (`app/Services/BackupPolicyResolver.php:42`), not a persisted entity — there is no `BackupRecommendation` model.
- A confidence number never changes behavior; only an actual rule match promotes a tier (`docs/classification-model.md` §1).

## Check constraints

CHECK-constrained columns (migrations `2026_09_30_000001` and later refreshes): `classifications.data_nature`/`tier`, `backup_plan_items.policy`, `user_classification_corrections.data_nature`/`original_tier`, `backups.status`/`trigger`/`phase`, `restores.status`, `verification_runs.status`, `disk_layout_advisories.status`, `servers.connection_status`, `deployments.status`/`phase` (`docs/reference/models-and-relations.md` §5.3).

`RecoveryScore` is a model (`app/Models/RecoveryScore.php`), not an enum — there is no `app/Enums/RecoveryScore.php`.

## See also

- [`docs/classification-model.md`](https://github.com/mdahamshi/stratum/blob/main/docs/classification-model.md) §0 — two separate questions (data_nature vs tier), tier meanings, resolution order.
- [`docs/reference/models-and-relations.md`](https://github.com/mdahamshi/stratum/blob/main/docs/reference/models-and-relations.md) §5 — full enum index and CHECK-constrained columns.
- [`site/reference/config-and-env.md`](./config-and-env.md) — config keys and env vars.
- [`site/reference/audit-log.md`](./audit-log.md) — `AuditAction` / `AuditResult` usage in the audit log.
