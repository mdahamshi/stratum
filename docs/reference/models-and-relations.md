# Models & Relations Reference

Developer-facing reference for Stratum's model layer. Describes what exists in code: **28 Eloquent models in `app/Models/` + 1 concern trait = 29 entries**, all 32 enums, every migration-level foreign key, every CHECK-constrained column, lifecycle state machines, and open spec drift.

Enum cases and FK behavior were read from source on 2026-11-17, not from the frozen model list or phase notes.

## 1. Introduction & Boundaries

### Three boundaries

| Boundary | Owns the question | Never answers |
|---|---|---|
| Classification | *what* the data is (`DataNature`) and *how sure* (`Tier`) | include/exclude policy |
| Backup planning | consume `(data_nature, tier)` → `Policy`, frozen plan snapshot | re-classification |
| Recovery | run restores and compute a Recovery Score from the frozen plan | mutate a plan or a classification |

**No layer answers another layer's question.** A confidence number is display detail inside a tier; only a rule match promotes a tier (`app/Enums/Tier.php`, `docs/classification-model.md` §0). Policy is a pure function computed at plan-build (`app/Services/BackupPolicyResolver.php:42`), and the plan builder writes a *new* row rather than mutating an existing one (`app/Services/BackupPlanBuilder.php:44-60`).

### Scope boundaries

1. This is a read-only reference — no app code, migrations, tests, factories, frozen spec docs, ADRs or build-order files are changed by it.
2. Where code and spec still disagree, the disagreement is recorded in §8 ("Spec drift:") with a file:line; no side is silently chosen.
3. Deliverables are this file and `.foreman-report.md`; nothing is committed.

### Models outside the frozen architecture list

`docs/architecture.md:170-175` freezes **17** models (User, UserSshKey, Server, HostFact, Application, StorageItem, Classification, BackupPlan, BackupPlanItem, BackupDestination, BackupRepository, Backup, Restore, VerificationRun, RecoveryScore, DiskLayoutAdvisory, AuditLog). The other **11** of the 28 models in `app/Models/` are:

| Model | Table | Provenance |
|---|---|---|
| Alert | `alerts` | `database/migrations/2026_09_14_000001_create_alerts_table.php:13` |
| ApplicationIdentityProposal | `application_identity_proposals` | `database/migrations/2026_11_05_000006_create_application_identity_proposals_table.php:16` |
| ComposeStack | `compose_stacks` | born as `backup_exclusions` in `database/migrations/2026_11_06_000003_create_backup_exclusions_table.php:13`, renamed by `2026_11_06_000005_rename_backup_exclusions_to_compose_stacks.php` |
| DailyMetricSnapshot | `daily_metric_snapshots` | `database/migrations/2026_09_17_000001_create_daily_metric_snapshots_table.php:13` |
| Deployment | `deployments` | ADR 0005 (`docs/adr/0005-one-click-migration-deploy.md`); `database/migrations/2026_10_26_000001_create_deployments_table.php:14` |
| DiskUsageSnapshot | `disk_usage_snapshots` | `database/migrations/2026_09_14_000001_create_storage_measurement_snapshots_tables.php:20` |
| Report | `reports` | `docs/plans/shareable-reports.md`; `database/migrations/2026_10_20_000000_create_reports_table.php:13` |
| StorageItemSizeSnapshot | `storage_item_size_snapshots` | `database/migrations/2026_09_14_000001_create_storage_measurement_snapshots_tables.php:13` |
| UserClassificationCorrection | `user_classification_corrections` | `docs/classification-model.md` §3.1; `database/migrations/2026_09_01_000015_create_user_classification_corrections_table.php:13` |
| VerificationRunApplication | `verification_run_apps` | ADR 0007 (`docs/adr/0007-stack-level-verified-restore.md`); `database/migrations/2026_11_05_000002_create_verification_run_apps_table.php:13` |
| VerificationRunStack | `verification_run_stacks` | ADR 0007; `database/migrations/2026_11_08_000001_create_verification_run_stacks_table.php:13` |

`ClassificationResolution` is a **service class**, not an entity (`app/Services/Classification/ClassificationResolution.php:22`) — it is not modeled here. The similarly named `UserClassificationCorrection::sourceClassificationResolution()` (`app/Models/UserClassificationCorrection.php:52`) is a `BelongsTo` to a `Classification` row, not to that service. There is no `BackupRecommendation` model: policy is derived from `(data_nature, tier)` at plan-build (`docs/backup-model.md` §1).

## 2. Entity-Relationship Diagrams

Diagram syntax was validated with an actual `mmdc` binary; see §9. Relationship labels are quoted throughout to keep the blocks phone-readable and grammar-safe.

### 2.1 Overview (cluster links)

```mermaid
flowchart TD
    subgraph CORE["Core / discovery"]
        direction TB
        U["User"]
        S["Server"]
        SI["StorageItem"]
        CF["Classification"]
    end
    subgraph BK["Backup / repositories"]
        direction TB
        BP["BackupPlan"]
        BB["Backup"]
        BR["BackupRepository"]
    end
    subgraph RV["Restore / verification"]
        direction TB
        RS["Restore"]
        VR["VerificationRun"]
        SC["RecoveryScore"]
        DL["DiskLayoutAdvisory"]
    end
    subgraph DEP["Deploy / migration"]
        direction TB
        DP["Deployment"]
    end
    U -->|"owns"| S
    S -->|"discovers"| SI
    SI -->|"classifies into"| CF
    CF -->|"policy input"| BP
    BP -->|"runs as"| BB
    BR -->|"stores"| BB
    BB -->|"source of"| RS
    RS -->|"verified by"| VR
    VR -->|"scores"| SC
    RS -->|"deploys"| DP
    RS -->|"safety input"| DL
```

### 2.2 Core / discovery

