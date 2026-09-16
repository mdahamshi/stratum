<?php

namespace App\Listeners;

use App\Enums\AuditAction;
use App\Enums\AuditResult;
use App\Services\AuditLogger;
use Illuminate\Auth\Events\Lockout;

class LockoutListener
{
    public function __construct(protected AuditLogger $auditLogger) {}

    public function handle(Lockout $event): void
    {
        $request = $event->request;

        $email = $request->input('email') ?? $request->input('username');

        $this->auditLogger->record(
            AuditAction::AUTH_LOCKOUT,
            AuditResult::FAILURE,
            'App\Models\User',
            null,
            $email,
            ['email' => $email],
        );
    }
}
