<?php

namespace App\Services\Backup;

use App\Contracts\ServerExecutor;
use App\Models\Application;
use App\Models\Server;
use App\Support\ShellQuote;
use Illuminate\Support\Facades\Config;

/**
 * Stages compose project files into the backup snapshot staging directory.
 *
 * Mirrors DatabaseDumpEngine's seam: called from BackupRunner::run() after
 * DB dumps. For each Application with non-null compose_config_files, reads
 * each listed file plus the working_dir's .env (when present) through
 * ServerExecutor::execute (cat; parse on Laravel side) and writes content
 * under backup.staging_dir/<server id>/<backup id>/compose/<project>/<file basename>.
 */
class ComposeStagingEngine
{
    public function __construct(
        protected ServerExecutor $executor,
    ) {}

    /**
     * Stage compose files for all applications on the server.
     *
     * @return list<array{
     *     project: string,
     *     working_dir: string,
     *     files: list<string>,
     *     status: 'verified'|'failed',
     *     reason?: string
     * }>
     */
    public function runStaging(Server $server, int $backupId, string $stagingBaseDir): array
    {
        $applications = Application::where('server_id', $server->getKey())
            ->whereNotNull('compose_config_files')
            ->whereRaw("compose_config_files::jsonb != '[]'::jsonb")
            ->get();

        /** @var list<array{project: string, working_dir: string, files: list<string>, status: 'verified'|'failed', reason?: string}> $results */
        $results = [];

        // Create the base compose staging directory ONCE (even if no apps have compose data)
        $mkdirResult = $this->executor->execute($server, 'mkdir -p '.ShellQuote::quote($stagingBaseDir));
        if ($mkdirResult->failed()) {
            // If we can't create the base dir, all staging will fail
            foreach ($applications as $app) {
                $results[] = [
                    'project' => $app->compose_project ?? 'unknown',
                    'working_dir' => $app->compose_working_dir ?? '',
                    'files' => [],
                    'status' => 'failed',
                    'reason' => "Failed to create base staging directory: {$mkdirResult->stderr}",
                ];
            }

            return $results;
        }

        foreach ($applications as $app) {
            $result = $this->stageApplication($server, $backupId, $stagingBaseDir, $app);
            $results[] = $result;
        }

        return $results;
    }

    /**
     * Stage compose files for a single application.
     *
     * @return array{project: string, working_dir: string, files: list<string>, status: 'verified'|'failed', reason?: string}
     */
    private function stageApplication(
        Server $server,
        int $backupId,
        string $stagingBaseDir,
        Application $app,
    ): array {
        $project = $app->compose_project ?? 'unknown';
        $workingDir = $app->compose_working_dir ?? '';
        /** @var list<string> $configFiles */
        $configFiles = $app->compose_config_files ?? [];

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
                'reason' => "Failed to create staging directory: {$mkdirResult->stderr}",
            ];
        }

        /** @var list<string> $stagedFiles */
        $stagedFiles = [];
        $allSucceeded = true;
        $failureReason = null;

        // Stage each compose config file
        foreach ($configFiles as $configFile) {
            $sourcePath = $this->resolveSourcePath($workingDir, $configFile);
            $destPath = "{$composeStagingDir}/".basename($configFile);

            $stageResult = $this->stageFile($server, $sourcePath, $destPath);
            if ($stageResult['success']) {
                $stagedFiles[] = $destPath;
            } else {
                $allSucceeded = false;
                $failureReason = "Failed to read compose file {$configFile}: ".($stageResult['reason'] ?? 'unknown error');
                // Continue staging other files but mark overall as failed
            }
        }

        // Stage .env file if working_dir is set and .env exists
        if ($workingDir !== '') {
            $envSourcePath = $workingDir.'/.env';
            $envDestPath = "{$composeStagingDir}/.env";

            $stageResult = $this->stageFile($server, $envSourcePath, $envDestPath);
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
     * @return array{success: bool, reason?: string}
     */
    private function stageFile(Server $server, string $sourcePath, string $destPath): array
    {
        // First check if file exists
        $testResult = $this->executor->execute($server, 'test -f '.ShellQuote::quote($sourcePath).' && echo OK');

        if ($testResult->failed() || trim($testResult->stdout) !== 'OK') {
            return [
                'success' => false,
                'reason' => 'No such file or directory',
            ];
        }

        // Read file content
        $catResult = $this->executor->execute($server, 'cat '.ShellQuote::quote($sourcePath));

        if ($catResult->failed()) {
            return [
                'success' => false,
                'reason' => $catResult->stderr ?: 'Failed to read file',
            ];
        }

        // Write to destination using base64 to avoid shell escaping issues
        $content = $catResult->stdout;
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