```mermaid
erDiagram
    USER ||--o{ SERVER : "user_id cascade"
    USER ||--o{ USER_SSH_KEY : "cascade"
    USER ||--o{ BACKUP_DESTINATION : "cascade"
    USER ||--o{ USER_CLASSIFICATION_CORRECTION : "cascade"
    USER |o--o{ AUDIT_LOG : "nullable nullOnDelete"
    SERVER ||--o{ HOST_FACT : "cascade"
    SERVER ||--o{ APPLICATION : "cascade"
    SERVER ||--o{ STORAGE_ITEM : "cascade"
    SERVER ||--o{ DISK_USAGE_SNAPSHOT : "cascade"
    SERVER ||--o{ DAILY_METRIC_SNAPSHOT : "cascade"
    SERVER ||--o{ ALERT : "server_id cascade"
    SERVER ||--o{ REPORT : "cascade"
    SERVER }o--o| USER_SSH_KEY : "ssh_key_id nullOnDelete"
    SERVER }o--o| BACKUP_DESTINATION : "preferred_backup_destination_id nullOnDelete"
    APPLICATION ||--o{ STORAGE_ITEM : "application_id nullOnDelete"
    STORAGE_ITEM ||--o{ STORAGE_ITEM_SIZE_SNAPSHOT : "cascade"
    STORAGE_ITEM ||--o{ ALERT : "storage_item_id RESTRICT"
```

### 2.3 Classification

```mermaid
erDiagram
    STORAGE_ITEM ||--o{ CLASSIFICATION : "cascade"
    CLASSIFICATION |o--o{ USER_CLASSIFICATION_CORRECTION : "source_classification_resolution_id nullOnDelete"
    USER ||--o{ USER_CLASSIFICATION_CORRECTION : "user_id cascade"
```

### 2.4 Backup / repositories

```mermaid
erDiagram
    USER ||--o{ BACKUP_DESTINATION : "user_id cascade"
    BACKUP_DESTINATION ||--o{ BACKUP_REPOSITORY : "backup_destination_id cascade"
    SERVER ||--o{ BACKUP_REPOSITORY : "server_id cascade"
    BACKUP_REPOSITORY ||--o{ BACKUP : "repository_id cascade"
    SERVER ||--o{ BACKUP_PLAN : "cascade"
    BACKUP_PLAN }o--o| BACKUP_PLAN : "previous_plan_id nullOnDelete"
    BACKUP_PLAN ||--o{ BACKUP_PLAN_ITEM : "plan_id cascade"
    STORAGE_ITEM ||--o{ BACKUP_PLAN_ITEM : "storage_item_id cascade"
    CLASSIFICATION |o--o{ BACKUP_PLAN_ITEM : "classification_id nullOnDelete"
    BACKUP_PLAN |o--o{ BACKUP : "plan_id nullOnDelete"
    SERVER ||--o{ BACKUP : "server_id cascade"
    USER |o--o{ BACKUP : "triggered_by nullOnDelete"
```

### 2.5 Restore / verification

```mermaid
erDiagram
    BACKUP ||--o{ RESTORE : "backup_id RESTRICT"
    SERVER ||--o{ RESTORE : "server_id cascade"
    SERVER |o--o{ RESTORE : "target_server_id nullOnDelete"
    RESTORE ||--o{ DEPLOYMENT : "restore_id cascade"
    SERVER ||--o{ VERIFICATION_RUN : "cascade"
    VERIFICATION_RUN ||--o{ RECOVERY_SCORE : "verification_run_id nullOnDelete"
    SERVER ||--o{ RECOVERY_SCORE : "cascade"
    VERIFICATION_RUN ||--o{ VERIFICATION_RUN_APPLICATION : "verification_run_id cascade"
    VERIFICATION_RUN ||--o{ VERIFICATION_RUN_STACK : "cascade"
    VERIFICATION_RUN_STACK ||--o{ VERIFICATION_RUN_APPLICATION : "verification_run_stack_id nullOnDelete"
    APPLICATION |o--o{ VERIFICATION_RUN_APPLICATION : "application_id nullOnDelete"
    STORAGE_ITEM ||--o{ DISK_LAYOUT_ADVISORY : "cascade"
    VERIFICATION_RUN |o--o{ DISK_LAYOUT_ADVISORY : "last_restore_safety_result_id nullOnDelete"
```

### 2.6 Deploy / migration

```mermaid
erDiagram
    RESTORE ||--o{ DEPLOYMENT : "restore_id cascade"
    SERVER ||--o{ COMPOSE_STACK : "server_id cascade"
    SERVER ||--o{ APPLICATION_IDENTITY_PROPOSAL : "server_id cascade"
    APPLICATION |o--o{ APPLICATION_IDENTITY_PROPOSAL : "application_id no onDelete rule"
```

### 2.7 Cross-cutting (audit)

```mermaid
erDiagram
    USER |o--o{ AUDIT_LOG : "user_id nullOnDelete"
    SERVER ||--o{ REPORT : "server_id cascade"
```

## 3. Foreign Key Behavior

`onDelete` is the final state after create + harden + contract migrations. `restrictOnDelete()` (RESTRICT) blocks the parent delete; `nullOnDelete()` (SET NULL) nulls a nullable child column; `cascadeOnDelete()` (CASCADE) removes the child.

### 3.1 FK table (every migration-level FK)

