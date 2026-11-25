<?php

namespace App\Services\Shared;

use App\Services\Deploy\DeployComposeRewriter;
use App\Services\Restore\RestoreComposeRewriter;

/**
 * Shared env_file entry resolver.
 *
 * Single home for the env_file shape-dispatch and basename-match core used by
 * both DeployComposeRewriter and RestoreComposeRewriter.
 *
 * Per-path terminals for an unmatched absolute entry:
 *  - deploy: throws a RuntimeException naming the offending path
 *  - verification: drops the entry with a logged reason
 *  - restore: keeps the entry and collects a warning
 *
 * @see DeployComposeRewriter
 * @see RestoreComposeRewriter
 */
final class EnvFileEntryResolver
{
    /**
     * Shared basename-matching resolution for env_file entries.
     *
     * Returns an action describing how the given path should be handled:
     *  - 'passthrough' for relative entries (left untouched)
     *  - 'rewrite' for absolute entries whose basename matches a staged
     *    basename, with the new path './<basename>'
     *  - 'unmatched' for absolute entries with no staged basename match
     *
     * Terminal behavior (throw vs drop+log vs keep+warn) is decided by the
     * caller via the handleUnmatched closure.
     *
     * @param  list<string>  $stagedBasenames
     * @return array{action: string, path: string}
     */
    public static function resolveEnvFileBasename(string $path, array $stagedBasenames): array
    {
        if (! str_starts_with($path, '/')) {
            return ['action' => 'passthrough', 'path' => $path];
        }

        $basename = basename($path);
        $stagedSet = array_flip($stagedBasenames);
        if (isset($stagedSet[$basename])) {
            return ['action' => 'rewrite', 'path' => './'.$basename];
        }

        return ['action' => 'unmatched', 'path' => $path];
    }

    /**
     * Shared iteration home for resolving service-level env_file entries
     * against the files staged into compose_dir.
     *
     * Handles scalar/list/object shape dispatch, relative passthrough,
     * staged-basename rewrite with object-shape preservation, unknown-shape
     * passthrough, survivors collection, and unset-when-empty. The terminal
     * behavior for an unmatched absolute entry is supplied by the caller via
     * $handleUnmatched (throw for deploy, drop+log for verification,
     * keep+warn for restore).
     *
     * @param  array<string, mixed>  $service
     * @param  list<string>  $stagedBasenames
     * @param  \Closure(string): mixed  $handleUnmatched
     * @return array<string, mixed>
     */
    public static function resolveServiceEnvFileShared(array $service, array $stagedBasenames, \Closure $handleUnmatched): array
    {
        if (! array_key_exists('env_file', $service)) {
            return $service;
        }

        $entry = $service['env_file'];

        $resolver = function (mixed $item) use ($stagedBasenames, $handleUnmatched): mixed {
            if (is_string($item)) {
                $path = $item;
                $isObject = false;
            } elseif (is_array($item) && isset($item['path']) && is_string($item['path'])) {
                $path = $item['path'];
                $isObject = true;
            } else {
                // Unknown shape: pass through untouched.
                return $item;
            }

            $resolution = self::resolveEnvFileBasename($path, $stagedBasenames);
            if ($resolution['action'] === 'passthrough') {
                return $item;
            }

            if ($resolution['action'] === 'rewrite') {
                $newPath = $resolution['path'];
                if ($isObject) {
                    $newItem = $item;
                    $newItem['path'] = $newPath;

                    return $newItem;
                }

                return $newPath;
            }

            // Absolute entry with no staged match: terminal behavior injected.
            $result = $handleUnmatched($path);
            if ($result === null) {
                return null;
            }

            // A string result is treated as a (possibly unchanged) path, with
            // object-shape preservation mirroring the rewrite case.
            if (is_string($result)) {
                if ($isObject) {
                    $newItem = $item;
                    $newItem['path'] = $result;

                    return $newItem;
                }

                return $result;
            }

            return $result;
        };

        // Scalar string or single object form.
        if (is_string($entry) || (is_array($entry) && isset($entry['path']) && is_string($entry['path']))) {
            $resolved = $resolver($entry);
            if ($resolved === null) {
                unset($service['env_file']);
            } else {
                $service['env_file'] = $resolved;
            }

            return $service;
        }

        if (is_array($entry)) {
            $survivors = [];
            foreach ($entry as $item) {
                $resolved = $resolver($item);
                if ($resolved === null) {
                    continue;
                }
                $survivors[] = $resolved;
            }

            if ($survivors === []) {
                unset($service['env_file']);
            } else {
                $service['env_file'] = $survivors;
            }

            return $service;
        }

        // Unknown top-level shape: leave untouched.
        return $service;
    }
}
