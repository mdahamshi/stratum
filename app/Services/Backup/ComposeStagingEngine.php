<?php

namespace App\Services\Backup;

use App\Contracts\CommandResult;
use App\Contracts\ServerExecutor;
use App\Models\Application;
use App\Models\Server;
use App\Support\ShellQuote;
use App\Support\StratumOwnedContainer;
use Illuminate\Support\Facades\Config;

/**
 * Stages compose project files into the backup snapshot staging directory.
 *
 * Mirrors DatabaseDumpEngine's seam: called from BackupRunner::run() after
 * DB dumps. For each compose project with non-null compose_config_files, reads
 * each listed file plus the working_dir's .env (when present) through
 * ServerExecutor::execute (cat; parse on Laravel side) and writes content
 * under backup.staging_dir/<server id>/<backup id>/compose/<project>/<file basename>.
 *
 * When BackupImageReferences is provided, pins captured image digests into
 * compose files before staging (never pins .env files).
 */
class ComposeStagingEngine
{
    public function __construct(
        protected ServerExecutor $executor,
    ) {}

    /**
     * Stage compose files for all applications on the server.
     *
     * @param  ?BackupImageReferences  $imageReferences  Optional captured image references for pinning digests into compose files
     * @return list<array{
     *     project: string,
     *     working_dir: string,
     *     files: list<string>,
     *     status: 'verified'|'failed',
     *     reason?: string
     * }>
     */
    public function runStaging(Server $server, int $backupId, string $stagingBaseDir, ?BackupImageReferences $imageReferences = null): array
    {
        $applications = Application::where('server_id', $server->getKey())
            ->whereNull('archived_at')
            ->whereNotNull('compose_config_files')
            ->whereJsonLength('compose_config_files', '>', 0)
            ->get();

        // Filter out applications excluded by backup exclusion resolver and any
        // legacy Application row that represents Stratum's own machinery.
        $exclusionResolver = new BackupExclusionResolver;
        $exclusionSet = $exclusionResolver->forServer($server);
        $applications = $applications->filter(function (Application $app) use ($exclusionSet): bool {
            if ($exclusionSet->excludes($app)) {
                return false;
            }

            $labels = is_array($app->metadata['labels'] ?? null) ? $app->metadata['labels'] : [];

            return ! StratumOwnedContainer::isOwned($labels, (string) $app->container_name, $app->compose_project);
        })->values();

        // Group applications by (compose_project, compose_working_dir)
        $groups = [];
        foreach ($applications as $app) {
            $project = $app->compose_project ?? 'unknown';
            $workingDir = $app->compose_working_dir ?? '';
            $key = $project."\x00".$workingDir;
            if (! isset($groups[$key])) {
                $groups[$key] = [
                    'project' => $project,
                    'working_dir' => $workingDir,
                    'config_files' => [],
                ];
            }
            /** @var list<string> $appConfigFiles */
            $appConfigFiles = $app->compose_config_files ?? [];
            foreach ($appConfigFiles as $configFile) {
                $groups[$key]['config_files'][] = $configFile;
            }
        }

        /** @var list<array{project: string, working_dir: string, files: list<string>, status: 'verified'|'failed', reason?: string}> $results */
        $results = [];

        // Create the base compose staging directory ONCE (even if no apps have compose data)
        $mkdirResult = $this->executor->execute($server, 'mkdir -p '.ShellQuote::quote($stagingBaseDir));
        if ($mkdirResult->failed()) {
            // If we can't create the base dir, all staging will fail
            foreach ($groups as $group) {
                $results[] = [
                    'project' => $group['project'],
                    'working_dir' => $group['working_dir'],
                    'files' => [],
                    'status' => 'failed',
                    'reason' => $this->stagingFailureReason('Failed to create base staging directory', $mkdirResult, $server),
                ];
            }

            return $results;
        }

        foreach ($groups as $group) {
            $result = $this->stageGroup($server, $backupId, $stagingBaseDir, $group['project'], $group['working_dir'], $group['config_files'], $imageReferences);
            $results[] = $result;
        }

        return $results;
    }