| Child table | Column | Parent | ON DELETE | Declaring migration |
|---|---|---|---|---|
| servers | user_id | users | CASCADE | `2026_09_01_000017:12` |
| servers | ssh_key_id | user_ssh_keys | SET NULL | `2026_09_06_151139:15` |
| servers | preferred_backup_destination_id | backup_destinations | SET NULL | `2026_09_11_123159:15` |
| user_ssh_keys | user_id | users | CASCADE | `2026_09_06_151137:16` |
| host_facts | server_id | servers | CASCADE | `2026_09_01_000002:13` |
| applications | server_id | servers | CASCADE | `2026_09_01_000003:13` |
| storage_items | server_id | servers | CASCADE | `2026_09_01_000004:13` |
| storage_items | application_id | applications | SET NULL | `2026_09_01_000019:13` |
| classifications | storage_item_id | storage_items | CASCADE | `2026_09_01_000006:13` |
| backup_plans | server_id | servers | CASCADE | `2026_09_01_000007:13` |
| backup_plans | previous_plan_id | backup_plans | SET NULL | `2026_09_01_000007:24` (self-ref) |
| backup_plan_items | plan_id | backup_plans | CASCADE | `2026_09_01_000008:13` |
| backup_plan_items | storage_item_id | storage_items | CASCADE | `2026_09_01_000008:14` |
| backup_plan_items | classification_id | classifications | SET NULL | `2026_09_01_000008:15` |
| backups | server_id | servers | CASCADE | `2026_09_01_000010:13` |
| backups | plan_id | backup_plans | SET NULL | `2026_09_01_000010:14` |
| backups | repository_id | backup_repositories | CASCADE | `2026_11_01_000001:29`, made non-null `2026_11_01_000009:27` |
| backups | triggered_by | users | SET NULL | `2026_10_24_120000:15` |
| restores | server_id | servers | CASCADE | `2026_09_01_000012:13` |
| restores | backup_id | backups | **RESTRICT** | originally CASCADE `2026_09_01_000012:14`; flipped `2026_09_30_000001_harden_domain_schema.php:55` |
| restores | target_server_id | servers | SET NULL | `2026_09_14_000002:12` |
| verification_runs | server_id | servers | CASCADE | `2026_09_01_000011:13` |
| recovery_scores | server_id | servers | CASCADE | `2026_09_01_000013:13` |
| recovery_scores | verification_run_id | verification_runs | SET NULL | `2026_09_01_000013:14` |
| disk_layout_advisories | storage_item_id | storage_items | CASCADE | `2026_09_01_000014:13` |
| disk_layout_advisories | last_restore_safety_result_id | verification_runs | SET NULL | `2026_09_01_000014:20` |
| user_classification_corrections | user_id | users | CASCADE | `2026_09_01_000015:13` |
| user_classification_corrections | source_classification_resolution_id | classifications | SET NULL | `2026_09_01_000015:16` |
| backup_destinations | user_id | users | CASCADE | `2026_09_10_222836:31` |
| backup_repositories | backup_destination_id | backup_destinations | CASCADE | `2026_11_01_000001:13` |
| backup_repositories | server_id | servers | CASCADE | `2026_11_01_000001:14` |
| alerts | server_id | servers | CASCADE | `2026_09_14_000001_create_alerts_table.php:13` |
| alerts | storage_item_id | storage_items | **RESTRICT** | originally CASCADE `2026_09_14_000001_create_alerts_table.php:15`; flipped `2026_09_30_000001_harden_domain_schema.php:56` |
| disk_usage_snapshots | server_id | servers | CASCADE | `2026_09_14_000001_create_storage_measurement_snapshots_tables.php:20` |
| storage_item_size_snapshots | storage_item_id | storage_items | CASCADE | `2026_09_14_000001_create_storage_measurement_snapshots_tables.php:13` |
| daily_metric_snapshots | server_id | servers | CASCADE | `2026_09_17_000001:13` |
| reports | server_id | servers | CASCADE | `2026_10_20_000000:13` |
| deployments | restore_id | restores | CASCADE | `2026_10_26_000001:14` |
| verification_run_stacks | verification_run_id | verification_runs | CASCADE | `2026_11_08_000001:13` |
| verification_run_apps | verification_run_id | verification_runs | CASCADE | `2026_11_05_000002:13` |
| verification_run_apps | application_id | applications | SET NULL | `2026_11_05_000002:14` |
| verification_run_apps | verification_run_stack_id | verification_run_stacks | SET NULL | `2026_11_08_000001:29` |
| application_identity_proposals | server_id | servers | CASCADE | `2026_11_05_000006:16` |
| application_identity_proposals | application_id | applications | NO ACTION (no `onDelete` rule) | `2026_11_05_000006:17` |
| compose_stacks | server_id | servers | CASCADE | `2026_11_06_000003:13` (created as backup_exclusions; carried through the 2026_11_06_000005 rename) |
| audit_logs | user_id | users | SET NULL | `2026_09_16_020416:13` |
| passkeys (framework) | user_id | users | CASCADE | `2024_01_01_000000_create_passkeys_table.php:16` |

`backups.destination_id → backup_destinations RESTRICT` (`2026_09_01_000010:15`) existed until it was dropped by `2026_11_01_000009_contract_backup_repositories.php:28`. `sessions.user_id` (`0001_01_01_000000_create_users_table.php:32`) is an index only — no FK.

### 3.2 Account-deletion consequence

Deleting a `User` cascades to servers, SSH keys, backup destinations (then repositories/backups), and user corrections; `audit_logs.user_id` is nulled. Server-owned rows cascade with the server. **Per `docs/adr/0002-account-deletion-policy.md`**: restore history is pre-checked (`Restore::whereHas('backup.server', …)->exists()`) and deletion is refused with a validation error so the audit chain is preserved; the RESTRICT constraints on `restores.backup_id` and `alerts.storage_item_id` are the DB backstop. Without restore history the deletion is a cascade purge. `backup_plans.previous_plan_id` is nulled rather than orphaning a plan.

## 4. Per-Model Reference

"Writer" names the canonical persistence site; casts are taken from each model's `casts()` method. Ownership is direct to User or transitive via Server.

