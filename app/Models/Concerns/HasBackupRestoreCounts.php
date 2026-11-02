<?php

namespace App\Models\Concerns;

use App\Models\Restore;

trait HasBackupRestoreCounts
{
    /**
     * @return array{backups: int, restores: int}
     */
    public function backupRestoreCounts(): array
    {
        return [
            'backups' => $this->backups()->count(),
            'restores' => Restore::query()->whereIn('backup_id', $this->backups()->select($this->backups()->getModel()->getQualifiedKeyName()))->count(),
        ];
    }
}
