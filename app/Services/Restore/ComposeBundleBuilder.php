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

    public function composeStagingDir(Backup $backup): string
    {
        return config('backup.staging_dir')."/{$backup->server_id}/{$backup->id}/compose";
    }

    /**
     * @return list<array{project: string, working_dir: string, files: list<string>, has_env: bool}>
     */
    public function describe(Backup $backup): array
    {
        $entries = $backup->manifest['compose_files'] ?? [];

        // Group raw entries by (project, working_dir), merging files union.
        $groups = [];
        foreach ($entries as $entry) {
            $project = $entry['project'] ?? 'unknown';
            $workingDir = $entry['working_dir'] ?? '';
            $key = $project."\x00".$workingDir;
            if (! isset($groups[$key])) {
                $groups[$key] = [
                    'project' => $project,
                    'working_dir' => $workingDir,
                    'paths' => [],
                ];
            }
            foreach (($entry['files'] ?? []) as $path) {
                $path = (string) $path;
                if (! in_array($path, $groups[$key]['paths'], true)) {
                    $groups[$key]['paths'][] = $path;
                }
            }
        }

        $result = [];
        foreach ($groups as $group) {
            $files = [];
            $hasEnv = false;
            $seenBasenames = [];
            foreach ($group['paths'] as $path) {
                $base = basename((string) $path);
                if ($base === '.env') {
                    $hasEnv = true;

                    continue;
                }
                if (in_array($base, $seenBasenames, true)) {
                    continue;
                }
                $seenBasenames[] = $base;
                $files[] = $base;
            }
            if ($files === [] && ! $hasEnv) {
                continue;
            }
            $result[] = [
                'project' => $group['project'],
                'working_dir' => $group['working_dir'],
                'files' => $files,
                'has_env' => $hasEnv,
            ];
        }

        return $result;
    }

    public function composeDirRestored(Restore $restore): bool
    {
        $composeDir = rtrim($this->composeStagingDir($restore->backup), '/');

        if (is_null($restore->include_paths)) {
            return $restore->restore_persistent === true;
        }

        foreach ($restore->include_paths as $path) {
            if ($path === '') {
                continue;
            }

            $root = rtrim($path, '/');

            if ($composeDir === $root || str_starts_with($composeDir, $root.'/')) {
                return true;
            }
        }

        return false;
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
        $env = $this->resticRepository->build($backup->repository)['env'];
        $hostPaths = $backup->server->storageItems->pluck('host_path')->filter()->values()->all();

        $snapshotId = (string) $backup->snapshot_id;
        $manifestEntries = $backup->manifest['compose_files'] ?? [];

        // Group raw entries by (project, working_dir), merging files union.
        $groups = [];
        foreach ($manifestEntries as $entry) {
            $project = $entry['project'] ?? 'unknown';
            $workingDir = $entry['working_dir'] ?? '';
            $key = $project."\x00".$workingDir;
            if (! isset($groups[$key])) {
                $groups[$key] = [
                    'project' => $project,
                    'working_dir' => $workingDir,
                    'paths' => [],
                ];
            }
            foreach (($entry['files'] ?? []) as $path) {
                $path = (string) $path;
                if (! in_array($path, $groups[$key]['paths'], true)) {
                    $groups[$key]['paths'][] = $path;
                }
            }
        }

        $result = [];
        foreach ($groups as $group) {
            $project = $group['project'];
            $workingDir = $group['working_dir'];
            $files = [];
            $resolvedEnv = null;
            $warnings = [];
            $seenCompose = [];

            // Derive the staged basename set for this group: the group's
            // non-.env file basenames plus '.env' when env is present.
            $stagedBasenames = [];
            $groupHasEnv = false;
            foreach ($group['paths'] as $p) {
                $base = basename((string) $p);
                if ($base === '.env') {
                    $groupHasEnv = true;

                    continue;
                }
                if (! in_array($base, $stagedBasenames, true)) {
                    $stagedBasenames[] = $base;
                }
            }
            if ($groupHasEnv && ! in_array('.env', $stagedBasenames, true)) {
                $stagedBasenames[] = '.env';
            }

            $rewriter = new RestoreComposeRewriter($restore->target_path, $hostPaths, $stagedBasenames);

            foreach ($group['paths'] as $path) {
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
                $entryWarnings = [];
                $files[] = [
                    'name' => $base,
                    'yaml' => $rewriter->rewrite($dumped, $entryWarnings),
                ];
                $warnings = array_merge($warnings, $entryWarnings);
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

    public function persistWarnings(Restore $restore): void
    {
        if (! $this->composeDirRestored($restore)) {
            $restore->update(['compose_warnings' => null]);
            $restore->refresh();

            return;
        }

        $entries = $this->build($restore);

        $projected = [];
        $hasWarnings = false;
        foreach ($entries as $entry) {
            $entryWarnings = $entry['warnings'];
            if ($entryWarnings !== []) {
                $hasWarnings = true;
            }
            $projected[] = [
                'project' => $entry['project'],
                'warnings' => $entryWarnings,
            ];
        }

        if (! $hasWarnings) {
            $restore->update(['compose_warnings' => null]);
            $restore->refresh();

            return;
        }

        $restore->update(['compose_warnings' => $projected]);
        $restore->refresh();
    }
}