| Model | Purpose | Key columns | Relations | Casts / enums | Ownership → policy | Writer |
|---|---|---|---|---|---|---|
| Alert | Host/storage alert | server_id, alert_type, storage_item_id, message, context, dedup_key | server, storageItem | alert_type→AlertType, context→array | User→Server→Alert · AlertPolicy | alert evaluator |
| Application | Discovered containerized app | server_id, slug, name, name_override, container_name, image, image_digest, runtime_env, metadata, compose_project, compose_working_dir, archived_at, backup_excluded_at, compose_service, compose_container_number, identity_key | server, storageItems | metadata/runtime_env/compose_config_files→array, archived_at/backup_excluded_at→datetime | User→Server→Application · ApplicationPolicy | ServerDiscoveryJob |
| ApplicationIdentityProposal | App-identity matching proposal | server_id, application_id, candidate_application_ids, status, resolved_at | server, application | candidate_application_ids→array, resolved_at→datetime | User→Server→Proposal · no policy | app-identity matching |
| AuditLog | Immutable audit trail | user_id, action, resource_type, resource_id, resource_label, ip_address, result, context | user | action→AuditAction, result→AuditResult, context→array, created_at→datetime | User (nullable) · no policy | Fortify / action listeners |
| Backup | One restic backup run | server_id, plan_id, repository_id, status, phase, trigger, triggered_by, snapshot_id, started_at, completed_at, pruned_at, manifest, progress_* | server, plan, repository, triggeredBy, restores | status→BackupStatus, trigger→BackupTrigger, phase→BackupPhase, progress_percent→float, progress_*→integer, manifest→array | User→Server→Backup · BackupPolicy | `Backup::createQueuedRow()` (`app/Models/Backup.php:93`) |
| BackupDestination | Backup account / endpoint | user_id, name, driver, endpoint, bucket, region, access_key, secret_key, path_prefix, keep_daily/weekly/monthly | user, repositories, backups | access_key/secret_key→encrypted, keep_*→integer | User→BackupDestination · BackupDestinationPolicy | destination provisioner |
| BackupPlan | Generated, frozen plan snapshot | server_id, previous_plan_id, name, total/required/excluded/review/unknown_size_bytes, generated_at, finalized_at, blocked_reason, schedule_*, verification_* | server, previousPlan, items, backups, backup | size_*→integer, generated_at/finalized_at→datetime, schedule_enabled/verification_enabled→boolean | User→Server→BackupPlan · BackupPlanPolicy | `BackupPlanBuilder::build()` (`app/Services/BackupPlanBuilder.php:44`) |
| BackupPlanItem | One storage item in a plan | plan_id, storage_item_id, classification_id, policy, included, size_bytes, reason, excludes, deploy_source_path | plan, storageItem, classification | policy→Policy, included→boolean, size_bytes→integer, excludes→array | User→Server→Plan→Item · BackupPlanItemPolicy | `BackupPlanBuilder` (`app/Services/BackupPlanBuilder.php:397`) |
| BackupRepository | Restic repository instance | backup_destination_id, server_id, path, driver, repository_password, keep_* , initialized_at, last_checked_at, purged_at, deleted_at (SoftDeletes) | destination, server, backups | repository_password→encrypted, keep_*→integer, *_at→datetime | User→Server→Repository · BackupRepositoryPolicy | boot hook pins driver/endpoint/bucket/region; `recordCheck()` |
| Classification | Data nature + tier verdict | storage_item_id, data_nature, tier, confidence, reason, excludes | storageItem, userClassificationCorrections | data_nature→DataNature, tier→Tier, confidence→integer, excludes→array | User→Server→StorageItem→Classification · ClassificationPolicy | classification engine |
| ComposeStack | Compose stack exclusion marker | server_id, compose_project, compose_working_dir, name_override, excluded_at | server | excluded_at→datetime | User→Server→ComposeStack · no policy | compose naming flow |
| DailyMetricSnapshot | Daily rollup metrics | server_id, recorded_at, classified_items, unknown_items, unknown/included/excluded_bytes, restores_total/failed, verification_runs_total/failed, avg_rto_seconds, first_backup_seconds | server | recorded_at→datetime, counters→integer | User→Server→Snapshot · no policy | RecordDailyMetricsJob |
| Deployment | Compose deployment after restore | restore_id, project, status, phase, deploy_path, binds_restore_tree, error, log_tail, started_at, completed_at | restore | status→DeploymentStatus, phase→DeploymentPhase, binds_restore_tree→boolean, *_at→datetime | User→Server→Restore→Deployment · no policy | MigrationDeployer |
| DiskLayoutAdvisory | Proxmox disk-layout script and safety record | storage_item_id, proxmox_guest_type, status, script_content, host_script_content, guest_script_content, generated_at, host_confirmed_at, confirmed_run_at, last_restore_safety_result_id | storageItem, lastRestoreSafetyResult | proxmox_guest_type→ProxmoxGuestType, status→DiskLayoutAdvisoryStatus, *_at→datetime | User→Server→StorageItem→Advisory · DiskLayoutAdvisoryPolicy | ServerDiscoveryJob; RestoreTestRunner (`app/Services/Verification/RestoreTestRunner.php:1547`) |
| DiskUsageSnapshot | Filesystem measurement | server_id, filesystem, mount_target, used_bytes, total_bytes, recorded_at | server | used_bytes/total_bytes→integer, recorded_at→datetime | User→Server→Snapshot · no policy | storage measurement job |
| HostFact | Probed host facts | server_id, os, kernel, docker_version, disk_layout, is_proxmox_guest, proxmox_guest_type, proxmox_storage_pools, probed_at | server | disk_layout/proxmox_storage_pools→array, is_proxmox_guest→boolean, proxmox_guest_type→ProxmoxGuestType, probed_at→datetime | User→Server→HostFact · HostFactPolicy | ServerDiscoveryJob |
| RecoveryScore | Recovery Score result | server_id, verification_run_id, backup_completed_score, db_dump_integrity_score, persistent_volumes_score, derived_excluded_score, restore_safety_score, verified_restore_score, unknown_data_penalty, total, staleness_capped, calculated_at | server, verificationRun | scores→integer, staleness_capped→boolean, calculated_at→datetime | User→Server→Score · RecoveryScorePolicy | `RecoveryScoreCalculator` |
| Report | Shareable report | server_id, payload, payload_schema_version, stratum_version | server | payload→array, payload_schema_version→integer, stratum_version→string | User→Server→Report · ReportPolicy | report generator |
| Restore | One restic restore | server_id, backup_id, target_server_id, status, restore_databases, restore_persistent, deploy_after_restore, target_path, include_paths, progress_*, started_at, completed_at | server, backup, targetServer, deployments | status→RestoreStatus, booleans→boolean, progress_percent→float, progress_*→integer, include_paths→array, *_at→datetime | User→Server (source) + User→Server (target) · RestorePolicy | restore dispatch / RestoreRunner |
| Server | Host endpoint | user_id, name, hostname, ssh_port, ssh_user, ssh_key_id, preferred_backup_destination_id, connection_status, last_scan_error, host_key_fingerprint | user, sshKey, preferredBackupDestination, hostFacts, applications, storageItems, backupPlans, backups, verificationRuns, recoveryScores, diskUsageSnapshots, alerts, metricSnapshots, reports | ssh_port→integer, connection_status→ServerConnectionStatus | User→Server · ServerPolicy | ServerDiscoveryJob (`app/Jobs/ServerDiscoveryJob.php:115`) |
| StorageItem | Discovered mount / volume / disk | server_id, application_id, name, mount_path, host_path, docker_volume_name, backup_policy_declaration, mount_type, size_bytes, size_unresolved_reason, is_tmpfs, is_not_backable, plan_skip, is_stale, mount_scope | server, application, classifications, diskLayoutAdvisories, sizeSnapshots | mount_type→MountType, size_unresolved_reason→SizeUnresolvedReason, size_bytes/file_count→integer, is_*/plan_skip→boolean, stale_since→datetime, mount_scope→string | User→Server→StorageItem · StorageItemPolicy | storage discovery |
| StorageItemSizeSnapshot | Per-item size measurement | storage_item_id, size_bytes, recorded_at | storageItem | size_bytes→integer, recorded_at→datetime | User→Server→StorageItem→Snapshot · no policy | storage measurement job |
| User | Account owner | id, name, email | servers, sshKeys, userClassificationCorrections, backupDestinations | email_verified_at→datetime, password→hashed | root · no policy | Fortify registration |
| UserClassificationCorrection | User override of a classification verdict | user_id, path_signature, data_nature, original_tier, source_classification_resolution_id, mount_type | user, sourceClassificationResolution | data_nature→DataNature, original_tier→Tier, mount_type→MountType | User→Correction · UserClassificationCorrectionPolicy | corrections UI |
| UserSshKey | SSH keypair | user_id, label, public_key, private_key, key_fingerprint, is_active | user, servers | private_key→encrypted, is_active→boolean | User→UserSshKey · UserSshKeyPolicy | SshKeyGenerator |
| VerificationRun | One restore/integrity verification | server_id, kind, status, rto_seconds, started_at, completed_at, results | server, recoveryScores, applications, stacks | kind→VerificationRunKind, status→VerificationRunStatus, rto_seconds→integer, *_at→datetime, results→array | User→Server→VerificationRun · VerificationRunPolicy | verification dispatch / runners |
| VerificationRunApplication | Per-app verification result | verification_run_id, verification_run_stack_id, application_id, application_name, status, health_check, rto_seconds, error, failure_class | verificationRun, application, stack | status→VerificationRunApplicationStatus, failure_class→RestoreTestFailureClass, rto_seconds→integer, *_at→datetime | User→Server→VerificationRun→App · no policy | verification runner |
| VerificationRunStack | Per-stack verification grouping | verification_run_id, stack_key, display_name, status, health_check, rto_seconds, error, failure_class | run, applications | status→VerificationRunApplicationStatus, failure_class→RestoreTestFailureClass, rto_seconds→integer, *_at→datetime | User→Server→VerificationRun→Stack · no policy | verification runner |

