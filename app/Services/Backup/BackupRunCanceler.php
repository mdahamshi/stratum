<?php

namespace App\Services\Backup;

use App\Enums\AuditAction;
use App\Enums\AuditResult;
use App\Enums\BackupStatus;
use App\Models\Backup;
use App\Services\AuditLogger;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class BackupRunCanceler
{
    public function __construct(protected AuditLogger $audit) {}

    public function cancel(Backup $backup): void
    {
        if ($backup->status !== BackupStatus::QUEUED) {
            throw new RuntimeException('Only a QUEUED backup run can be canceled.');
        }

        $backupId = $backup->id;
        $serverId = $backup->server_id;
        $planId = $backup->plan_id;
        $destinationId = $backup->destination_id;

        DB::transaction(function () use ($backup, $backupId, $serverId, $planId, $destinationId): void {
            $manifest = $backup->manifest ?? [];
            $manifest['canceled_note'] = 'Canceled by operator';

            $backup->update([
                'status' => BackupStatus::CANCELED,
                'completed_at' => now(),
                'manifest' => $manifest,
            ]);

            $this->audit->record(
                AuditAction::BACKUP_RUN,
                AuditResult::FAILURE,
                Backup::class,
                $backupId,
                "Backup run #{$backupId} canceled by operator",
                [
                    'server_id' => $serverId,
                    'plan_id' => $planId,
                    'destination_id' => $destinationId,
                ]
            );
        });
    }
}
