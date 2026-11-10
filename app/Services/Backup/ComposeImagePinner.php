<?php

namespace App\Services\Backup;

use Symfony\Component\Yaml\Yaml;

/**
 * Pins captured image digests into compose file YAML.
 *
 * For each top-level services entry whose name has a matching reference
 * containing '@sha256:', sets services.<name>.image to that reference
 * and dumps the YAML. Returns the input unchanged when:
 * - YAML is not an array
 * - No 'services' array exists
 * - Parse or dump fails
 * - No service matches
 */
final class ComposeImagePinner
{
    /**
     * @param  array<string, string>  $serviceReferences  Service name => image reference with @sha256:
     */
    public function pin(string $yaml, array $serviceReferences): string
    {
        // Parse YAML
        try {
            $parsed = Yaml::parse($yaml);
        } catch (\Throwable) {
            // Unparseable YAML - return input unchanged
            return $yaml;
        }

        // YAML must be an array
        if (! is_array($parsed)) {
            return $yaml;
        }

        // Must have a 'services' array
        if (! isset($parsed['services']) || ! is_array($parsed['services'])) {
            return $yaml;
        }

        $changed = false;

        // Iterate over services and pin image where we have a digest reference
        foreach ($parsed['services'] as $serviceName => $serviceConfig) {
            // Service config must be an array
            if (! is_array($serviceConfig)) {
                continue;
            }

            // Check if we have a reference for this service
            if (! isset($serviceReferences[$serviceName])) {
                continue;
            }

            $reference = $serviceReferences[$serviceName];

            // Only pin if reference contains @sha256:
            if (! str_contains($reference, '@sha256:')) {
                continue;
            }

            // Pin the image
            $parsed['services'][$serviceName]['image'] = $reference;
            $changed = true;
        }

        if (! $changed) {
            return $yaml;
        }

        // Dump back to YAML
        try {
            return Yaml::dump($parsed, 2, 2, Yaml::DUMP_MULTI_LINE_LITERAL_BLOCK);
        } catch (\Throwable) {
            // Dump failed - return input unchanged
            return $yaml;
        }
    }
}
