<?php

namespace App\Services\Deploy;

use App\Services\Shared\EnvFileEntryResolver;
use App\Support\StratumOwnedContainer;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Symfony\Component\Yaml\Exception\DumpException;
use Symfony\Component\Yaml\Exception\ParseException;
use Symfony\Component\Yaml\Yaml;

/**
 * Rewrites compose file bind sources for deployment.
 *
 * Mirrors RestoreComposeRewriter but uses a bind map (host_path => bind destination)
 * and resolves relative sources against the working_dir before lookup.
 *
 * Verification staging also resolves service-level env_file entries against the
 * files staged into compose_dir: relative entries pass through, absolute entries
 * whose basename matches a staged basename are rewritten to './<basename>',
 * and absolute entries with no staged match are dropped with a logged reason.
 *
 * The deploy path (rewrite()) also resolves service-level env_file entries
 * against the files staged into compose_dir, with deploy-grade terminal
 * semantics: relative entries pass through untouched; an absolute entry whose
 * basename matches a staged basename is rewritten to './<basename>'; an
 * absolute entry with no staged match throws a RuntimeException naming the
 * offending path and the reason (the compose helper container sees only the
 * staged deploy tree), failing fast before any half-deployment. Both terminal
 * behaviors are implemented on top of the shared env_file core in
 * App\Services\Shared\EnvFileEntryResolver.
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
     * Service-level env_file entries are resolved against the files staged into
     * compose_dir with deploy-grade terminal semantics: relative entries pass
     * through untouched; an absolute entry whose basename matches a staged
     * basename is rewritten to './<basename>'; an absolute entry with no
     * staged match throws a RuntimeException naming the offending path and
     * the reason (the compose helper container sees only the staged deploy
     * tree), failing fast before any half-deployment.
     *
     * @param  list<string>  $stagedBasenames  Basenames staged into compose_dir.
     *
     * @throws RuntimeException If the YAML cannot be parsed or dumped, or an
     *                          unmatched absolute env_file entry is encountered.
     */
    public function rewrite(string $yaml, string $sourcePath, array $stagedBasenames = []): string
    {
        return $this->rewriteInternal($yaml, $sourcePath, $this->workingDir, $this->bindMap, $stagedBasenames);
    }

    /**
     * Rewrite the compose YAML for same-host verification.
     *
     * Service-level env_file entries are resolved against the files staged into
     * compose_dir: relative entries pass through, absolute entries whose basename
     * matches a staged basename are rewritten to './<basename>', and absolute
     * entries with no staged match are dropped with a logged reason.
     *
     * @param  array<string, mixed>  $options
     * @param  list<array{project: mixed, service: string, path: string}>  $droppedEnvFiles  Collected dropped env_file entries (by reference)
     *
     * @throws RuntimeException If the YAML cannot be parsed or dumped.
     */
    public function rewriteForVerification(string $yaml, string $sourcePath, array $options, array &$droppedEnvFiles = []): string
    {
        $workingDir = array_key_exists('working_dir', $options) && is_string($options['working_dir'])
            ? $options['working_dir']
            : $this->workingDir;
        $bindMap = array_key_exists('bind_map', $options) && is_array($options['bind_map'])
            ? $options['bind_map']
            : $this->bindMap;

        $network = array_key_exists('network', $options) && is_string($options['network']) && $options['network'] !== ''
            ? $options['network']
            : 'default';
        $memLimit = $options['mem_limit'] ?? null;
        $cpus = $options['cpus'] ?? null;
        $images = array_key_exists('images', $options) && is_array($options['images'])
            ? $options['images']
            : [];

        $rawDroppedBinds = array_key_exists('dropped_binds', $options) && is_array($options['dropped_binds'])
            ? $options['dropped_binds']
            : [];
        $droppedBinds = array_values(array_filter($rawDroppedBinds, 'is_string'));

        // Read empty_bind_mounts: host_path => compose-safe key
        $emptyBindMounts = array_key_exists('empty_bind_mounts', $options) && is_array($options['empty_bind_mounts'])
            ? $options['empty_bind_mounts']
            : [];

        // Read staged_basenames: list of basenames staged into compose_dir.
        $stagedBasenames = array_key_exists('staged_basenames', $options) && is_array($options['staged_basenames'])
            ? $options['staged_basenames']
            : [];
        $stagedBasenames = array_values(array_filter($stagedBasenames, 'is_string'));

        $data = $this->parseCompose($yaml, $sourcePath);
        if (! is_array($data) || ! isset($data['services']) || ! is_array($data['services'])) {
            return $yaml;
        }

        $stratumLabels = self::stratumLabels($options['stratum_run'] ?? null);

        $sortedKeys = $this->sortedBindMapKeysFor($bindMap);

        // Determine build-only services whose image cannot be resolved; these are
        // excluded from the verification stack instead of throwing.
        $excluded = [];
        foreach ($data['services'] as $name => $service) {
            if (! is_array($service) || ! array_key_exists('build', $service)) {
                continue;
            }
            $existingImage = isset($service['image']) && is_string($service['image']) ? $service['image'] : null;
            $overrideImage = $images[$name] ?? null;
            $image = (is_string($overrideImage) && $overrideImage !== '') ? $overrideImage : $existingImage;
            if (! is_string($image) || $image === '') {
                $excluded[$name] = true;
            }
        }

        foreach (array_keys($excluded) as $excludedName) {
            try {
                Log::warning('verification compose service excluded', [
                    'project' => $options['project'] ?? null,
                    'service' => $excludedName,
                    'reason' => 'build-only service has no resolved image',
                ]);
            } catch (\Throwable) {
                // Logging may be unavailable in bare unit-test contexts.
            }
            unset($data['services'][$excludedName]);
        }

        foreach ($data['services'] as $name => $service) {
            if (! is_array($service)) {
                continue;
            }

            $hadBuild = array_key_exists('build', $service);
            $existingImage = isset($service['image']) && is_string($service['image']) ? $service['image'] : null;

            // Capture the service's container_name (if any) before stripping it, so
            // it can be re-exposed as a per-network DNS alias below (container names
            // are unique host-wide and the live original stack holds them; the
            // rewritten/verification stack lets Docker generate names, but an app's
            // env may still address its dependencies by the stripped container_name,
            // which Docker resolves as a per-network alias).
            $containerName = (isset($service['container_name']) && is_string($service['container_name']) && $service['container_name'] !== '')
                ? $service['container_name']
                : null;

            // Strip deploy/verification-specific keys (container_name is re-exposed
            // as a per-network alias on the forced internal network below).
            unset($data['services'][$name]['container_name']);
            unset($data['services'][$name]['ports']);
            unset($data['services'][$name]['build']);
            unset($data['services'][$name]['network_mode']);

            if ($hadBuild) {
                $overrideImage = $images[$name] ?? null;
                $image = is_string($overrideImage) && $overrideImage !== '' ? $overrideImage : $existingImage;
                if (is_string($image) && $image !== '') {
                    $data['services'][$name]['image'] = $image;
                }
            } elseif ($existingImage !== null) {
                $overrideImage = $images[$name] ?? null;
                if (is_string($overrideImage) && $overrideImage !== '' && str_contains($overrideImage, '@sha256:')) {
                    $data['services'][$name]['image'] = $overrideImage;
                }
            }

            // Force the internal network. A service whose captured container_name
            // was a non-empty string gets the map form with the stripped name as a
            // per-network alias; a service without one keeps the plain list form.
            if ($containerName !== null) {
                $data['services'][$name]['networks'] = [$network => ['aliases' => [$containerName]]];
            } else {
                $data['services'][$name]['networks'] = [$network];
            }
            // Replace empty-mount binds with their generated keys (must run before bind-map rewrite).
            $data['services'][$name] = $this->rewriteEmptyBindMounts($data['services'][$name], $workingDir, $emptyBindMounts);

            // Rewrite bind sources through the bind map.
            $data['services'][$name] = $this->rewriteServiceBinds($data['services'][$name], $workingDir, $bindMap, $sortedKeys, $droppedBinds);

            // Resolve service-level env_file entries against the staged files.
            $data['services'][$name] = $this->resolveServiceEnvFile(
                $data['services'][$name],
                (string) $name,
                $options['project'] ?? null,
                $stagedBasenames,
                $droppedEnvFiles,
            );

            // Per-service caps reconciliation. The scratch cap is a host-protection
            // ceiling; the service's own declared limit is its intent. The effective
            // limit is min(own, cap), emitted in the form the service already
            // declares. A service must never carry a top-level cap beside a
            // deploy.resources.limits block (docker compose v5+ rejects the
            // project when both forms are present, even for different resources).
            $current = &$data['services'][$name];
            $limits = self::serviceDeployLimits($current);
            $hasDeployCpus = array_key_exists('cpus', $limits);
            $hasDeployMemory = array_key_exists('memory', $limits);
            $hasTopLevelCpus = array_key_exists('cpus', $current);
            $hasTopLevelMemory = array_key_exists('mem_limit', $current);

            if ($hasDeployCpus || $hasDeployMemory || $hasTopLevelCpus || $hasTopLevelMemory) {
                if ($hasDeployCpus && $cpus !== null) {
                    $clampedCpu = self::clampCpu($limits['cpus'], $cpus);
                    if ($clampedCpu !== false) {
                        $current['deploy']['resources']['limits']['cpus'] = $clampedCpu;
                    }
                    unset($current['cpus']);
                } elseif ($hasTopLevelCpus && $cpus !== null) {
                    $clampedCpu = self::clampCpu($current['cpus'], $cpus);
                    if ($clampedCpu !== false) {
                        $current['cpus'] = $clampedCpu;
                    }
                } elseif ($cpus !== null) {
                    if ($hasDeployMemory) {
                        $current['deploy']['resources']['limits']['cpus'] = $cpus;
                    } else {
                        $current['cpus'] = $cpus;
                    }
                }
                if ($hasDeployMemory && $memLimit !== null) {
                    $clampedMemory = self::clampMemory($limits['memory'], $memLimit);
                    if ($clampedMemory !== false) {
                        $current['deploy']['resources']['limits']['memory'] = $clampedMemory;
                    }
                    unset($current['mem_limit']);
                } elseif ($hasTopLevelMemory && $memLimit !== null) {
                    $clampedMemory = self::clampMemory($current['mem_limit'], $memLimit);
                    if ($clampedMemory !== false) {
                        $current['mem_limit'] = $clampedMemory;
                    }
                } elseif ($memLimit !== null) {
                    if ($hasDeployCpus) {
                        $capBytes = self::parseBytes($memLimit);
                        $current['deploy']['resources']['limits']['memory'] = $capBytes !== false ? (string) $capBytes : $memLimit;
                    } else {
                        $current['mem_limit'] = $memLimit;
                    }
                }
            } else {
                if ($memLimit !== null) {
                    $current['mem_limit'] = $memLimit;
                }
                if ($cpus !== null) {
                    $current['cpus'] = $cpus;
                }
            }
            unset($current);

            // Mark every verification service as Stratum-owned so discovery and
            // backup never inventory the scratch stack as a host workload.
            $data['services'][$name]['labels'] = self::mergeLabels(
                $data['services'][$name]['labels'] ?? [],
                $stratumLabels,
            );
        }

        // Scrub depends_on references to excluded (removed) build-only services
        // from the remaining services.
        foreach ($data['services'] as $name => $service) {
            if (! is_array($service) || ! isset($service['depends_on']) || ! is_array($service['depends_on'])) {
                continue;
            }
            $deps = $service['depends_on'];
            if (array_is_list($deps)) {
                $filtered = array_values(array_filter($deps, static function ($dep) use ($excluded): bool {
                    return ! (is_string($dep) && isset($excluded[$dep]));
                }));
            } else {
                $filtered = $deps;
                foreach (array_keys($excluded) as $ex) {
                    unset($filtered[$ex]);
                }
            }
            if ($filtered === []) {
                unset($data['services'][$name]['depends_on']);
            } else {
                $data['services'][$name]['depends_on'] = $filtered;
            }
        }

        return $this->dumpCompose($data, $sourcePath);
    }

    /**
     * Emit the override compose YAML used for verification.
     *
     * @param  array<string, mixed>  $options
     */
    public static function verificationOverrideYaml(array $options): string
    {
        $network = array_key_exists('network', $options) && is_string($options['network']) && $options['network'] !== ''
            ? $options['network']
            : 'default';

        $data = [];
        $data['networks'] = [$network => ['internal' => true]];

        $stratumLabels = self::stratumLabels($options['stratum_run'] ?? null);
        if ($stratumLabels !== []) {
            $data['networks'][$network]['labels'] = $stratumLabels;
        }

        // DB dump mounts.
        $serviceMounts = self::normalizeDatabaseMounts($options['database_mounts'] ?? null);
        if ($serviceMounts !== []) {
            $data['services'] = [];
            foreach ($serviceMounts as $service => $mounts) {
                $data['services'][$service] = ['volumes' => $mounts];
            }
        }

        // Scratch named volumes (bind-backed to staged destinations, same as deploy).
        $volumes = array_key_exists('volumes', $options) && is_array($options['volumes'])
            ? $options['volumes']
            : [];
        $volumeNames = array_key_exists('volume_names', $options) && is_array($options['volume_names'])
            ? $options['volume_names']
            : [];
        if ($volumes !== []) {
            $data['volumes'] = [];
            foreach ($volumes as $key => $destination) {
                $entry = [
                    'driver_opts' => [
                        'type' => 'none',
                        'o' => 'bind',
                        'device' => $destination,
                    ],
                ];
                if (array_key_exists($key, $volumeNames) && is_string($volumeNames[$key]) && $volumeNames[$key] !== '') {
                    $entry = ['name' => $volumeNames[$key]] + $entry;
                }
                $data['volumes'][$key] = $entry;
            }
        }

        // Emit a name-only entry for every volume that has a scoped name but no
        // bind entry (i.e. its restored data is absent): launch it empty.
        if ($volumeNames !== []) {
            if (! isset($data['volumes'])) {
                $data['volumes'] = [];
            }
            foreach ($volumeNames as $key => $name) {
                if (! is_string($name) || $name === '') {
                    continue;
                }
                // Skip volumes that already have a bind entry.
                if (array_key_exists($key, $volumes)) {
                    continue;
                }
                if (isset($data['volumes'][$key])) {
                    continue;
                }
                $data['volumes'][$key] = ['name' => $name];
            }
        }

        try {
            return Yaml::dump($data, 4, 2);
        } catch (DumpException $e) {
            throw new RuntimeException('cannot dump verification override yaml', 0, $e);
        }
    }

    /**
     * Extract the deduped container_name entries declared in a compose document.
     *
     * Parses in PHP (never on the host) using the same PARSE_CUSTOM_TAGS
     * convention as parseCompose(). Unparseable documents are silently skipped.
     *
     * @return list<string>
     */
    public static function containerNames(string $yaml): array
    {
        try {
            $parsed = Yaml::parse($yaml, Yaml::PARSE_CUSTOM_TAGS);
        } catch (\Throwable) {
            return [];
        }

        if (! is_array($parsed) || ! isset($parsed['services']) || ! is_array($parsed['services'])) {
            return [];
        }

        $names = [];
        foreach ($parsed['services'] as $service) {
            if (! is_array($service)) {
                continue;
            }
            $containerName = $service['container_name'] ?? null;
            if (is_string($containerName) && $containerName !== '') {
                $names[] = $containerName;
            }
        }

        return array_values(array_unique($names));
    }

    /**
     * Extract the deduped names of the external networks declared in a compose
     * document.
     *
     * Parses in PHP (never on the host) using the same PARSE_CUSTOM_TAGS
     * convention as parseCompose(). Unparseable documents are silently skipped.
     * Resolution per entry: `name` override > `external.name` > the network key.
     *
     * @return list<string>
     */
    public static function externalNetworks(string $yaml): array
    {
        try {
            $parsed = Yaml::parse($yaml, Yaml::PARSE_CUSTOM_TAGS);
        } catch (\Throwable) {
            return [];
        }

        if (! is_array($parsed) || ! isset($parsed['networks']) || ! is_array($parsed['networks'])) {
            return [];
        }

        $names = [];
        foreach ($parsed['networks'] as $networkKey => $networkDef) {
            if (! is_string($networkKey) || $networkKey === '') {
                continue;
            }

            $isExternal = false;
            $networkName = $networkKey;

            if (is_array($networkDef)) {
                if (array_key_exists('external', $networkDef)) {
                    $external = $networkDef['external'];
                    if ($external === true || is_array($external)) {
                        $isExternal = true;
                    }
                }
                if (isset($networkDef['name']) && is_string($networkDef['name']) && $networkDef['name'] !== '') {
                    $networkName = $networkDef['name'];
                } elseif (is_array($networkDef['external'] ?? null)
                    && isset($networkDef['external']['name'])
                    && is_string($networkDef['external']['name'])
                    && $networkDef['external']['name'] !== '') {
                    $networkName = $networkDef['external']['name'];
                }
            }

            if ($isExternal) {
                $names[] = $networkName;
            }
        }

        return array_values(array_unique($names));
    }

    /**
     * Build the labels every Stratum-owned verification resource carries.
     *
     * @return array<string, string>
     */
    private static function stratumLabels(mixed $runId): array
    {
        $labels = [StratumOwnedContainer::MANAGED_LABEL => 'verification'];

        if (is_int($runId)) {
            $runId = (string) $runId;
        }

        if (is_string($runId) && $runId !== '') {
            $labels[StratumOwnedContainer::RUN_LABEL] = $runId;
        }

        return $labels;
    }

    /**
     * Merge Stratum labels into a service's existing labels, accepting both
     * compose shapes: a map (`KEY: value`) and a list (`KEY=value`).
     *
     * @param  array<string, string>  $extra
     * @return array<string, string>
     */
    private static function mergeLabels(mixed $existing, array $extra): array
    {
        $labels = [];

        if (is_array($existing)) {
            foreach ($existing as $key => $value) {
                if (is_int($key)) {
                    $entry = is_string($value) ? $value : '';
                    if ($entry === '') {
                        continue;
                    }
                    [$labelKey, $labelValue] = array_pad(explode('=', $entry, 2), 2, '');
                    if ($labelKey !== '') {
                        $labels[$labelKey] = $labelValue;
                    }

                    continue;
                }

                $labels[(string) $key] = is_scalar($value) ? (string) $value : '';
            }
        }

        foreach ($extra as $key => $value) {
            $labels[$key] = $value;
        }

        return $labels;
    }

    /**
     * @return array<string, list<string>>
     */
    private static function normalizeDatabaseMounts(mixed $raw): array
    {
        if (! is_array($raw) || $raw === []) {
            return [];
        }

        $result = [];
        foreach ($raw as $service => $value) {
            $serviceName = (string) $service;
            if ($serviceName === '') {
                continue;
            }

            if (is_string($value)) {
                $result[$serviceName] = [$value];

                continue;
            }

            if (is_array($value)) {
                $mounts = array_values(array_filter($value, 'is_string'));
                if ($mounts !== []) {
                    $result[$serviceName] = $mounts;
                }
            }
        }

        return $result;
    }

    /**
     * Return a service's declared deploy.resources.limits map, or an empty array
     * when none is declared.
     *
     * @param  array<string, mixed>  $service
     * @return array<string, mixed>
     */
    private static function serviceDeployLimits(array $service): array
    {
        if (! isset($service['deploy']) || ! is_array($service['deploy'])
            || ! isset($service['deploy']['resources']) || ! is_array($service['deploy']['resources'])
            || ! isset($service['deploy']['resources']['limits']) || ! is_array($service['deploy']['resources']['limits'])) {
            return [];
        }

        return $service['deploy']['resources']['limits'];
    }

    /**
     * Clamp a numeric scratch cap against an existing declared cpu value,
     * emitting min(existing, cap) as a whole-number string when integral.
     * Returns false when the existing value is not numeric (int/float scalars
     * or numeric strings), leaving the caller's value untouched.
     */
    private static function clampCpu(mixed $existing, string $cap): string|false
    {
        if (is_int($existing) || is_float($existing)) {
            $existingValue = (float) $existing;
        } elseif (is_string($existing) && is_numeric($existing)) {
            $existingValue = (float) $existing;
        } else {
            return false;
        }

        $value = min($existingValue, (float) $cap);

        return $value == (int) $value ? (string) (int) $value : (string) $value;
    }

    /**
     * Clamp a memory scratch cap against an existing declared memory value,
     * emitting min(own, cap) as plain integer bytes. Returns false when either
     * value cannot be parsed as bytes.
     */
    private static function clampMemory(mixed $existing, string $cap): string|false
    {
        $existingBytes = self::parseBytes((string) $existing);
        $capBytes = self::parseBytes($cap);
        if ($existingBytes === false || $capBytes === false) {
            return false;
        }

        return (string) min($existingBytes, $capBytes);
    }

    /**
     * Parse a compose memory byte string (plain bytes or k/m/g/b suffixes,
     * case-insensitive) into bytes.
     */
    private static function parseBytes(string $value): int|false
    {
        $value = trim($value);
        if (! preg_match('/^(\d+(?:\.\d+)?)\s*([kMG]?)b?$/i', $value, $m)) {
            return false;
        }

        $num = (float) $m[1];
        $multiplier = match (strtolower($m[2])) {
            'k' => 1024,
            'm' => 1024 ** 2,
            'g' => 1024 ** 3,
            default => 1,
        };

        return (int) ($num * $multiplier);
    }

    /**
     * Internal shared implementation for rewrite().
     *
     * @param  array<string, string>  $bindMap
     * @param  list<string>  $stagedBasenames
     */
    private function rewriteInternal(string $yaml, string $sourcePath, string $workingDir, array $bindMap, array $stagedBasenames = []): string
    {
        $data = $this->parseCompose($yaml, $sourcePath);
        if (! is_array($data) || ! isset($data['services']) || ! is_array($data['services'])) {
            return $yaml;
        }

        $sortedKeys = $this->sortedBindMapKeysFor($bindMap);

        foreach ($data['services'] as $name => $service) {
            if (! is_array($service)) {
                continue;
            }
            $data['services'][$name] = $this->rewriteServiceBinds($service, $workingDir, $bindMap, $sortedKeys);
            $data['services'][$name] = $this->resolveServiceEnvFileForDeploy($data['services'][$name], $stagedBasenames);
        }

        return $this->dumpCompose($data, $sourcePath);
    }

    /**
     * @return array<string, mixed>|mixed
     */
    private function parseCompose(string $yaml, string $sourcePath): mixed
    {
        $sourceBasename = basename($sourcePath);
        try {
            return Yaml::parse($yaml, Yaml::PARSE_CUSTOM_TAGS);
        } catch (ParseException $e) {
            throw new RuntimeException("cannot parse compose file for deploy rewriting: {$sourceBasename}", 0, $e);
        }
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function dumpCompose(array $data, string $sourcePath): string
    {
        $sourceBasename = basename($sourcePath);
        try {
            return Yaml::dump($data, 4, 2);
        } catch (DumpException $e) {
            throw new RuntimeException("cannot parse compose file for deploy rewriting: {$sourceBasename}", 0, $e);
        }
    }

    /**
     * Resolve service-level env_file entries against the files staged into
     * compose_dir for the deploy path, with fail-fast terminal semantics.
     *
     * Thin wrapper over \App\Services\Shared\EnvFileEntryResolver::resolveServiceEnvFileShared: unmatched entries throw.
     *
     * @param  array<string, mixed>  $service
     * @param  list<string>  $stagedBasenames
     * @return array<string, mixed>
     */
    private function resolveServiceEnvFileForDeploy(array $service, array $stagedBasenames): array
    {
        $handleUnmatched = function (string $path): mixed {
            throw new RuntimeException(
                "unmatched env_file path \"{$path}\" for project: the compose helper container sees only the staged deploy tree"
            );
        };

        return EnvFileEntryResolver::resolveServiceEnvFileShared($service, $stagedBasenames, $handleUnmatched);
    }

    /**
     * Resolve service-level env_file entries against the files staged into
     * compose_dir.
     *
     * Relative entries pass through untouched. Absolute entries whose basename
     * matches a staged basename are rewritten to './<basename>'. Absolute
     * entries with no staged match are dropped, logging a warning. When every
     * entry drops, the env_file key is unset.
     *
     * Thin wrapper over \App\Services\Shared\EnvFileEntryResolver::resolveServiceEnvFileShared: unmatched entries are
     * dropped with a logged reason.
     *
     * @param  array<string, mixed>  $service
     * @param  string  $serviceName  The service name.
     * @param  mixed  $project  The project.
     * @param  list<string>  $stagedBasenames
     * @param  list<array{project: mixed, service: string, path: string}>  $droppedEnvFiles
     * @return array<string, mixed>
     */
    private function resolveServiceEnvFile(array $service, string $serviceName, mixed $project, array $stagedBasenames, array &$droppedEnvFiles = []): array
    {
        $handleUnmatched = function (string $path) use ($project, $serviceName, &$droppedEnvFiles): mixed {
            try {
                Log::warning('verification env_file entry dropped', [
                    'project' => $project,
                    'service' => $serviceName,
                    'path' => $path,
                ]);
            } catch (\Throwable) {
                // Logging may be unavailable in bare unit-test contexts.
            }

            $droppedEnvFiles[] = [
                'project' => $project,
                'service' => $serviceName,
                'path' => $path,
            ];

            return null;
        };

        return EnvFileEntryResolver::resolveServiceEnvFileShared($service, $stagedBasenames, $handleUnmatched);
    }

    /**
     * @param  array<string, mixed>  $service
     * @param  array<string, string>  $bindMap
     * @param  array<int, string>  $sortedKeys
     * @param  list<string>  $droppedBinds
     * @return array<string, mixed>
     */
    private function rewriteServiceBinds(array $service, string $workingDir, array $bindMap, array $sortedKeys, array $droppedBinds = []): array
    {
        if (! isset($service['volumes']) || ! is_array($service['volumes'])) {
            return $service;
        }

        // Skip the drop filter entirely when there are no dropped binds, leaving
        // $service['volumes'] untouched.
        if ($droppedBinds !== []) {
            // Remove volume entries whose resolved source is a dropped (unrestored) bind,
            // before the bind-map rewrite. Rebuild with sequential keys.
            $filtered = [];
            foreach ($service['volumes'] as $volume) {
                if (is_string($volume)) {
                    $parts = explode(':', $volume, 3);
                    if (count($parts) >= 2 && $this->isDroppedSource($parts[0], $workingDir, $droppedBinds)) {
                        continue;
                    }
                    $filtered[] = $volume;

                    continue;
                }
                if (is_array($volume) && isset($volume['type']) && $volume['type'] === 'bind') {
                    $source = $volume['source'] ?? null;
                    if (is_string($source) && $this->isDroppedSource($source, $workingDir, $droppedBinds)) {
                        continue;
                    }
                }
                $filtered[] = $volume;
            }

            if ($filtered === []) {
                unset($service['volumes']);

                return $service;
            }

            $service['volumes'] = $filtered;
        }

        foreach ($service['volumes'] as $i => $volume) {
            if (is_string($volume)) {
                $parts = explode(':', $volume, 3);
                if (count($parts) >= 2) {
                    $resolvedSource = $this->resolveSourceFor($parts[0], $workingDir, $bindMap, $sortedKeys);
                    if ($resolvedSource !== false) {
                        $parts[0] = $resolvedSource;
                        $service['volumes'][$i] = implode(':', $parts);
                    }
                }

                continue;
            }
            if (is_array($volume) && isset($volume['type']) && $volume['type'] === 'bind') {
                $source = $volume['source'] ?? null;
                if (is_string($source)) {
                    $resolvedSource = $this->resolveSourceFor($source, $workingDir, $bindMap, $sortedKeys);
                    if ($resolvedSource !== false) {
                        $service['volumes'][$i]['source'] = $resolvedSource;
                    }
                }
            }
        }

        return $service;
    }

    /**
     * Replace empty-mount bind volumes with their generated keys.
     *
     * Matches by normalized path (exact compare), skipping named volumes. No
     * bindMap lookup is involved — empty mounts are replaced directly with
     * their compose-safe key.
     *
     * @param  array<string, mixed>  $service
     * @param  array<string, string>  $emptyBindMounts  Map of host_path => compose-safe key
     * @return array<string, mixed>
     */
    private function rewriteEmptyBindMounts(array $service, string $workingDir, array $emptyBindMounts): array
    {
        if ($emptyBindMounts === [] || ! isset($service['volumes']) || ! is_array($service['volumes'])) {
            return $service;
        }

        // Normalize empty mount host paths to keys for exact matching.
        $emptyPaths = [];
        foreach ($emptyBindMounts as $hostPath => $key) {
            $normalized = str_starts_with((string) $hostPath, '/') ? rtrim((string) $hostPath, '/') : $this->normalizePath($workingDir, (string) $hostPath);
            if ($normalized !== '') {
                $emptyPaths[$normalized] = $key;
            }
        }

        if ($emptyPaths === []) {
            return $service;
        }

        foreach ($service['volumes'] as $i => $volume) {
            if (is_string($volume)) {
                $parts = explode(':', $volume, 3);
                if (count($parts) >= 2) {
                    $source = $parts[0];
                    $isNamedVolume = ! str_starts_with($source, '/') && ! str_contains($source, '/') && ! str_starts_with($source, '.') && ! str_starts_with($source, '..');
                    if ($isNamedVolume) {
                        continue;
                    }
                    $normalized = str_starts_with($source, '/') ? rtrim($source, '/') : $this->normalizePath($workingDir, $source);
                    if (isset($emptyPaths[$normalized])) {
                        $parts[0] = $emptyPaths[$normalized];
                        $service['volumes'][$i] = implode(':', $parts);
                    }
                }

                continue;
            }
            if (is_array($volume) && isset($volume['type']) && $volume['type'] === 'bind') {
                $source = $volume['source'] ?? null;
                if (is_string($source)) {
                    $isNamedVolume = ! str_starts_with($source, '/') && ! str_contains($source, '/') && ! str_starts_with($source, '.') && ! str_starts_with($source, '..');
                    if ($isNamedVolume) {
                        continue;
                    }
                    $normalized = str_starts_with($source, '/') ? rtrim($source, '/') : $this->normalizePath($workingDir, $source);
                    if (isset($emptyPaths[$normalized])) {
                        $service['volumes'][$i]['type'] = 'volume';
                        $service['volumes'][$i]['source'] = $emptyPaths[$normalized];
                        unset($service['volumes'][$i]['bind']);
                    }
                }
            }
        }

        return $service;
    }

    /**
     * @param  array<string, string>  $bindMap
     * @return array<int, string>
     */
    private function sortedBindMapKeysFor(array $bindMap): array
    {
        $keys = array_keys($bindMap);
        usort($keys, fn (string $a, string $b): int => strlen($b) <=> strlen($a));

        return $keys;
    }

    /**
     * @param  array<string, string>  $bindMap
     * @param  array<int, string>  $sortedKeys
     */
    private function resolveSourceFor(string $source, string $workingDir, array $bindMap, array $sortedKeys): string|false
    {
        $isAbsolutePath = str_starts_with($source, '/');
        $isNamedVolume = ! $isAbsolutePath && ! str_contains($source, '/') && ! str_starts_with($source, '.') && ! str_starts_with($source, '..');
        $isPathLikeRelative = ! $isAbsolutePath && ! $isNamedVolume;

        if ($isNamedVolume) {
            return false;
        }

        $normalizedSource = $source;

        if (! $isAbsolutePath) {
            if ($workingDir === '') {
                throw new RuntimeException("unmatched relative bind source \"{$source}\" for project: working_dir is empty");
            }

            $normalizedSource = $this->normalizePath($workingDir, $source);
        }

        foreach ($sortedKeys as $key) {
            $key = rtrim($key, '/');
            if ($key === '' || ($normalizedSource !== $key && ! str_starts_with($normalizedSource, $key.'/'))) {
                continue;
            }

            $bindDestination = $bindMap[$key] ?? $bindMap[$key.'/'] ?? null;
            // bind map keys may include trailing slash in original; find original
            if ($bindDestination === null) {
                foreach ($bindMap as $origKey => $dest) {
                    if (rtrim($origKey, '/') === $key) {
                        $bindDestination = $dest;
                        break;
                    }
                }
            }
            if ($bindDestination === null) {
                continue;
            }

            $suffix = substr($normalizedSource, strlen($key));
            $suffix = ltrim($suffix, '/');

            return rtrim($bindDestination, '/').($suffix !== '' ? '/'.$suffix : '');
        }

        if ($isPathLikeRelative) {
            throw new RuntimeException("unmatched relative bind source \"{$source}\" for project");
        }

        return false;
    }

    /**
     * Determine whether a volume source resolves to a dropped (unrestored) bind path.
     *
     * @param  list<string>  $droppedBinds
     */
    private function isDroppedSource(string $source, string $workingDir, array $droppedBinds): bool
    {
        if ($droppedBinds === []) {
            return false;
        }

        $isAbsolutePath = str_starts_with($source, '/');
        $isNamedVolume = ! $isAbsolutePath && ! str_contains($source, '/') && ! str_starts_with($source, '.') && ! str_starts_with($source, '..');
        if ($isNamedVolume) {
            return false;
        }

        $normalizedSource = $source;
        if (! $isAbsolutePath) {
            if ($workingDir === '') {
                return false;
            }
            $normalizedSource = $this->normalizePath($workingDir, $source);
        }

        foreach ($droppedBinds as $dropped) {
            $dropped = rtrim((string) $dropped, '/');
            if ($dropped === '') {
                continue;
            }
            if ($normalizedSource === $dropped) {
                return true;
            }
            if (str_starts_with($normalizedSource, $dropped.'/')) {
                return true;
            }
        }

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
}
