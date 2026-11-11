<?php

namespace App\Services\Deploy;

/**
 * Represents a compose file entry in a backup manifest.
 */
final class ManifestComposeFile
{
    /**
     * @param  string|null  $project  The Docker Compose project name
     * @param  string|null  $status  The status of the compose file processing (e.g., 'ok', 'failed')
     * @param  string|null  $workingDir  The working directory of the compose project
     * @param  array<string, mixed>|null  $files  The list of compose files
     */
    public function __construct(
        public readonly ?string $project = null,
        public readonly ?string $status = null,
        public readonly ?string $workingDir = null,
        public readonly ?array $files = null,
    ) {}
}
