<?php

namespace App\Services\Backup;

use App\Models\BackupDestination;
use App\Models\BackupRepository;
use App\Models\Server;

class RecoveryKitBuilder
{
    /**
     * @return array<string, mixed>
     */
    public function forServer(Server $server): array
    {
        $repositories = BackupRepository::with('destination')
            ->where('server_id', $server->id)
            ->get();

        return [
            'generated_at' => now()->toIso8601String(),
            'scope' => [
                'type' => 'server',
                'id' => $server->id,
                'name' => $server->name,
            ],
            'repositories' => $repositories->map(
                fn (BackupRepository $repository): array => $this->repositoryEntry($repository, $repository->destination, $repository->server ?? $server)
            )->all(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function forDestination(BackupDestination $destination): array
    {
        $repositories = $destination->repositories()->with('server')->get();

        return [
            'generated_at' => now()->toIso8601String(),
            'scope' => [
                'type' => 'destination',
                'id' => $destination->id,
                'name' => $destination->name,
            ],
            'repositories' => $repositories->map(
                fn (BackupRepository $repository): array => $this->repositoryEntry($repository, $destination, $repository->server)
            )->all(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function repositoryEntry(BackupRepository $repository, ?BackupDestination $destination, ?Server $server): array
    {
        return [
            'name' => $destination?->name,
            'driver' => $destination?->driver,
            'endpoint' => $destination?->endpoint,
            'bucket' => $destination?->bucket,
            'region' => $destination?->region,
            'access_key' => $destination?->access_key,
            'secret_key' => $destination?->secret_key,
            'path' => $repository->path,
            'repository_password' => $repository->repository_password,
            'keep_daily' => $repository->keep_daily,
            'keep_weekly' => $repository->keep_weekly,
            'keep_monthly' => $repository->keep_monthly,
            'server_id' => $server?->id,
            'server_name' => $server?->name,
            'server' => [
                'id' => $server?->id,
                'name' => $server?->name,
            ],
        ];
    }
}
