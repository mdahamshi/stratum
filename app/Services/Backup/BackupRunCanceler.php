<?php

namespace App\Services\Backup;

use App\Contracts\ServerExecutor;
use App\Enums\AuditAction;
use App\Enums\AuditResult;
use App\Enums\BackupStatus;
use App\Models\Backup;
use App\Models\Server;
use App\Services\AuditLogger;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class BackupRunCanceler
{
    public function __construct(
        protected AuditLogger $audit,
        protected ServerExecutor $executor,
    ) {}

    public function cancel(Backup $backup): void
    {
        if ($backup->status === BackupStatus::QUEUED) {
            $this->cancelQueued($backup);

            return;
        }

        if ($backup->status === BackupStatus::RUNNING) {
            $this->cancelRunning($backup);

            return;
        }

        throw new RuntimeException('Only a QUEUED or RUNNING backup run can be canceled.');
    }

    private function cancelQueued(Backup $backup): void
    {
        $backupId = $backup->id;
        $serverId = $backup->server_id;
        $planId = $backup->plan_id;
        $repositoryId = $backup->repository_id;

        DB::transaction(function () use ($backup, $backupId, $serverId, $planId, $repositoryId): void {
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
                    'repository_id' => $repositoryId,
                ]
            );
        });
    }

    private function cancelRunning(Backup $backup): void
    {
        $backupId = $backup->id;
        $serverId = $backup->server_id;
        $planId = $backup->plan_id;
        $repositoryId = $backup->repository_id;

        // Mark CANCELED before killing the container so the runner's exit
        // handling observes CANCELED first and does not overwrite the row.
        DB::transaction(function () use ($backup, $backupId, $serverId, $planId, $repositoryId): void {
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
                    'repository_id' => $repositoryId,
                ]
            );
        });

        $server = $backup->server;
        if (! $server instanceof Server) {
            $server = Server::find($backup->server_id);
        }

        if ($server instanceof Server) {
            $containerName = "stratum-restic-{$backup->server_id}-{$backup->id}";
            try {
                $this->executor->execute($server, "docker kill {$containerName} 2>/dev/null || true");
            } catch (\Throwable) {
                // Best effort only
            }
            try {
                $this->executor->disconnect($server);
            } catch (\Throwable) {
                // Best effort only
            }
        }
    }
}
