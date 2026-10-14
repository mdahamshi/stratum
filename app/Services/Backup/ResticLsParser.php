<?php

namespace App\Services\Backup;

use RuntimeException;

/**
 * Parse `restic ls --json` output into direct-children entries.
 *
 * Pure parser — no I/O, no executor, no config reads.
 */
class ResticLsParser
{
    /**
     * Parse restic ls --json output and return direct children of the given directory.
     *
     * @param  string  $raw  Raw stdout from `restic ls --json <snapshot> <dir>`
     * @param  string  $dir  The directory path whose direct children to return
     * @param  int  $maxEntries  Maximum entries to return (0 = no limit)
     * @return array{entries: list<array{path: string, name: string, type: string, size: int|null, mtime: string|null}>, truncated: bool}
     *
     * @throws RuntimeException When a line is malformed JSON or missing required keys
     */
    public static function parseListing(string $raw, string $dir, int $maxEntries = 0): array
    {
        $entries = [];
        $truncated = false;
        $dir = rtrim($dir, '/');
        $parentPath = $dir === '' ? '/' : $dir;

        $lines = preg_split('/\r?\n/', $raw);
        if ($lines === false) {
            $lines = [];
        }

        foreach ($lines as $line) {
            $line = trim($line);
            if ($line === '') {
                continue;
            }

            $data = json_decode($line, true);

            if (! is_array($data)) {
                throw new RuntimeException('Malformed line in restic ls output: '.json_encode($line));
            }

            // Skip snapshot header line
            if (($data['struct_type'] ?? '') === 'snapshot') {
                continue;
            }

            // Only process node lines
            if (($data['struct_type'] ?? '') !== 'node' && ($data['message_type'] ?? '') !== 'node') {
                throw new RuntimeException('Unexpected message type in restic ls output: '.json_encode($line));
            }

            $path = $data['path'] ?? null;
            $name = $data['name'] ?? null;
            $type = $data['type'] ?? null;
            $size = isset($data['size']) ? (int) $data['size'] : null;
            $mtime = $data['mtime'] ?? null;

            if ($path === null || $name === null || $type === null) {
                throw new RuntimeException('Missing required keys (path/name/type) in restic ls node line: '.json_encode($line));
            }

            // Skip the directory node itself (the requested path)
            if ($path === $parentPath || ($parentPath === '/' && $path === '/')) {
                continue;
            }

            // Calculate parent of this node
            $nodeParent = dirname($path);
            if ($nodeParent === '.') {
                $nodeParent = '/';
            }

            // Only include direct children of $dir
            if ($nodeParent !== $parentPath) {
                continue;
            }

            // For directories, size should be null
            if ($type === 'dir') {
                $size = null;
            }

            $entries[] = [
                'path' => $path,
                'name' => $name,
                'type' => $type,
                'size' => $size,
                'mtime' => $mtime,
            ];

            // Check if we've hit the maxEntries limit
            if ($maxEntries > 0 && count($entries) >= $maxEntries) {
                $truncated = true;
                break;
            }
        }

        return [
            'entries' => $entries,
            'truncated' => $truncated,
        ];
    }
}
