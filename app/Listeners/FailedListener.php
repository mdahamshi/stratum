<?php

namespace App\Listeners;

use App\Enums\AuditAction;
use App\Enums\AuditResult;
use App\Services\AuditLogger;
use Illuminate\Auth\Events\Failed;

class FailedListener
{
    public function __construct(protected AuditLogger $auditLogger) {}

    public function handle(Failed $event): void
    {
        $email = $event->credentials['email'] ?? null;

        $this->auditLogger->record(
            AuditAction::AUTH_LOGIN_FAILED,
            AuditResult::FAILURE,
            'App\Models\User',
            null,
            $email,
            ['email' => $email],
        );
    }
}