**Concern home:** `app/Models/Concerns/HasBackupRestoreCounts.php` is the only concern trait — `backupRestoreCounts(): array` returns `backups` and `restores` counts; used by `BackupDestination` and `BackupRepository` (`app/Models/BackupDestination.php:6`, `app/Models/BackupRepository.php:8`). It is not a model.

18 models have a registered policy (`app/Providers/AppServiceProvider.php:233-250`); the other 10 (User, AuditLog, ApplicationIdentityProposal, ComposeStack, DailyMetricSnapshot, Deployment, DiskUsageSnapshot, StorageItemSizeSnapshot, VerificationRunApplication, VerificationRunStack) are authorized transitively or have no authorization boundary.

## 5. Enum Reference

All 32 files in `app/Enums/`; every case name listed exactly. CHECK constraints read these cases at migration time via `app/Support/Database/EnumCheckConstraints.php`.

### 5.1 Enum index (32)

| Enum | Cases (exact) | Meaning / used by |
|---|---|---|
| AlertType | VOLUME_GROWTH, DISK_USAGE, REQUIRED_MOUNT_GONE, BACKUP_FAILED, RESTORE_FAILED, VERIFICATION_FAILED, RESTORE_COMPLETED | alert kind · alerts.alert_type |
| AuditAction | SERVER_CREATE, SERVER_UPDATE, SERVER_DELETE, SSH_KEY_GENERATE, SSH_KEY_REVOKE, DESTINATION_CREATE, DESTINATION_UPDATE, DESTINATION_DELETE, PLAN_FINALIZE, BACKUP_RUN, RESTORE_CREATE, RESTORE_RUN, MIGRATION_RUN, VERIFICATION_RUN_NOW, VERIFICATION_RUN, ADVISORY_CONFIRM_RUN, ADVISORY_REGENERATE, REPORT_GENERATED, REPORT_DELETED, REPORT_EXPORTED, RECOVERY_KIT_DOWNLOAD, APPLICATION_RENAME, APPLICATION_DISMISS, STACK_RENAME, BACKUP_EXCLUSION_EXCLUDE, BACKUP_EXCLUSION_INCLUDE, REPOSITORY_PURGE, REPOSITORY_DELETE, REPOSITORY_PASSWORD_REVEAL, REPOSITORY_RETENTION_UPDATE, AUTH_LOGIN, AUTH_LOGOUT, AUTH_LOGIN_FAILED, AUTH_LOCKOUT | audit event · audit_logs.action |
| AuditResult | SUCCESS, FAILURE | audit outcome · audit_logs.result |
| BackupDriver | S3, B2, R2, WASABI, MINIO, HETZNER, RUSTFS | storage backend · backup_destinations.driver, backup_repositories.driver |
| BackupPhase | DUMPING_DATABASES, STAGING_COMPOSE, BACKING_UP, FINALIZING | run sub-phase · backups.phase (CHECK) |
| BackupStatus | QUEUED, RUNNING, COMPLETED, FAILED, CANCELED | run state · backups.status (CHECK) |
| BackupTrigger | SCHEDULED, MANUAL, MIGRATION | why the run started · backups.trigger (CHECK) |
| CompletedAtStamp | OriginalStart, Now | stamp choice for completed_at on backfill |
| DataNature | PERSISTENT, REGENERATABLE, DERIVED, NOT_BACKABLE, UNRESOLVED | *what* the data is · classifications.data_nature, user_classification_corrections.data_nature (CHECK) |
| DeploymentPhase | VOLUMES, DUMPS, IMAGES, START | deploy sub-phase · deployments.phase (CHECK) |
| DeploymentStatus | PENDING, RUNNING, SUCCEEDED, FAILED, SKIPPED | deploy state · deployments.status (CHECK) |
| DestinationCheckStatus | INITIALIZED, UNINITIALIZED, FAILED | pre-backup repo probe verdict · `BackupRepository::recordCheck()` (`app/Models/BackupRepository.php:125`) |
| DestinationProbePhase | SSH, DOCKER, RESTIC, INTERPRET | which probe phase failed · `app/Services/Backup/DestinationConnectionTester.php:163` |
| DiskLayoutAdvisoryStatus | DETECTED, SCRIPT_GENERATED, USER_CONFIRMED_RUN, RESTORE_VERIFIED, STALE | advisory lifecycle · disk_layout_advisories.status (CHECK) |
| LxcMountOutcome | SURVIVED, RECREATED_PER_PROCEDURE, SILENTLY_WIPED | LXC restore-safety outcome |
| MountType | BIND, VOLUME, TMPFS | Docker-reported mount type · storage_items.mount_type, user_classification_corrections.mount_type |
| Policy | REQUIRED, EXCLUDE, REVIEW, ASK, SKIP | computed plan policy (no INCLUDE case) · backup_plan_items.policy (CHECK) |
| ProxmoxGuestType | VM, LXC | guest type · host_facts.proxmox_guest_type, disk_layout_advisories.proxmox_guest_type |
| RestoreSafetyResult | PASS, FAIL, NEUTRAL | safety verdict |
| RestoreStatus | QUEUED, RUNNING, COMPLETED, FAILED, CANCELED | restore state · restores.status (CHECK) |
| RestoreTestFailureClass | Connect, Restore, ImagePrepare, ContainerCreate, ContainerStart, Readiness, Verification, ComposeStage, ComposeUp, DbBoot, StackReadiness, ServiceExited | failure taxonomy · verification_run_apps.failure_class, verification_run_stacks.failure_class |
| RestoreTestSubjectKind | Stack, Application | verification subject typing |
| RestoreTreeKind | SCRATCH_TEST, RESTORE_TARGET | host tree kind (keep scratch evidence, remove failed target) |
| RunState | IN_FLIGHT, SUCCEEDED, FAILED, CANCELED, SKIPPED | activity-feed display state (`app/Services/Activity/RunFeed.php:70`) |
| RunType | BACKUP, RESTORE, VERIFICATION, DEPLOYMENT | activity-feed run type |
| ServerConnectionStatus | PENDING, CONNECTING, DISCOVERING, CONNECTED, FAILED, HOST_KEY_MISMATCH | scan/connection lifecycle · servers.connection_status (CHECK) |
| SizeUnresolvedReason | DOCKER_INTERNAL_PATH, DU_NO_DATA, DU_TIMED_OUT, DF_TIMED_OUT, VOLUME_MISSING_FROM_DF, VOLUME_NAME_NULL, TMPFS | why size_bytes is null · storage_items.size_unresolved_reason |
| StackPlanIssueKind | UndeclaredVolume, ExternalVolume, MissingDump, CredentialDerivation, AmbiguousExcludedSource | stack-plan issue taxonomy |
| Tier | EXPLICIT, CONFIDENT, LIKELY, UNKNOWN | *how sure* · classifications.tier, user_classification_corrections.original_tier (CHECK) |
| VerificationRunApplicationStatus | PENDING, PASSED, FAILED, UNVERIFIABLE | per-app/per-stack verdict · verification_run_apps.status, verification_run_stacks.status |
| VerificationRunKind | INTEGRITY, RESTORE_TEST, RESTORE_SAFETY | verification type · verification_runs.kind |
| VerificationRunStatus | QUEUED, RUNNING, PASSED, FAILED, CANCELED | verification run state · verification_runs.status (CHECK) |

