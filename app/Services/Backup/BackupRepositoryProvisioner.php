<?php

namespace App\Services\Backup;

use App\Models\BackupDestination;
use App\Models\BackupRepository;
use App\Models\Server;
use Illuminate\Support\Str;

class BackupRepositoryProvisioner
{
    public function pathFor(Server $server, BackupDestination $destination): string
    {
        $prefix = trim((string) $destination->path_prefix, '/');

        if ($prefix === '') {
            return 'server-'.$server->getKey();
        }

        return $prefix.'/server-'.$server->getKey();
    }

    public function forServerAndDestination(Server $server, BackupDestination $destination): BackupRepository
    {
        $repository = BackupRepository::withTrashed()->firstOrCreate(
            [
                'backup_destination_id' => $destination->getKey(),
                'server_id' => $server->getKey(),
            ],
            [
                'path' => $this->pathFor($server, $destination),
                'driver' => $destination->driver,
                'endpoint' => $destination->endpoint,
                'bucket' => $destination->bucket,
                'region' => $destination->region,
                'repository_password' => Str::password(48),
                'keep_daily' => $destination->keep_daily ?? 7,
                'keep_weekly' => $destination->keep_weekly ?? 4,
                'keep_monthly' => $destination->keep_monthly ?? 12,
            ],
        );

        if ($repository->trashed()) {
            $repository->restore();
        }

        return $repository;
    }
}
