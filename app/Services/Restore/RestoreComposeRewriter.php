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
        $hostPaths = array_values($this->hostPaths);
        foreach ($data['services'] as $name => $service) {
            if (! is_array($service) || ! isset($service['volumes']) || ! is_array($service['volumes'])) {
                continue;
            }
            foreach ($service['volumes'] as $i => $volume) {
                if (is_string($volume)) {
                    // short syntax: "src:dst:mode"
                    $parts = explode(':', $volume, 3);
                    if (count($parts) >= 2 && in_array($parts[0], $hostPaths, true)) {
                        $parts[0] = rtrim($this->targetPath, '/').'/'.ltrim($parts[0], '/');
                        $data['services'][$name]['volumes'][$i] = implode(':', $parts);
                    }

                    continue;
                }
                if (is_array($volume) && isset($volume['type']) && $volume['type'] === 'bind') {
                    $source = $volume['source'] ?? null;
                    if (is_string($source) && in_array($source, $hostPaths, true)) {
                        $data['services'][$name]['volumes'][$i]['source'] = rtrim($this->targetPath, '/').'/'.ltrim($source, '/');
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
}