`RecoveryScore` is a **model** (`app/Models/RecoveryScore.php`), not an enum — there is no `app/Enums/RecoveryScore.php`.

### 5.2 DataNature::UNRESOLVED vs Tier::UNKNOWN

They answer **different questions and are separate stored fields** (`docs/classification-model.md` §0.1, `docs/architecture.md:194`):

- `DataNature::UNRESOLVED` — *what is the data?* No rule has confirmed PERSISTENT / REGENERATABLE / DERIVED / **NOT_BACKABLE**.
- `Tier::UNKNOWN` — *how sure is the engine?* No rule matched with enough confidence.
- `DataNature::NOT_BACKABLE` is a fifth `data_nature` case; the early EXCLUDE step for it lives in `app/Services/BackupPolicyResolver.php:86-89`.

A confidence number never changes behavior; only a rule match promotes a tier. UNKNOWN paths block finalization (§7); REGENERATABLE paths do not.

### 5.3 CHECK-constrained columns

`app/Support/Database/EnumCheckConstraints::constrained()` (`:59-90`) is the canonical list; constraints were first added by `2026_09_30_000001_harden_domain_schema.php:62` (`EnumCheckConstraints::add()`), refreshed for new cases by the migrations below.

| Table | Column | Enum | Declared / refreshed by |
|---|---|---|---|
| classifications | data_nature | DataNature | `2026_09_30_000001:62` |
| classifications | tier | Tier | `2026_09_30_000001:62` |
| backup_plan_items | policy | Policy | `2026_09_30_000001:62`; SKIP refresh `2026_10_31_000000:16` |
| user_classification_corrections | data_nature | DataNature | `2026_09_30_000001:62` |
| user_classification_corrections | original_tier | Tier | `2026_09_30_000001:62` |
| backups | status | BackupStatus | `2026_09_30_000001:62`; CANCELED refresh `2026_10_21_222146:19` |
| backups | trigger | BackupTrigger | `2026_10_24_120000:18` (add); MIGRATION refresh `2026_11_13_000000:18` |
| backups | phase | BackupPhase | `2026_10_30_000000:21` (add) |
| restores | status | RestoreStatus | `2026_09_30_000001:62` |
| verification_runs | status | VerificationRunStatus | `2026_09_30_000001:62`; CANCELED refresh `2026_11_11_000000:19` |
| disk_layout_advisories | status | DiskLayoutAdvisoryStatus | `2026_09_30_000001:62` |
| servers | connection_status | ServerConnectionStatus | `2026_09_30_000001:62` |
| deployments | status | DeploymentStatus | `2026_10_26_000001:28`; SKIPPED refresh `2026_11_15_000000:16` |
| deployments | phase | DeploymentPhase | `2026_10_26_000001:28` |

**Spec drift:** the map also carries a dead `classification_rules` entry (`app/Support/Database/EnumCheckConstraints.php:59`) for a table dropped by `2026_10_02_000001_drop_classification_rules_table.php` — see §8. **Fixed 2026-11-18:** the entry was deleted; the map now matches the table exactly.

## 6. Lifecycle & State Machines

Enums are the source of truth for the state sets; "writer" is where code persists the transition. One-in-flight is enforced by partial unique indexes (`database/migrations/2026_10_02_000002_partial_unique_indexes_in_flight_guards.php`, `2026_11_01_000009_contract_backup_repositories.php:33`).

### 6.1 Backup — `BackupStatus`

