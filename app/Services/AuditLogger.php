<?php

namespace App\Services;

use App\Enums\AuditAction;
use App\Enums\AuditResult;
use App\Models\AuditLog;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class AuditLogger
{
    public function __construct(protected Request $request) {}

    /**
     * Record an audit log entry.
     *
     * `resource_type` and `resource_id` are deliberately persisted on every
     * entry as machine-readable provenance for future per-resource filtering
     * and linking ("every action on this server"). Nothing consumes them yet
     * by design — the audit-log page surfaces `resource_label` and filters by
     * action/result/user/date — so they are intentionally write-only until
     * that filter is built. Do not stop writing them.
     *
     * @param  array<string, mixed>|null  $context
     */
    public function record(
        AuditAction $action,
        AuditResult $result,
        ?string $resourceType = null,
        ?int $resourceId = null,
        ?string $resourceLabel = null,
        ?array $context = null,
        ?int $userId = null,
    ): AuditLog {
        $userId ??= Auth::id();

        $log = AuditLog::create([
            'user_id' => $userId,
            'action' => $action,
            'resource_type' => $resourceType ?? 'system',
            'resource_id' => $resourceId,
            'resource_label' => $resourceLabel ?? 'n/a',
            'ip_address' => $this->request->ip(),
            'result' => $result,
            'context' => $context,
        ]);

        return $log->refresh();
    }
}
