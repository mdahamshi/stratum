<?php

namespace App\Enums;

enum AuditAction: string
{
    case SERVER_CREATE = 'server.create';
    case SERVER_UPDATE = 'server.update';
    case SERVER_DELETE = 'server.delete';

    case SSH_KEY_GENERATE = 'ssh_key.generate';
    case SSH_KEY_REVOKE = 'ssh_key.revoke';

    case DESTINATION_CREATE = 'destination.create';
    case DESTINATION_UPDATE = 'destination.update';
    case DESTINATION_DELETE = 'destination.delete';

    case PLAN_FINALIZE = 'plan.finalize';

    // Job-outcome events (16l): recorded by the runner/job that writes the
    // terminal status row, not by the Livewire action that requested the run.
    // Distinct from `*.create` / `verification.run_now`, which record the
    // request; these record what the run actually did. `MIGRATION_RUN` is the
    // one outcome-shaped name that is not one: it is recorded at dispatch, so
    // its SUCCESS means "dispatched", not "migrated".
    case BACKUP_RUN = 'backup.run';

    case RESTORE_CREATE = 'restore.create';
    case RESTORE_RUN = 'restore.run';

    case MIGRATION_RUN = 'migration.run';

    case VERIFICATION_RUN_NOW = 'verification.run_now';
    case VERIFICATION_RUN = 'verification.run';

    case ADVISORY_CONFIRM_RUN = 'advisory.confirm_run';
    case ADVISORY_REGENERATE = 'advisory.regenerate';

    case REPORT_GENERATED = 'report.generated';
    case REPORT_DELETED = 'report.deleted';
    case REPORT_EXPORTED = 'report.exported';

    case RECOVERY_KIT_DOWNLOAD = 'recovery_kit.download';

    case APPLICATION_RENAME = 'application.rename';
    case APPLICATION_DISMISS = 'application.dismiss';

    case STACK_RENAME = 'stack.rename';

    case BACKUP_EXCLUSION_EXCLUDE = 'backup_exclusion.exclude';
    case BACKUP_EXCLUSION_INCLUDE = 'backup_exclusion.include';

    case REPOSITORY_PURGE = 'repository.purge';
    case REPOSITORY_DELETE = 'repository.delete';
    case REPOSITORY_PASSWORD_REVEAL = 'repository.password_reveal';
    case REPOSITORY_RETENTION_UPDATE = 'repository.retention_update';

    case AUTH_LOGIN = 'auth.login';
    case AUTH_LOGOUT = 'auth.logout';
    case AUTH_LOGIN_FAILED = 'auth.login_failed';
    case AUTH_LOCKOUT = 'auth.lockout';

    public function label(): string
    {
        return match ($this) {
            self::SERVER_CREATE => 'Server Create',
            self::SERVER_UPDATE => 'Server Update',
            self::SERVER_DELETE => 'Server Delete',
            self::SSH_KEY_GENERATE => 'SSH Key Generate',
            self::SSH_KEY_REVOKE => 'SSH Key Revoke',
            self::DESTINATION_CREATE => 'Destination Create',
            self::DESTINATION_UPDATE => 'Destination Update',
            self::DESTINATION_DELETE => 'Destination Delete',
            self::PLAN_FINALIZE => 'Plan Finalize',
            self::BACKUP_RUN => 'Backup Run',
            self::RESTORE_CREATE => 'Restore Create',
            self::RESTORE_RUN => 'Restore Run',
            self::MIGRATION_RUN => 'Migration Run',
            self::VERIFICATION_RUN_NOW => 'Verification Run Now',
            self::VERIFICATION_RUN => 'Verification Run',
            self::ADVISORY_CONFIRM_RUN => 'Advisory Confirm Run',
            self::ADVISORY_REGENERATE => 'Advisory Regenerate',
            self::REPORT_GENERATED => 'Report Generated',
            self::REPORT_DELETED => 'Report Deleted',
            self::REPORT_EXPORTED => 'Report Exported',
            self::RECOVERY_KIT_DOWNLOAD => 'Recovery Kit Download',
            self::APPLICATION_RENAME => 'Application Rename',
            self::APPLICATION_DISMISS => 'Application Dismiss',
            self::STACK_RENAME => 'Stack Rename',
            self::BACKUP_EXCLUSION_EXCLUDE => 'Backup Exclusion Exclude',
            self::BACKUP_EXCLUSION_INCLUDE => 'Backup Exclusion Include',
            self::REPOSITORY_PURGE => 'Repository Purge',
            self::REPOSITORY_DELETE => 'Repository Delete',
            self::REPOSITORY_PASSWORD_REVEAL => 'Repository Password Reveal',
            self::REPOSITORY_RETENTION_UPDATE => 'Repository Retention Update',
            self::AUTH_LOGIN => 'Auth Login',
            self::AUTH_LOGOUT => 'Auth Logout',
            self::AUTH_LOGIN_FAILED => 'Auth Login Failed',
            self::AUTH_LOCKOUT => 'Auth Lockout',
        };
    }
}