    /**
     * Stage compose files for a single compose project group.
     *
     * @param  list<string>  $configFiles
     * @return array{project: string, working_dir: string, files: list<string>, status: 'verified'|'failed', reason?: string}
     */
    private function stageGroup(
        Server $server,
        int $backupId,
        string $stagingBaseDir,
        string $project,
        string $workingDir,
        array $configFiles,
        ?BackupImageReferences $imageReferences = null,
    ): array {

        // Sanitize project name for filesystem safety
        $safeProject = $this->sanitizeProjectName($project);

        // Build the compose staging directory for this project (directly under stagingBaseDir)
        $composeStagingDir = "{$stagingBaseDir}/{$safeProject}";

        // Ensure project staging directory exists
        $mkdirResult = $this->executor->execute($server, 'mkdir -p '.ShellQuote::quote($composeStagingDir));
        if ($mkdirResult->failed()) {
            return [
                'project' => $project,
                'working_dir' => $workingDir,
                'files' => [],
                'status' => 'failed',
                'reason' => $this->stagingFailureReason('Failed to create staging directory', $mkdirResult, $server),
            ];
        }

        /** @var list<string> $stagedFiles */
        $stagedFiles = [];
        $allSucceeded = true;
        $failureReason = null;

        /** @var list<string> $seenSourcePaths */
        $seenSourcePaths = [];

        // Compute service digests for this project/working_dir group
        $serviceDigests = $imageReferences?->serviceDigests($project, $workingDir) ?? [];

        // Stage each compose config file
        foreach ($configFiles as $configFile) {
            $sourcePath = $this->resolveSourcePath($workingDir, $configFile);
            if (in_array($sourcePath, $seenSourcePaths, true)) {
                continue;
            }
            $seenSourcePaths[] = $sourcePath;
            $destPath = "{$composeStagingDir}/".basename($configFile);

            $stageResult = $this->stageFile($server, $sourcePath, $destPath, $serviceDigests, true);
            if ($stageResult['success']) {
                $stagedFiles[] = $destPath;
            } else {
                $allSucceeded = false;
                $failureReason = "Failed to read compose file {$configFile}: ".($stageResult['reason'] ?? 'unknown error');
                // Continue staging other files but mark overall as failed
            }
        }

        // Stage .env file if working_dir is set
        $envSourcePath = null;
        if ($workingDir !== '') {
            $envSourcePath = $workingDir.'/.env';
        }

        if ($envSourcePath !== null) {
            $envDestPath = "{$composeStagingDir}/.env";

            // Never pin .env files - pass empty array for serviceDigests
            $stageResult = $this->stageFile($server, $envSourcePath, $envDestPath, [], false);
            if ($stageResult['success']) {
                $stagedFiles[] = $envDestPath;
            } else {
                // .env is optional - don't fail the whole staging if .env is missing
                // Only fail if we couldn't read it due to an error other than not found
                $reason = $stageResult['reason'] ?? '';
                if (! str_contains($reason, 'No such file')) {
                    $allSucceeded = false;
                    $failureReason = "Failed to read .env file: {$reason}";
                }
            }
        }

        return [
            'project' => $project,
            'working_dir' => $workingDir,
            'files' => $stagedFiles,
            'status' => $allSucceeded ? 'verified' : 'failed',
            'reason' => $failureReason,
        ];
    }

    /**
     * Stage a single file from source to destination.
     *
     * @param  array<string, string>  $serviceDigests  Service name => digest reference (only for compose files, empty for .env)
     * @param  bool  $isComposeFile  Whether this is a compose file (vs .env)
     * @return array{success: bool, reason?: string}
     */
    private function stageFile(Server $server, string $sourcePath, string $destPath, array $serviceDigests, bool $isComposeFile): array
    {
        // First check if file exists
        $testResult = $this->executor->execute($server, 'test -f '.ShellQuote::quote($sourcePath).' && echo OK');

        // If test -f fails, try stat to classify the failure
        if ($testResult->failed() || trim($testResult->stdout) !== 'OK') {
            // Execute stat to determine if file exists but is unreadable
            $statResult = $this->executor->execute($server, 'stat '.ShellQuote::quote($sourcePath));

            // If stat shows "Permission denied" (in stdout or stderr), file exists but is unreadable -> try docker sidecar read
            $statOutput = $statResult->stdout.' '.$statResult->stderr;
            if (str_contains($statOutput, 'Permission denied')) {
                $sidecarResult = $this->readViaDockerSidecar($server, $sourcePath);
                if ($sidecarResult['success'] && isset($sidecarResult['content'])) {
                    // Stage the content from sidecar read
                    return $this->writeAndVerify($server, $sidecarResult['content'], $destPath, $serviceDigests, $isComposeFile);
                }

                // Sidecar also failed - fail with combined reason
                return [
                    'success' => false,
                    'reason' => 'unreadable directly and via docker sidecar: '.($sidecarResult['reason'] ?? 'unknown error'),
                ];
            }

            // stat didn't show permission denied (or stat itself failed) -> file is absent
            return [
                'success' => false,
                'reason' => 'No such file or directory',
            ];
        }

        // Happy path: file is readable directly
        $catResult = $this->executor->execute($server, 'cat '.ShellQuote::quote($sourcePath));

        if ($catResult->failed()) {
            // If cat fails with a permission error, try the docker sidecar read
            $isPermissionDenied = $catResult->exitCode === 13
                || str_contains($catResult->stderr, 'Permission denied');

            if ($isPermissionDenied) {
                $sidecarResult = $this->readViaDockerSidecar($server, $sourcePath);
                if ($sidecarResult['success'] && isset($sidecarResult['content'])) {
                    return $this->writeAndVerify($server, $sidecarResult['content'], $destPath, $serviceDigests, $isComposeFile);
                }

                return [
                    'success' => false,
                    'reason' => 'unreadable directly and via docker sidecar: '.($sidecarResult['reason'] ?? 'unknown error'),
                ];
            }

            return [
                'success' => false,
                'reason' => $catResult->stderr ?: 'Failed to read file',
            ];
        }

        // Write to destination using base64 to avoid shell escaping issues
        $content = $catResult->stdout;

        return $this->writeAndVerify($server, $content, $destPath, $serviceDigests, $isComposeFile);
    }

