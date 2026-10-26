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
     * Returns the rewritten destination path, or false if no match.
     */
    private function resolveSource(string $source): string|false
    {
        // Resolve relative source against working_dir
        if (! str_starts_with($source, '/')) {
            if ($this->workingDir === '') {
                return false;
            }
            $source = rtrim($this->workingDir, '/').'/'.ltrim($source, './');
        }

        // Match against bind map (longest key wins)
        foreach ($this->sortedBindMapKeys() as $key) {
            $key = rtrim($key, '/');
            if ($key === '' || ($source !== $key && ! str_starts_with($source, $key.'/'))) {
                continue;
            }

            $bindDestination = $this->bindMap[$key];
            $suffix = substr($source, strlen($key));
            $suffix = ltrim($suffix, '/');

            return rtrim($bindDestination, '/').($suffix !== '' ? '/'.$suffix : '');
        }

        return false;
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
