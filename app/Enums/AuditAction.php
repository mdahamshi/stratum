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

    case RESTORE_CREATE = 'restore.create';

    case MIGRATION_RUN = 'migration.run';

    case VERIFICATION_RUN_NOW = 'verification.run_now';

    case ADVISORY_CONFIRM_RUN = 'advisory.confirm_run';
    case ADVISORY_REGENERATE = 'advisory.regenerate';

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
            self::RESTORE_CREATE => 'Restore Create',
            self::MIGRATION_RUN => 'Migration Run',
            self::VERIFICATION_RUN_NOW => 'Verification Run Now',
            self::ADVISORY_CONFIRM_RUN => 'Advisory Confirm Run',
            self::ADVISORY_REGENERATE => 'Advisory Regenerate',
            self::AUTH_LOGIN => 'Auth Login',
            self::AUTH_LOGOUT => 'Auth Logout',
            self::AUTH_LOGIN_FAILED => 'Auth Login Failed',
            self::AUTH_LOCKOUT => 'Auth Lockout',
        };
    }
}
