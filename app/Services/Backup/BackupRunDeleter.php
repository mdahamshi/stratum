<?php

namespace App\Services\Backup;

use App\Enums\AuditAction;
use App\Enums\AuditResult;
use App\Enums\BackupStatus;
use App\Enums\RestoreStatus;
use App\Models\Backup;
use App\Services\AuditLogger;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class BackupRunDeleter
{
    public function __construct(
        protected AuditLogger $audit,
        protected ResticWrapper $restic,
        protected ResticRepository $repository,
    ) {}

    public function delete(Backup $backup): void
    {
        if ($this->isInFlight($backup)) {
            throw new RuntimeException('Cannot delete an in-flight backup run.');
        }

        if ($backup->restores()->whereIn('status', [RestoreStatus::QUEUED->value, RestoreStatus::RUNNING->value])->exists()) {
            throw new RuntimeException('Cannot delete a run while one of its restores is queued or running.');
        }

        $serverId = $backup->server_id;
        $snapshotId = $backup->snapshot_id;
        $backupId = $backup->id;

        if ($backup->snapshot_id !== null) {
            $this->restic->forgetSnapshot($backup->server, $this->repository->build($backup->repository->destination, $backup->repository)['env'], $backup->snapshot_id);
        }

        DB::transaction(function () use ($backup, $backupId, $serverId, $snapshotId): void {
            $restoreCount = $backup->restores()->count();

            $backup->restores()->delete();

            $backup->delete();

            $this->audit->record(
                AuditAction::BACKUP_RUN,
                AuditResult::SUCCESS,
                Backup::class,
                $backupId,
                "Backup run #{$backupId}",
                [
                    'server_id' => $serverId,
                    'snapshot_id' => $snapshotId,
                    'restore_count' => $restoreCount,
                    'snapshot_forgotten' => $snapshotId !== null,
                ]
            );
        });
    }

    public function deleteRecordOnly(Backup $backup): void
    {
        if ($this->isInFlight($backup)) {
            throw new RuntimeException('Cannot delete an in-flight backup run.');
        }

        $serverId = $backup->server_id;
        $snapshotId = $backup->snapshot_id;
        $backupId = $backup->id;

        DB::transaction(function () use ($backup, $backupId, $serverId, $snapshotId): void {
            $restoreCount = $backup->restores()->count();

            $backup->restores()->delete();

            $backup->delete();

            $this->audit->record(
                AuditAction::BACKUP_RUN,
                AuditResult::SUCCESS,
                Backup::class,
                $backupId,
                "Backup run #{$backupId}",
                [
                    'server_id' => $serverId,
                    'snapshot_id' => $snapshotId,
                    'restore_count' => $restoreCount,
                    'snapshot_forgotten' => false,
                ]
            );
        });
    }

    private function isInFlight(Backup $backup): bool
    {
        return $backup->status === BackupStatus::QUEUED
            || $backup->status === BackupStatus::RUNNING;
    }
}
