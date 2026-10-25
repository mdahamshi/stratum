<?php

namespace App\Services\Restore;

use App\Models\Backup;
use App\Models\Restore;
use App\Services\Backup\ResticRepository;
use App\Services\Backup\ResticWrapper;
use InvalidArgumentException;

class ComposeBundleBuilder
{
    public function __construct(
        private readonly ResticRepository $resticRepository,
        private readonly ResticWrapper $resticWrapper,
    ) {}

    /**
     * @return list<array{project: string, working_dir: string, files: list<string>, has_env: bool}>
     */
    public function describe(Backup $backup): array
    {
        $entries = $backup->manifest['compose_files'] ?? [];
        $result = [];
        foreach ($entries as $entry) {
            $project = $entry['project'] ?? 'unknown';
            $workingDir = $entry['working_dir'] ?? '';
            $files = [];
            $hasEnv = false;
            foreach (($entry['files'] ?? []) as $path) {
                $base = basename((string) $path);
                if ($base === '.env') {
                    $hasEnv = true;

                    continue;
                }
                $files[] = $base;
            }
            if ($files === [] && ! $hasEnv) {
                continue;
            }
            $result[] = [
                'project' => $project,
                'working_dir' => $workingDir,
                'files' => $files,
                'has_env' => $hasEnv,
            ];
        }

        return $result;
    }

    /**
     * @return list<array{project: string, working_dir: string, files: list<array{name: string, yaml: string}>, env: ?string, warnings: list<string>}>
     */
    public function build(Restore $restore): array
    {
        if ($restore->target_path === null || $restore->target_path === '') {
            throw new InvalidArgumentException('restore has no target path');
        }

        $executionHost = $restore->target_server_id !== null
            ? $restore->targetServer
            : $restore->server;

        if ($restore->target_server_id !== null && $executionHost === null) {
            throw new InvalidArgumentException('target server no longer exists');
        }

        $backup = $restore->backup;
        $env = $this->resticRepository->build($backup->destination)['env'];
        $hostPaths = $backup->server->storageItems->pluck('host_path')->filter()->values()->all();
        $rewriter = new RestoreComposeRewriter($restore->target_path, $hostPaths);

        $snapshotId = (string) $backup->snapshot_id;
        $manifestEntries = $backup->manifest['compose_files'] ?? [];

        $result = [];
        foreach ($manifestEntries as $entry) {
            $project = $entry['project'] ?? 'unknown';
            $workingDir = $entry['working_dir'] ?? '';
            $files = [];
            $resolvedEnv = null;
            $warnings = [];
            $seenCompose = [];
            foreach (($entry['files'] ?? []) as $path) {
                $path = (string) $path;
                $base = basename($path);
                $dumped = $this->resticWrapper->dump($executionHost, $snapshotId, $path, $env);
                if ($base === '.env') {
                    if ($resolvedEnv === null) {
                        $resolvedEnv = $dumped;
                    } else {
                        $warnings[] = "duplicate .env ignored: {$path}";
                    }

                    continue;
                }
                if (in_array($base, $seenCompose, true)) {
                    $warnings[] = "duplicate compose file ignored: {$base}";

                    continue;
                }
                $seenCompose[] = $base;
                $files[] = [
                    'name' => $base,
                    'yaml' => $rewriter->rewrite($dumped),
                ];
            }
            $result[] = [
                'project' => $project,
                'working_dir' => $workingDir,
                'files' => $files,
                'env' => $resolvedEnv,
                'warnings' => $warnings,
            ];
        }

        return $result;
    }
}
