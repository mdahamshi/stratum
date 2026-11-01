<?php

namespace App\Http\Controllers;

use App\Enums\AuditAction;
use App\Enums\AuditResult;
use App\Models\BackupDestination;
use App\Models\Server;
use App\Services\AuditLogger;
use App\Services\Backup\RecoveryKitBuilder;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\HttpFoundation\StreamedResponse;

class BackupRecoveryKitController
{
    public function server(Server $server, RecoveryKitBuilder $builder, AuditLogger $audit): StreamedResponse
    {
        Gate::authorize('view', $server);

        $kit = $builder->forServer($server);

        $audit->record(
            AuditAction::RECOVERY_KIT_DOWNLOAD,
            AuditResult::SUCCESS,
            Server::class,
            $server->id,
            $server->name,
            ['repository_count' => count($kit['repositories'])],
        );

        return response()->streamDownload(
            fn () => print json_encode($kit, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
            'storvanta-recovery-kit-'.$kit['scope']['type'].'-'.$kit['scope']['id'].'-'.now()->format('Y-m-d').'.json',
            [
                'Content-Type' => 'application/json',
                'Cache-Control' => 'no-store, no-cache, must-revalidate',
                'Pragma' => 'no-cache',
            ],
        );
    }

    public function destination(BackupDestination $destination, RecoveryKitBuilder $builder, AuditLogger $audit): StreamedResponse
    {
        Gate::authorize('view', $destination);

        $kit = $builder->forDestination($destination);

        $audit->record(
            AuditAction::RECOVERY_KIT_DOWNLOAD,
            AuditResult::SUCCESS,
            BackupDestination::class,
            $destination->id,
            $destination->name,
            ['repository_count' => count($kit['repositories'])],
        );

        return response()->streamDownload(
            fn () => print json_encode($kit, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
            'storvanta-recovery-kit-'.$kit['scope']['type'].'-'.$kit['scope']['id'].'-'.now()->format('Y-m-d').'.json',
            [
                'Content-Type' => 'application/json',
                'Cache-Control' => 'no-store, no-cache, must-revalidate',
                'Pragma' => 'no-cache',
            ],
        );
    }
}