| State | Who writes it | Next | Guard / reaper |
|---|---|---|---|
| QUEUED | `Backup::createQueuedRow()` (`app/Models/Backup.php:93`) | RUNNING, FAILED, CANCELED | `ux_backups_server_repository_in_flight` on (server_id, repository_id) WHERE status IN ('queued','running') (`2026_11_01_000009:33`) |
| RUNNING | `BackupRunner` (`app/Services/Backup/BackupRunner.php:528`) | COMPLETED, FAILED, CANCELED | same index; phase progresses DUMPING_DATABASES → STAGING_COMPOSE → BACKING_UP → FINALIZING (`:265`, `:277`, `:283`, `:301`) |
| COMPLETED | `BackupRunner` (`:332`) | terminal | snapshot restorable |
| FAILED | `BackupRunner` (`:405`), reaper | terminal | reaped after `backup.reap_threshold_seconds` (follows `max_run_seconds`) |
| CANCELED | `BackupRunCanceler` (`app/Services/Backup/BackupRunCanceler.php:51`, `:85`) | terminal | the runner's catch preserves an operator cancel (`app/Services/Backup/BackupRunner.php:382`); `RunBackupPlanJob.php:81` re-checks CANCELED after a failed run before flipping FAILED |

**Reaper:** `StaleInFlightBackupReaper` (`app/Services/Backup/StaleInFlightBackupReaper.php:50`) flips stale QUEUED/RUNNING → FAILED so the in-flight index can free up.

### 6.2 Restore — `RestoreStatus`

| State | Who writes it | Next | Guard / reaper |
|---|---|---|---|
| QUEUED | restore dispatcher | RUNNING, FAILED, CANCELED | `ux_restores_target_server_in_flight` (target_server_id non-null) and `ux_restores_source_server_in_flight` (server_id, target_server_id null), both WHERE status IN ('queued','running') (`2026_10_02_000002`) |
| RUNNING | `RunRestoreJob.php:70` | COMPLETED, FAILED, CANCELED | same two indexes |
| COMPLETED | `RestoreRunner.php:416` | terminal | deployment may bind restore tree |
| FAILED | `RestoreRunner.php:459`, reaper | terminal | reaper threshold |
| CANCELED | `RunMigrationJob.php:199` | terminal | — |

**Reaper:** `StaleInFlightRestoreReaper` (`app/Services/Restore/StaleInFlightRestoreReaper.php:45`).

### 6.3 VerificationRun — `VerificationRunStatus`

| State | Who writes it | Next | Guard / reaper |
|---|---|---|---|
| QUEUED | integrity/restore-test run creators (`app/Jobs/CreateIntegrityVerificationRunsJob.php:97`) | RUNNING, FAILED, CANCELED | `ux_verification_runs_server_kind_in_flight` on (server_id, kind) WHERE status IN ('queued','running') (`2026_10_02_000002`) |
| RUNNING | `VerificationRunLifecycle.php:47` | PASSED, FAILED, CANCELED | same index |
| PASSED | `IntegrityRunner.php:95`, `RestoreTestRunner.php:323`, `StackRestoreTester.php:351` | terminal | RecoveryScore may be written |
| FAILED | `VerificationRunLifecycle.php:86`, runners, reaper | terminal | reaper threshold |
| CANCELED | enum case present (`app/Enums/VerificationRunStatus.php:11`); no writer found in `app/` — no code transition documented | terminal | — |

**Reaper:** `StaleInFlightVerificationReaper` (`app/Services/Verification/StaleInFlightVerificationReaper.php:70`).

### 6.4 DiskLayoutAdvisory — `DiskLayoutAdvisoryStatus`

| State | Who writes it | Transition |
|---|---|---|
| DETECTED | `ServerDiscoveryJob.php:239` (creation); `:209-211` re-open from STALE | initial detection / re-scan re-flag |
| SCRIPT_GENERATED | enum case (`app/Enums/DiskLayoutAdvisoryStatus.php:8`); no writer found in `app/` | not documented as an executed transition |
| USER_CONFIRMED_RUN | no writer found in `app/`; read as a guard at `app/Services/Verification/RestoreTestRunner.php:1546` | not documented as an executed transition |
| RESTORE_VERIFIED | `RestoreTestRunner.php:1547` | set when a verified restore confirms the advisory |
| STALE | `ServerDiscoveryJob.php:218` | re-scan no longer sees the flagged mount |

No in-flight index exists for advisories.

### 6.5 Server.connection_status — `ServerConnectionStatus`

| State | Who writes it | Meaning |
|---|---|---|
| PENDING | column default | column default; every new server row until the scan job's first write (`database/migrations/2026_09_11_170000_add_connection_status_to_servers_table.php:16`) |
| CONNECTING | ServerDiscoveryJob at the top of `handle()` (`app/Jobs/ServerDiscoveryJob.php:115`), before the probe | SSH handshake starting |
| DISCOVERING | `ServerDiscoveryJob.php:121` | between the probe and storage discovery |
| CONNECTED | `ServerDiscoveryJob.php:146` | SSH reachable, discovery succeeded |
| FAILED | `failScan()` (`ServerDiscoveryJob.php:244`) | SSH failure; `last_scan_error` populated |
| HOST_KEY_MISMATCH | `ServerDiscoveryJob.php:156` | terminal FAILED variant (TOFU key changed); prompts explicit re-acceptance |

`isActive()` covers PENDING / CONNECTING / DISCOVERING (`app/Enums/ServerConnectionStatus.php:39`); "disconnected" is not a state.

### 6.6 Deployment — `DeploymentStatus`

| State | Who writes it | Next |
|---|---|---|
| PENDING | `MigrationDeployer` (`app/Services/Deploy/MigrationDeployer.php:202`, `:579`) | RUNNING, SKIPPED, FAILED |
| RUNNING | `MigrationDeployer.php:681` | SUCCEEDED, FAILED |
| SUCCEEDED | `MigrationDeployer.php:705` | terminal |
| FAILED | `MigrationDeployer.php:217`, `:625`, `:734`, reaper | terminal |
| SKIPPED | `MigrationDeployer.php:667` | terminal |

Phase (nullable): `DeploymentPhase` VOLUMES → DUMPS → IMAGES → START. Reaper: `StaleInFlightDeploymentReaper` (`app/Services/Deploy/StaleInFlightDeploymentReaper.php:37`, PENDING as the queued status). `binds_restore_tree` gates restore-tree deletion: a SUCCEEDED deployment with `binds_restore_tree === true` blocks deletion unconditionally; `null` is legacy (`app/Models/Restore.php:147-197`, `app/Services/Restore/RestoreTreeSweeper.php:127`).

