<?php

namespace App\Services\Restore;

use Symfony\Component\Yaml\Exception\DumpException;
use Symfony\Component\Yaml\Exception\ParseException;
use Symfony\Component\Yaml\Yaml;

class RestoreComposeRewriter
{
    /**
     * @param  array<int, string>  $hostPaths
     */
    public function __construct(private readonly string $targetPath, private readonly array $hostPaths) {}

    public function rewrite(string $yaml): string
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
            if (! is_array($service) || ! isset($service['volumes']) || ! is_array($service['volumes'])) {
                continue;
            }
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
