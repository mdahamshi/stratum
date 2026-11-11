<?php

namespace App\Services\Shared;

use App\Contracts\ServerExecutor;
use App\Models\Server;

/**
 * Resolves container image digests with one batched `docker image inspect`.
 *
 * A container inspect exposes the resolved image id in its top-level `Image`
 * field, but not that image's registry digests. Inspecting once per container
 * would be an N+1; the ids are de-duplicated and inspected in a single call.
 *
 * Resolution is best-effort: when the command fails, or an image has no
 * registry digest (e.g. built locally), the container keeps a null digest.
 */
final class ImageDigestResolver
{
    public const IMAGE_INSPECT_COMMAND = "docker image inspect --format '{{.Id}} {{json .RepoDigests}}'";

    private const IMAGE_ID_PATTERN = '/^sha256:[a-f0-9]{64}$/';

    public function __construct(private ServerExecutor $executor) {}

    /**
     * @param  list<array{container_name: string, image: string, image_id: string|null, image_digest: string|null, slug: string, labels: array<string, string>, mounts: list<array{type: string, name: string, source: string, destination: string}>, env: list<string>}>  $containers
     * @return list<array{container_name: string, image: string, image_id: string|null, image_digest: string|null, slug: string, labels: array<string, string>, mounts: list<array{type: string, name: string, source: string, destination: string}>, env: list<string>}>
     */
    public function resolve(Server $server, array $containers): array
    {
        $imageIds = [];

        foreach ($containers as $container) {
            $imageId = $container['image_id'] ?? null;

            if (is_string($imageId)
                && preg_match(self::IMAGE_ID_PATTERN, $imageId) === 1
                && ! in_array($imageId, $imageIds, true)) {
                $imageIds[] = $imageId;
            }
        }

        if ($imageIds === []) {
            return $containers;
        }

        $result = $this->executor->execute(
            $server,
            self::IMAGE_INSPECT_COMMAND.' '.implode(' ', $imageIds),
        );

        if ($result->failed()) {
            return $containers;
        }

        $digests = $this->parseDigests($result->stdout);

        foreach ($containers as $index => $container) {
            $imageId = $container['image_id'] ?? null;

            $containers[$index]['image_digest'] = is_string($imageId)
                ? ($digests[$imageId] ?? null)
                : null;
        }

        return $containers;
    }

    /**
     * Parse `<image id> <json RepoDigests array>` lines into a
     * image-id → first-non-empty-digest map.
     *
     * @return array<string, string>
     */
    private function parseDigests(string $output): array
    {
        $digests = [];

        foreach (preg_split('/\r?\n/', trim($output)) ?: [] as $line) {
            $line = trim($line);

            if ($line === '') {
                continue;
            }

            $parts = preg_split('/\s+/', $line, 2) ?: [];

            if (count($parts) !== 2) {
                continue;
            }

            [$imageId, $encodedDigests] = $parts;

            $repoDigests = json_decode($encodedDigests, true);

            if (! is_array($repoDigests) || ! array_is_list($repoDigests)) {
                continue;
            }

            foreach ($repoDigests as $digest) {
                if (is_string($digest) && $digest !== '') {
                    $digests[$imageId] = $digest;
                    break;
                }
            }
        }

        return $digests;
    }
}
