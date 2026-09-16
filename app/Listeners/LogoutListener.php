<?php

namespace App\Listeners;

use App\Enums\AuditAction;
use App\Enums\AuditResult;
use App\Models\User;
use App\Services\AuditLogger;
use Illuminate\Auth\Events\Logout;

class LogoutListener
{
    public function __construct(protected AuditLogger $auditLogger) {}

    public function handle(Logout $event): void
    {
        $user = $event->user;
        $email = $user instanceof User ? $user->email : null;
        $userId = $user instanceof User ? $user->getAuthIdentifier() : null;

        $this->auditLogger->record(
            AuditAction::AUTH_LOGOUT,
            AuditResult::SUCCESS,
            'App\Models\User',
            $userId,
            $email,
        );
    }
}
