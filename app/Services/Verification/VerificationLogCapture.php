<?php

namespace App\Services\Verification;

use App\Contracts\ServerExecutor;
use App\Models\Server;
use App\Services\Deploy\ComposeCommandBuilder;
use App\Support\CommandRedactor;
use App\Support\ShellQuote;

/**
 * Captures and redacts logs from containers and compose services on restore-test failure.
 *
 * Runs the exact commands specified in the task:
 *   - captureContainer: `docker logs --tail 200 <container> 2>&1`
 *   - captureService:   `docker compose logs --tail 200 <service>` via ComposeCommandBuilder
 *
 * Returned text is capped at 16 KiB (keeping the tail) and redacted for:
 *   - Keys matching /(PASSWORD|SECRET|TOKEN|KEY|DATABASE_URL)/i
 *   - URL userinfo (user:pass@host)
 *
 * Returns an empty string on any executor failure.
 */
final class VerificationLogCapture
{
    public function __construct(
        protected ServerExecutor $executor,
    ) {}

    /**
     * Capture the last 200 lines of a container's logs.
     *
     * @return string Capped and redacted log tail, or empty string on failure.
     */
    public function captureContainer(Server $server, string $containerName): string
    {
        $command = 'docker logs --tail 200 '.ShellQuote::quote($containerName).' 2>&1';

        try {
            $result = $this->executor->execute($server, $command);
        } catch (\Throwable) {
            return '';
        }

        if ($result->failed()) {
            return '';
        }

        return $this->processOutput($result->stdout);
    }

    /**
     * Capture the last 200 lines of a compose service's logs.
     *
     * @param  array{
     *     slug: string,
     *     deploy_path: string,
     *     compose_dir: string,
     *     files: list<array{destination: string}>,
     *     env: array{destination: string}|null,
     *     volumes: list<mixed>,
     *     databases: list<mixed>,
     *     verification?: bool,
     * }  $project
     * @return string Capped and redacted log tail, or empty string on failure.
     */
    public function captureService(Server $server, array $project, string $service): string
    {
        $compose = new ComposeCommandBuilder;
        $command = $compose->build($project, 'logs --tail 200 '.ShellQuote::quote($service));

        try {
            $result = $this->executor->execute($server, $command);
        } catch (\Throwable) {
            return '';
        }

        if ($result->failed()) {
            return '';
        }

        return $this->processOutput($result->stdout);
    }

    /**
     * Process raw output: redact secrets, cap at 16 KiB keeping the tail.
     */
    private function processOutput(string $output): string
    {
        // First redact credential-like values
        $redacted = $this->redactSecrets($output);

        // Then cap at 16 KiB, keeping the tail
        // Account for the "..." prefix (3 bytes) so total is <= 16 KiB
        $maxBytes = 16 * 1024;
        $length = strlen($redacted);

        if ($length <= $maxBytes) {
            return $redacted;
        }

        return '...'.substr($redacted, -($maxBytes - 3));
    }

    /**
     * Redact secret-like values from output.
     *
     * Redacts:
     *   - Keys matching PASSWORD|SECRET|TOKEN|KEY|DATABASE_URL (case-insensitive)
     *   - URL userinfo (user:pass@host) - both user and password are masked
     *
     * Order matters: URL userinfo is redacted first, then key=value pairs.
     * For key=value pairs with secret keys, if the value already contains
     * redacted userinfo (from the URL pass), we preserve the URL structure
     * and only redact the userinfo; otherwise we redact the entire value.
     */
    private function redactSecrets(string $output): string
    {
        // Step 1: Redact URL userinfo: scheme://user:pass@host -> scheme://***:***@host
        // Match the scheme://user:pass@host part and replace user:pass with ***:***
        $redacted = preg_replace_callback(
            '/([a-zA-Z][a-zA-Z0-9+.-]*:\/\/)[^:\s]+:[^@\s]+@([^\s\/]+)/',
            function (array $matches): string {
                return $matches[1].'***:***@'.$matches[2];
            },
            $output
        );

        // Also handle URLs without scheme prefix (just user:pass@host)
        $redacted = preg_replace_callback(
            '/(?<![\w-])([^:\s]+):([^@\s]+)@([a-zA-Z0-9.-]+\.[a-zA-Z]{2,})(?=[\s\/]|$)/',
            function (array $matches): string {
                $host = $matches[3];

                return '***:***@'.$host;
            },
            $redacted
        );

        // Step 2: Redact key=value pairs where key matches secret patterns
        // If value already contains redacted userinfo (***:***@), preserve structure
        $redacted = preg_replace_callback(
            '/(?<![\w-])([A-Z_][A-Z0-9_]*)=([^\s]*)/i',
            function (array $matches): string {
                $key = $matches[1];
                $value = $matches[2];

                if (preg_match('/(?:PASSWORD|SECRET|TOKEN|KEY|DATABASE_URL)/i', $key)) {
                    // If value already has redacted userinfo, keep it (URL structure preserved)
                    if (str_contains($value, '***:***@')) {
                        return $key.'='.$value;
                    }

                    // Otherwise redact entire value
                    return $key.'='.CommandRedactor::MASK;
                }

                return $matches[0];
            },
            $redacted
        );

        return $redacted;
    }
}
