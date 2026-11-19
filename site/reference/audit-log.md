# Audit log

Stratum's audit trail is the `AuditLog` model (`app/Models/AuditLog.php`), table `audit_logs`, created by `database/migrations/2026_09_16_020416_create_audit_logs_table.php` (`docs/reference/models-and-relations.md` §3.1). Entries are immutable (`$timestamps = false`, `app/Models/AuditLog.php:46`) and are never soft-deleted.

## Model

| Property | Value |
|---|---|
| Class | `App\Models\AuditLog` ([`app/Models/AuditLog.php`](https://git.l/mdahamshi/stratum/src/branch/main/app/Models/AuditLog.php):41) |
| Table | `audit_logs` |
| Timestamps | `false` (`app/Models/AuditLog.php:46`) |
| Fillable | `user_id`, `action`, `resource_type`, `resource_id`, `resource_label`, `ip_address`, `result`, `context` (`app/Models/AuditLog.php:31-40`) |
| Casts | `action` → `AuditAction`, `result` → `AuditResult`, `context` → `array`, `created_at` → `datetime` (`app/Models/AuditLog.php:59-67`) |
| Relations | `user(): BelongsTo` — nullable, `onDelete` SET NULL (`app/Models/AuditLog.php:48-52`; migration `2026_09_16_020416:13`) |
| Policy | none — authorized transitively (`docs/reference/models-and-relations.md` §4, last row) |

Columns: `id`, `user_id` (nullable), `action`, `resource_type`, `resource_id` (nullable), `resource_label`, `ip_address` (nullable), `result`, `context` (nullable array), `created_at` ([`app/Models/AuditLog.php`](https://git.l/mdahamshi/stratum/src/branch/main/app/Models/AuditLog.php):21-30) phpdoc. `resource_type`/`resource_id` are deliberate machine-readable provenance, unconsumed by design today — the viewer renders `resource_label` and filters by action/result/user/date (`app/Models/AuditLog.php:14-18`).

## Actions ([`app/Enums/AuditAction.php`](https://git.l/mdahamshi/stratum/src/branch/main/app/Enums/AuditAction.php))

34 cases, grouped by domain:

| Group | Cases |
|---|---|
| Server | SERVER_CREATE, SERVER_UPDATE, SERVER_DELETE |
| SSH key | SSH_KEY_GENERATE, SSH_KEY_REVOKE |
| Destination | DESTINATION_CREATE, DESTINATION_UPDATE, DESTINATION_DELETE |
| Plan | PLAN_FINALIZE |
| Backup | BACKUP_RUN |
| Restore | RESTORE_CREATE, RESTORE_RUN |
| Migration | MIGRATION_RUN |
| Verification | VERIFICATION_RUN_NOW, VERIFICATION_RUN |
| Advisory | ADVISORY_CONFIRM_RUN, ADVISORY_REGENERATE |
| Report | REPORT_GENERATED, REPORT_DELETED, REPORT_EXPORTED |
| Recovery kit | RECOVERY_KIT_DOWNLOAD |
| Application | APPLICATION_RENAME, APPLICATION_DISMISS |
| Stack | STACK_RENAME |
| Backup exclusion | BACKUP_EXCLUSION_EXCLUDE, BACKUP_EXCLUSION_INCLUDE |
| Repository | REPOSITORY_PURGE, REPOSITORY_DELETE, REPOSITORY_PASSWORD_REVEAL, REPOSITORY_RETENTION_UPDATE |
| Auth | AUTH_LOGIN, AUTH_LOGOUT, AUTH_LOGIN_FAILED, AUTH_LOCKOUT |

Source: [`app/Enums/AuditAction.php`](https://git.l/mdahamshi/stratum/src/branch/main/app/Enums/AuditAction.php:7-61) (read at the time of writing). Each case carries a `label()` (`:63-101`) and a dot-separated string value (e.g. `SERVER_CREATE = 'server.create'`).

Note on job-outcome events: `BACKUP_RUN`, `RESTORE_RUN`, `VERIFICATION_RUN` (and `MIGRATION_RUN` at dispatch) are recorded by the runner/job that writes the terminal status row — distinct from the `*.create` / `verification.run_now` request events recorded by the Livewire action (`app/Enums/AuditAction.php:20-25`).

## Results ([`app/Enums/AuditResult.php`](https://git.l/mdahamshi/stratum/src/branch/main/app/Enums/AuditResult.php))

| Case | Value | Meaning |
|---|---|---|
| `SUCCESS` | `success` | action completed |
| `FAILURE` | `failure` | action failed |

Source: [`app/Enums/AuditResult.php`](https://git.l/mdahamshi/stratum/src/branch/main/app/Enums/AuditResult.php:7-8).

## Who writes entries

- Auth actions (`AUTH_LOGIN`, `AUTH_LOGOUT`, `AUTH_LOGIN_FAILED`, `AUTH_LOCKOUT`) — Fortify (`docs/reference/models-and-relations.md` §4, AuditLog writer column).
- Everything else — action listeners / runners at the point the run row reaches its terminal status (`docs/reference/models-and-relations.md` §4).

## See also

- [`app/Models/AuditLog.php`](https://git.l/mdahamshi/stratum/src/branch/main/app/Models/AuditLog.php) — full model source (casts, relation).
- [`app/Enums/AuditAction.php`](https://git.l/mdahamshi/stratum/src/branch/main/app/Enums/AuditAction.php) — all 34 action cases with values and labels.
- [`app/Enums/AuditResult.php`](https://git.l/mdahamshi/stratum/src/branch/main/app/Enums/AuditResult.php) — SUCCESS / FAILURE.
- [`docs/reference/models-and-relations.md`](https://git.l/mdahamshi/stratum/src/branch/main/docs/reference/models-and-relations.md) §4 (AuditLog row), §3.1 (migration FK), §2.7 (audit ERD).
- [`site/reference/enums.md`](./enums.md) — `AuditAction` / `AuditResult` in the full enum index.
