<?php

namespace App\Services\Restore;

use App\Services\Shared\EnvFileEntryResolver;
use Symfony\Component\Yaml\Exception\DumpException;
use Symfony\Component\Yaml\Exception\ParseException;
use Symfony\Component\Yaml\Yaml;

/**
 * Rewrites a restore compose file for a side-by-side relaunch against the
 * restored tree, never touching live data.
 *
 * - Bind-source remap: absolute bind-mount sources that equal or fall under a
 *   known restored host path are rewritten to {targetPath}/{hostPath...}
 *   (longest-first, exact-or-under boundary) via prefixHostPath().
 * - Named-volume remap: named-volume sources (short syntax `name:target[:mode]`
 *   where parts[0] contains no '/' and does not start with '.'; long syntax with
 *   a non-empty source not starting with '/' whose type is 'volume' or absent)
 *   are rewritten to {targetPath}/var/lib/docker/volumes/{name}/_data so the
 *   restored tree is mounted instead of the live Docker volume. A volume that
 *   was not restored mounts an empty directory Docker creates — never the live
 *   volume. Relative sources starting with '.', absolute bind sources, and
 *   single-part entries are left on their existing treatment.
 * - container_name alias: each service's container_name (non-empty string) is
 *   captured then removed; the service is forced onto the declared
 *   `stratum-restore` network with that name as an alias so runtime env entries
 *   addressing the old container name still resolve inside the isolated stack.
 *   Services without a container_name join `stratum-restore` plainly.
 * - Network isolation: the top-level networks section is replaced with
 *   `['stratum-restore' => null]` (default driver, project-scoped real name
 *   `{project}-restored_stratum-restore`) so restored stacks never collide and no
 *   live/external network is joined. No internal flag, no labels.
 * - env_file: service-level env_file entries are resolved against the files
 *   staged into the bundle. Relative entries pass through untouched; an absolute
 *   entry whose basename is in the staged basename set is rewritten to
 *   './<basename>'; an absolute entry with no staged match stays untouched in the
 *   restore artifact path and records a warning. Shape-dispatch and basename-match
 *   live in App\Services\Shared\EnvFileEntryResolver.
 * - Top-level volumes declarations are left as-is (unreferenced after remap).
 * - Parse/dump failures return the input unchanged; !reset custom tags are
 *   preserved; non-array or services-less documents are unchanged.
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

            // Capture container_name before stripping it so it can be re-exposed
            // as a per-network DNS alias on the isolated restore network.
            $containerName = (isset($service['container_name']) && is_string($service['container_name']) && $service['container_name'] !== '')
                ? $service['container_name']
                : null;
            unset($data['services'][$name]['container_name']);

            if (isset($service['volumes']) && is_array($service['volumes'])) {
                foreach ($service['volumes'] as $i => $volume) {
                    if (is_string($volume)) {
                        // short syntax: "src:dst:mode"
                        $parts = explode(':', $volume, 3);
                        if (count($parts) >= 2) {
                            $source = $parts[0];
                            if (($prefix = $this->prefixHostPath($source, $hostPaths)) !== false) {
                                $parts[0] = $prefix;
                                $data['services'][$name]['volumes'][$i] = implode(':', $parts);
                            } elseif ($this->isNamedVolumeShortSource($source)) {
                                $parts[0] = $this->namedVolumeRestorePath($source);
                                $data['services'][$name]['volumes'][$i] = implode(':', $parts);
                            }
                        }

                        continue;
                    }
                    if (is_array($volume)) {
                        $source = $volume['source'] ?? null;
                        $type = $volume['type'] ?? null;

                        if (is_string($source) && $type === 'bind' && ($prefix = $this->prefixHostPath($source, $hostPaths)) !== false) {
                            $data['services'][$name]['volumes'][$i]['source'] = $prefix;
                        } elseif ($this->isNamedVolumeLongEntry($source, $type)) {
                            $data['services'][$name]['volumes'][$i]['source'] = $this->namedVolumeRestorePath($source);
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

            // Force every service onto the isolated restore network.
            if ($containerName !== null) {
                $data['services'][$name]['networks'] = ['stratum-restore' => ['aliases' => [$containerName]]];
            } else {
                $data['services'][$name]['networks'] = ['stratum-restore'];
            }
        }

        // Replace top-level networks with the single isolated restore network.
        $data['networks'] = ['stratum-restore' => null];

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

    private function isNamedVolumeShortSource(string $source): bool
    {
        return $source !== ''
            && ! str_starts_with($source, '/')
            && ! str_starts_with($source, '.')
            && ! str_contains($source, '/');
    }

    private function isNamedVolumeLongEntry(mixed $source, mixed $type): bool
    {
        if (! is_string($source) || $source === '' || str_starts_with($source, '/')) {
            return false;
        }

        if ($type !== null && $type !== 'volume') {
            return false;
        }

        // A relative path-like source (starts with '.') is not a named volume.
        return ! str_starts_with($source, '.');
    }

    private function namedVolumeRestorePath(string $name): string
    {
        return rtrim($this->targetPath, '/').'/var/lib/docker/volumes/'.$name.'/_data';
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