    /**
     * Read a file via docker sidecar using the restic image.
     *
     * @return array{success: bool, content?: string, reason?: string}
     */
    private function readViaDockerSidecar(Server $server, string $sourcePath): array
    {
        $parentDir = dirname($sourcePath);
        $basename = basename($sourcePath);
        $resticImage = Config::get('backup.restic_image', 'restic/restic:0.19.1');

        // docker run --rm --entrypoint cat -v <parentDir>:/src:ro <image> /src/<basename>
        $command = 'docker run --rm --entrypoint cat -v '.ShellQuote::quote($parentDir).':/src:ro '.ShellQuote::quote($resticImage).' /src/'.ShellQuote::quote($basename);

        $result = $this->executor->execute($server, $command);

        if ($result->failed()) {
            return [
                'success' => false,
                'reason' => $result->stderr ?: 'docker sidecar read failed',
            ];
        }

        return [
            'success' => true,
            'content' => $result->stdout,
        ];
    }

    /**
     * Write content to destination and verify.
     *
     * @param  array<string, string>  $serviceDigests  Service name => digest reference
     * @param  bool  $isComposeFile  Whether this is a compose file (vs .env)
     * @return array{success: bool, reason?: string}
     */
    private function writeAndVerify(Server $server, string $content, string $destPath, array $serviceDigests = [], bool $isComposeFile = false): array
    {
        // Apply image pinning for compose files with service digests
        if ($isComposeFile && ! empty($serviceDigests)) {
            $pinner = new ComposeImagePinner;
            $content = $pinner->pin($content, $serviceDigests);
        }

        // Write to destination using base64 to avoid shell escaping issues
        $encodedContent = base64_encode($content);
        $writeResult = $this->executor->execute($server, 'echo '.ShellQuote::quote($encodedContent).' | base64 -d > '.ShellQuote::quote($destPath));

        if ($writeResult->failed()) {
            return [
                'success' => false,
                'reason' => $writeResult->stderr ?: 'Failed to write file',
            ];
        }

        // Verify write
        $verifyResult = $this->executor->execute($server, 'test -f '.ShellQuote::quote($destPath).' && echo OK');
        if ($verifyResult->failed() || trim($verifyResult->stdout) !== 'OK') {
            return [
                'success' => false,
                'reason' => 'File not created at destination',
            ];
        }

        return ['success' => true];
    }

    /**
     * Build the failure reason for a failed mkdir of the staging tree.
     *
     * Returns `{prefix}: {stderr}` unchanged unless the stderr contains
     * "Permission denied", in which case a remediation hint naming the
     * ssh user and configured staging base is appended.
     */
    private function stagingFailureReason(string $prefix, CommandResult $result, Server $server): string
    {
        $reason = "{$prefix}: {$result->stderr}";

        if (str_contains($result->stderr, 'Permission denied')) {
            $sshUser = $server->ssh_user;
            $base = Config::get('backup.staging_dir');
            $reason .= " The target host's staging tree is not writable by {$sshUser}; fix it as root and retry: sudo chown -R {$sshUser} {$base} (or remove the transient tree: sudo rm -rf {$base}).";
        }

        return $reason;
    }

    /**
     * Resolve the full source path for a config file.
     *
     * If the config file is an absolute path, use it as-is.
     * Otherwise, resolve it relative to the working directory.
     */
    private function resolveSourcePath(string $workingDir, string $configFile): string
    {
        if (str_starts_with($configFile, '/')) {
            return $configFile;
        }

        return $workingDir !== '' ? $workingDir.'/'.$configFile : $configFile;
    }

    /**
     * Sanitize project name for filesystem safety.
     *
     * Docker compose project names can contain characters that are
     * problematic for filesystems. Replace with safe characters.
     */
    private function sanitizeProjectName(string $project): string
    {
        // Replace any non-alphanumeric, dash, underscore with dash
        $safe = preg_replace('/[^a-zA-Z0-9_.-]/', '-', $project);

        // Collapse multiple dashes
        $safe = preg_replace('/-+/', '-', $safe);

        // Trim dashes from ends
        $safe = trim($safe, '-');

        // Fallback if empty
        return $safe !== '' ? $safe : 'unknown';
    }
}
