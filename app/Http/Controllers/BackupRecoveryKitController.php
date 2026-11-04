<?php

namespace App\Http\Controllers;

use App\Enums\AuditAction;
use App\Enums\AuditResult;
use App\Models\BackupDestination;
use App\Models\Server;
use App\Services\AuditLogger;
use App\Services\Backup\RecoveryKitBuilder;
use App\Support\LocalTime;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\HttpFoundation\StreamedResponse;

class BackupRecoveryKitController
{
    public function server(Server $server, RecoveryKitBuilder $builder, AuditLogger $audit): StreamedResponse
    {
        Gate::authorize('view', $server);

        $kit = $builder->forServer($server);

        return $this->streamKit($kit, Server::class, $server->id, $server->name, $audit);
    }

    public function destination(BackupDestination $destination, RecoveryKitBuilder $builder, AuditLogger $audit): StreamedResponse
    {
        Gate::authorize('view', $destination);

        $kit = $builder->forDestination($destination);

        return $this->streamKit($kit, BackupDestination::class, $destination->id, $destination->name, $audit);
    }

    /**
     * @param  array<string, mixed>  $kit
     */
    private function streamKit(array $kit, string $subjectClass, int $subjectId, string $subjectLabel, AuditLogger $audit): StreamedResponse
    {
        $audit->record(
            AuditAction::RECOVERY_KIT_DOWNLOAD,
            AuditResult::SUCCESS,
            $subjectClass,
            $subjectId,
            $subjectLabel,
            ['repository_count' => count($kit['repositories'])],
        );

        return response()->streamDownload(
            fn () => print json_encode($kit, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
            'storvanta-recovery-kit-'.$kit['scope']['type'].'-'.$kit['scope']['id'].'-'.LocalTime::format(now(), 'Y-m-d').'.json',
            [
                'Content-Type' => 'application/json',
                'Cache-Control' => 'no-store, no-cache, must-revalidate',
                'Pragma' => 'no-cache',
            ],
        );
    }
}