### 6.7 BackupRepository — probe/check lifecycle

No status column: lifecycle is timestamp + probe outcome.

| Mark | Who writes it | Meaning |
|---|---|---|
| initialized_at set | `BackupRepository::recordCheck(INITIALIZED)` (`app/Models/BackupRepository.php:125-128`), called at `app/Services/Backup/BackupRunner.php:288` | restic repo found/initialized; last_checked_at stamped |
| initialized_at cleared | `recordCheck(UNINITIALIZED)` (`app/Models/BackupRepository.php:130-133`) | reachable but no repo yet |
| FAILED | `recordCheck(FAILED)` (`app/Models/BackupRepository.php:135-137`), `BackupRunner.php:290` | probe failed; phase recorded via `DestinationProbePhase` |
| purged_at set | `PurgeBackupRepositoryJob.php:137` | repo purged; `isPurged()` (`app/Models/BackupRepository.php:197`) gates restorability |

## 7. Invariants & Enforcers

| Invariant | Enforcer (file:line) |
|---|---|
| UNKNOWN paths block plan finalization; REGENERATABLE does not | `app/Services/BackupPlanBuilder.php:437-465` (unclassified → `blocked_reason` at `:465`); dispatch guard `app/Services/Backup/BackupRunner.php:163` |
| Policy is a pure function of `(data_nature, tier)` plus shared-mount / NOT_BACKABLE early steps | `app/Services/BackupPolicyResolver.php:42-90` (match over the pair; NOT_BACKABLE → EXCLUDE at `:86-89`); `app/Services/SharedMountPolicy.php:8-20`; `app/Services/BackupPlanBuilder.php:152` |
| Plans are frozen snapshots | `app/Services/BackupPlanBuilder.php:44-60` — each build `BackupPlan::create()`s a new row and links `previous_plan_id`; existing rows are never mutated to re-plan (`app/Services/PlanDiffService.php:75` walks the chain) |
| Restores are never in-place | `app/Services/Restore/RestoreRunner.php:102-108` (`buildTargetPath()` → `<base>/<server>/<backup>/<restore>`) used unconditionally at `:373-375` ("always buildTargetPath", P2-13) |
| One-in-flight is a DB constraint (not an app check) | `database/migrations/2026_10_02_000002_partial_unique_indexes_in_flight_guards.php` (`ux_restores_*`, `ux_verification_runs_server_kind_in_flight`); `database/migrations/2026_11_01_000009_contract_backup_repositories.php:33` (`ux_backups_server_repository_in_flight`) |
| All host access via `ServerExecutor` | `app/Contracts/ServerExecutor.php`, sole v1 impl `app/Services/SshServerExecutor.php`; **restic-browser control-plane exception** documented at `docs/build-order/phase-19-restore-file-browser.md:69-89` — binding at `app/Providers/AppServiceProvider.php:129-135`: runtime `target` → `TargetHostResticBrowser(ServerExecutor)`, anything else → `ControlPlaneResticBrowser(ResticProcessRunner)` (local restic binary, not a host command) |
| Parse on the Laravel side, never on the remote host | convention (no single code site) — `docs/architecture.md` rule 2; raw POSIX / `--format '{{json .}}'` only |
| No root SSH by default | convention (no single code site) — `docs/architecture.md` rule 3; scoped sudoers for `lsblk`/`dmidecode` variants |
| Root-written trees via `RootTree` | `app/Services/Shared/RootTree.php:22` (`prepare` `:36`, `move` `:251`, `remove` `:327`); boundary mkdir + non-recursive chown through a root container |
| Advisory output is a reviewable script, never auto-executed | convention (no single code site) — `docs/architecture.md` rule 10; v1 generates + documents only |

## 8. Spec Drift

Fresh re-check of every audit lead against current source on 2026-11-17. **A-3 is settled** (false positive — not re-derived). All other prior leads were either fixed in accepted tasks or are unverifiable in source and therefore dropped; only the two below survive.

**Spec drift:** `AGENTS.md:54-55` lists four `data_nature` values (`PERSISTENT / REGENERATABLE / DERIVED / UNRESOLVED`) but the enum has five — `DataNature::NOT_BACKABLE` (`app/Enums/DataNature.php:10`); `docs/architecture.md:194` agrees with the enum. **Fixed 2026-11-18:** the list now carries all five values in enum order.

**Spec drift:** dead `classification_rules` entry in `app/Support/Database/EnumCheckConstraints.php:59` (table dropped by `database/migrations/2026_10_02_000001_drop_classification_rules_table.php`). **Fixed 2026-11-18:** the entry was deleted from `constrained()`.

Dropped as **fixed** (verifying source): A-1 `config/classification_rules.php` exists (251 lines) and is consumed at `app/Providers/AppServiceProvider.php:105`; B-1 `docs/verification-model.md:105` settles the plan-covered denominator; B-2 `docs/verification-model.md:86` branches on the advisory's mirrored `proxmox_guest_type`; F-2 amendment `docs/adr/0001-orphan-reaper-and-create-queued-before-dispatch.md:138-145` names `app/Services/Reaping/InFlightReaper.php`; F-7 `docs/ui-foundations.md:86` and `:91`; F-8 `docs/roadmap.md:38` points at "Deliberately deferred"; P2-1 `app/Services/Backup/BackupRunner.php:606-630` records REQUIRED items with no measured host_path as explicit skips; P2-14 no `DiskLayoutAdvisory::first()` exists in `app/` (only the `whereHas` at `app/Services/Verification/RestoreTestRunner.php:1563`).

Dropped as **unverifiable in source**: A-2 (a DB data-state claim); C-6 (no lowercase `unknown` `data_nature` value remains in `app/`, migrations, seeders or factories — the only string hits are `Tier::UNKNOWN = 'unknown'` at `app/Enums/Tier.php:10` and unrelated placeholders).

## 9. Validation

Mermaid blocks (§2.1–§2.7) were validated with a real `mmdc` (mermaid-cli) binary at `/home/mohammad/.nvm/versions/node/v22.17.0/bin/mmdc`, using a puppeteer config with `--no-sandbox`; each block was rendered to SVG with exit 0 and no parse errors. Relationship labels are quoted. Baseline gate results are recorded in `.foreman/reviews/task-1108.md`.
