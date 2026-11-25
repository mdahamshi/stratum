<?php

namespace App\Services\Restore;

use App\Services\Shared\EnvFileEntryResolver;
use Symfony\Component\Yaml\Exception\DumpException;
use Symfony\Component\Yaml\Exception\ParseException;
use Symfony\Component\Yaml\Yaml;

/**
 * Rewrites compose file bind sources for restore.
 *
 * Volume bind sources are rewritten against the restored target path. Service-level
 * env_file entries are also resolved against the files staged into the bundle:
 * relative entries pass through untouched; an absolute entry whose basename is in
 * the staged basename set is rewritten to './<basename>'; an absolute entry with
 * no staged match stays untouched in the restore artifact path and records a
 * warning. The env_file shape-dispatch and basename-match core is shared via
 * App\Services\Shared\EnvFileEntryResolver (deploy/verification terminals
 * live in DeployComposeRewriter).
 */
class RestoreComposeRewriter
{
    /**
     * @param  array<int, string>  $hostPaths
     * @param  array<int, string>  $stagedBasenames
     */
    public function __construct(
        private readonly string $targetPath,
        private readonly array $hostPaths,
        private readonly array $stagedBasenames = [],
    ) {}

    /**
     * Rewrite the compose YAML for restore.
     *
     * Volume bind sources are rewritten against the restored target path. Service-level
     * env_file entries are resolved against the staged bundle: relative entries pass
     * through untouched; an absolute entry whose basename matches a staged basename
     * is rewritten to './<basename>'; an absolute entry with no staged match stays
     * untouched in the restore artifact path and records a warning in $warnings.
     *
     * @param  array<int, string>  $warnings  Collected per-entry warnings (by reference)
     *
     * @see DeployComposeRewriter
     */
    public function rewrite(string $yaml, array &$warnings = []): string
    {
        try {
            $data = Yaml::parse($yaml, Yaml::PARSE_CUSTOM_TAGS);
        } catch (ParseException) {
            return $yaml;
        }

        if (! is_array($data) || ! isset($data['services']) || ! is_array($data['services'])) {
            return $yaml;
        }
        $hostPaths = $this->sortedHostPaths();
        foreach ($data['services'] as $name => $service) {
            if (! is_array($service)) {
                continue;
            }
            if (isset($service['volumes']) && is_array($service['volumes'])) {
                foreach ($service['volumes'] as $i => $volume) {
                    if (is_string($volume)) {
                        // short syntax: "src:dst:mode"
                        $parts = explode(':', $volume, 3);
                        if (count($parts) >= 2 && ($prefix = $this->prefixHostPath($parts[0], $hostPaths)) !== false) {
                            $parts[0] = $prefix;
                            $data['services'][$name]['volumes'][$i] = implode(':', $parts);
                        }

                        continue;
                    }
                    if (is_array($volume) && isset($volume['type']) && $volume['type'] === 'bind') {
                        $source = $volume['source'] ?? null;
                        if (is_string($source) && ($prefix = $this->prefixHostPath($source, $hostPaths)) !== false) {
                            $data['services'][$name]['volumes'][$i]['source'] = $prefix;
                        }
                    }
                }
            }

            // Resolve service-level env_file entries against the staged bundle.
            if (array_key_exists('env_file', $service)) {
                $handleUnmatched = function (string $path) use (&$warnings): mixed {
                    // Unmatched absolute entry stays untouched on the restore path.
                    $warnings[] = "env_file {$path} was not staged into the bundle; the restored stack will not start until you provide it beside the compose file";

                    return $path;
                };

                $data['services'][$name] = EnvFileEntryResolver::resolveServiceEnvFileShared(
                    $data['services'][$name],
                    array_values($this->stagedBasenames),
                    $handleUnmatched,
                );
                // Unknown top-level shape: leave untouched (handled by shared).
            }
        }

        try {
            return Yaml::dump($data, 4, 2);
        } catch (DumpException) {
            return $yaml;
        }
    }

    /**
     * Return the rewritten host path for $source when it equals or is under one
     * of the restored host paths (path boundary), or false otherwise.
     *
     * @param  array<int, string>  $hostPaths  deduplicated, longest match first
     */
    private function prefixHostPath(string $source, array $hostPaths): string|false
    {
        if (! str_starts_with($source, '/')) {
            return false;
        }
        foreach ($hostPaths as $hostPath) {
            $hostPath = rtrim($hostPath, '/');
            if ($hostPath === '' || ($source !== $hostPath && ! str_starts_with($source, $hostPath.'/'))) {
                continue;
            }

            return rtrim($this->targetPath, '/').'/'.ltrim($source, '/');
        }

        return false;
    }

    /**
     * @return array<int, string>
     */
    private function sortedHostPaths(): array
    {
        $paths = array_values(array_unique(array_filter($this->hostPaths, fn ($path): bool => $path !== '')));
        usort($paths, fn (string $a, string $b): int => strlen($b) <=> strlen($a));

        return $paths;
    }
}
