<?php

namespace App\Services\Deploy;

use RuntimeException;
use Symfony\Component\Yaml\Exception\DumpException;
use Symfony\Component\Yaml\Exception\ParseException;
use Symfony\Component\Yaml\Yaml;

/**
 * Rewrites compose file bind sources for deployment.
 *
 * Mirrors RestoreComposeRewriter but uses a bind map (host_path => bind destination)
 * and resolves relative sources against the working_dir before lookup.
 */
class DeployComposeRewriter
{
    /**
     * @param  array<string, string>  $bindMap  Map of host_path => bind destination
     */
    public function __construct(
        private readonly string $workingDir,
        private readonly array $bindMap,
    ) {}

    /**
     * Rewrite the compose YAML for deployment.
     *
     * @throws RuntimeException If the YAML cannot be parsed or dumped.
     */
    public function rewrite(string $yaml, string $sourcePath): string
    {
        $sourceBasename = basename($sourcePath);
        try {
            $data = Yaml::parse($yaml, Yaml::PARSE_CUSTOM_TAGS);
        } catch (ParseException $e) {
            throw new RuntimeException("cannot parse compose file for deploy rewriting: {$sourceBasename}", 0, $e);
        }

        if (! is_array($data) || ! isset($data['services']) || ! is_array($data['services'])) {
            return $yaml;
        }

        // Sort bind map keys by length descending (longest match first)
        $sortedKeys = $this->sortedBindMapKeys();

        foreach ($data['services'] as $name => $service) {
            if (! is_array($service) || ! isset($service['volumes']) || ! is_array($service['volumes'])) {
                continue;
            }
            foreach ($service['volumes'] as $i => $volume) {
                if (is_string($volume)) {
                    // Short syntax: "src:dst:mode"
                    $parts = explode(':', $volume, 3);
                    if (count($parts) >= 2) {
                        $resolvedSource = $this->resolveSource($parts[0]);
                        if ($resolvedSource !== false) {
                            $parts[0] = $resolvedSource;
                            $data['services'][$name]['volumes'][$i] = implode(':', $parts);
                        }
                    }

                    continue;
                }
                if (is_array($volume) && isset($volume['type']) && $volume['type'] === 'bind') {
                    $source = $volume['source'] ?? null;
                    if (is_string($source)) {
                        $resolvedSource = $this->resolveSource($source);
                        if ($resolvedSource !== false) {
                            $data['services'][$name]['volumes'][$i]['source'] = $resolvedSource;
                        }
                    }
                }
            }
        }

        try {
            return Yaml::dump($data, 4, 2);
        } catch (DumpException $e) {
            throw new RuntimeException("cannot parse compose file for deploy rewriting: {$sourceBasename}", 0, $e);
        }
    }

    /**
     * Resolve a source path against the working_dir and bind map.
     *
     * Returns the rewritten destination path, or false if no match (for named volumes and unmatched absolute paths).
     *
     * @throws RuntimeException If a path-like relative source (starting with . or .. or containing /) does not match any bind map key.
     */
    private function resolveSource(string $source): string|false
    {
        // Classify source before any path work
        $isAbsolutePath = str_starts_with($source, '/');
        $isNamedVolume = ! $isAbsolutePath && ! str_contains($source, '/') && ! str_starts_with($source, '.') && ! str_starts_with($source, '..');
        $isPathLikeRelative = ! $isAbsolutePath && ! $isNamedVolume;

        // Named volume - return false immediately (byte-identical, never normalized, never matched, never thrown for)
        if ($isNamedVolume) {
            return false;
        }

        $normalizedSource = $source;

        // Resolve relative source against working_dir (for path-like relative sources)
        if (! $isAbsolutePath) {
            if ($this->workingDir === '') {
                // No working dir to resolve against - path-like relative can't be resolved
                throw new RuntimeException("unmatched relative bind source \"{$source}\" for project: working_dir is empty");
            }

            // Normalize the relative path: handle '.' and '..' segments
            // Join workingDir with the relative source, then normalize path segments
            $normalizedSource = $this->normalizePath($this->workingDir, $source);
        }

        // Match against bind map (longest key wins)
        foreach ($this->sortedBindMapKeys() as $key) {
            $key = rtrim($key, '/');
            if ($key === '' || ($normalizedSource !== $key && ! str_starts_with($normalizedSource, $key.'/'))) {
                continue;
            }

            $bindDestination = $this->bindMap[$key];
            $suffix = substr($normalizedSource, strlen($key));
            $suffix = ltrim($suffix, '/');

            return rtrim($bindDestination, '/').($suffix !== '' ? '/'.$suffix : '');
        }

        // No bind map match
        if ($isPathLikeRelative) {
            // Fail-closed: path-like relative source that doesn't match any bind map key
            throw new RuntimeException("unmatched relative bind source \"{$source}\" for project");
        }

        // Unmatched absolute path - leave byte-identical
        return false;
    }

    /**
     * Normalize a path by resolving '.' and '..' segments.
     *
     * Does not use realpath() since paths may not exist on the Laravel host.
     * Pure string manipulation with POSIX path semantics.
     */
    private function normalizePath(string $base, string $relative): string
    {
        // Split both paths into segments
        $baseSegments = array_filter(explode('/', $base), fn ($s) => $s !== '');
        $relativeSegments = explode('/', $relative);

        // Process relative segments
        foreach ($relativeSegments as $segment) {
            if ($segment === '' || $segment === '.') {
                // Skip empty segments (from leading/trailing/multiple slashes) and '.'
                continue;
            }
            if ($segment === '..') {
                // Go up one level if possible
                if (! empty($baseSegments)) {
                    array_pop($baseSegments);
                }

                // If baseSegments is empty, we're at root - '..' stays at root
                continue;
            }
            // Regular segment - add it
            $baseSegments[] = $segment;
        }

        // Reconstruct the normalized absolute path
        return '/'.implode('/', $baseSegments);
    }

    /**
     * @return array<int, string>
     */
    private function sortedBindMapKeys(): array
    {
        $keys = array_keys($this->bindMap);
        usort($keys, fn (string $a, string $b): int => strlen($b) <=> strlen($a));

        return $keys;
    }
}
