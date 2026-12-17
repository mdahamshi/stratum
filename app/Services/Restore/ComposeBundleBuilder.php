<?php

namespace App\Services\Restore;

use App\Models\Backup;
use App\Models\Restore;
use App\Services\Backup\ResticRepository;
use App\Services\Backup\ResticWrapper;
use App\Services\Shared\StagedBasenames;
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

        return $this->groupManifestEntries(is_array($entries) ? $entries : []);
    }

    /**
     * @param  array<mixed, mixed>  $entries
     * @return list<array{project: string, working_dir: string, files: list<string>, has_env: bool}>
     */
    private function groupManifestEntries(array $entries): array
    {
        // Group raw entries by (project, working_dir), merging files union.
        $groups = [];
        foreach ($entries as $entry) {
            if (! is_array($entry)) {
                continue;
            }

            $project = is_string($entry['project'] ?? null) ? $entry['project'] : 'unknown';
            $workingDir = is_string($entry['working_dir'] ?? null) ? $entry['working_dir'] : '';
            $key = $project."\x00".$workingDir;
            if (! isset($groups[$key])) {
                $groups[$key] = [
                    'project' => $project,
                    'working_dir' => $workingDir,
                    'paths' => [],
                ];
            }

            $entryFiles = $entry['files'] ?? [];
            if (! is_array($entryFiles)) {
                continue;
            }

            foreach ($entryFiles as $path) {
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

    /**
     * @return list<array{project: string, working_dir: string, files: list<string>, has_env: bool}>
     */
    public function coveredComposeEntries(Restore $restore): array
    {
        return $this->groupManifestEntries($this->coveredManifestEntries($restore));
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function coveredManifestEntries(Restore $restore): array
    {
        $backup = $restore->backup;
        $entries = $backup->manifest['compose_files'] ?? [];

        if (! is_array($entries)) {
            return [];
        }

        if (is_null($restore->include_paths)) {
            if (! $restore->restore_persistent) {
                return [];
            }

            $included = [];
            foreach ($entries as $entry) {
                if (! is_array($entry)) {
                    continue;
                }

                $status = $entry['status'] ?? 'ok';
                if (is_string($status) && $status === 'failed') {
                    continue;
                }

                $included[] = $entry;
            }

            return $included;
        }

        $includePaths = $restore->include_paths;

        // Whole-directory route: any include path that is ancestor-or-equal of
        // the compose staging dir covers every non-failed entry (the old
        // composeDirRestored() contract, kept as an OR beside per-file coverage).
        $stagingDir = rtrim($this->composeStagingDir($backup), '/');
        $wholeDirCovered = false;
        foreach ($includePaths as $includePath) {
            if ($includePath === '') {
                continue;
            }

            $root = rtrim($includePath, '/');
            if ($stagingDir === $root || str_starts_with($stagingDir, $root.'/')) {
                $wholeDirCovered = true;

                break;
            }
        }

        $included = [];
        foreach ($entries as $entry) {
            if (! is_array($entry)) {
                continue;
            }

            $status = $entry['status'] ?? 'ok';
            if (is_string($status) && $status === 'failed') {
                continue;
            }

            if ($wholeDirCovered) {
                $included[] = $entry;

                continue;
            }

            $files = $entry['files'] ?? [];
            if (! is_array($files)) {
                continue;
            }

            $allCovered = true;
            foreach ($files as $file) {
                if (! is_string($file) || $file === '') {
                    $allCovered = false;

                    break;
                }

                if (! $this->pathCoveredByIncludes($file, $includePaths)) {
                    $allCovered = false;

                    break;
                }
            }

            if (! $allCovered) {
                continue;
            }

            $included[] = $entry;
        }

        return $included;
    }

    /**
     * @param  list<mixed>  $includePaths
     */
    private function pathCoveredByIncludes(string $path, array $includePaths): bool
    {
        foreach ($includePaths as $includePath) {
            if (! is_string($includePath) || $includePath === '') {
                continue;
            }

            $root = rtrim($includePath, '/');
            if ($path === $root || str_starts_with($path, $root.'/')) {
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
        $manifestEntries = $this->coveredManifestEntries($restore);

        // Group raw entries by (project, working_dir), merging files union.
        $groups = [];
        foreach ($manifestEntries as $entry) {
            $project = is_string($entry['project'] ?? null) ? $entry['project'] : 'unknown';
            $workingDir = is_string($entry['working_dir'] ?? null) ? $entry['working_dir'] : '';
            $key = $project."\x00".$workingDir;
            if (! isset($groups[$key])) {
                $groups[$key] = [
                    'project' => $project,
                    'working_dir' => $workingDir,
                    'paths' => [],
                ];
            }
            $files = $entry['files'] ?? [];
            if (! is_array($files)) {
                continue;
            }
            foreach ($files as $path) {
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

            // Derive the staged basename set for this group from the raw
            // snapshot paths (single statement of the invariant).
            $stagedBasenames = StagedBasenames::deriveFromPaths($group['paths']);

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
        $coveredEntries = $this->coveredComposeEntries($restore);

        if ($coveredEntries === []) {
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
