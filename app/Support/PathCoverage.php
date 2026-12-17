<?php

namespace App\Support;

final class PathCoverage
{
    /**
     * @param  array<mixed>  $roots
     * @return bool True when the path is equal to or under any root.
     */
    public static function coveredBy(string $path, array $roots): bool
    {
        $normalizedPath = rtrim($path, '/');

        foreach ($roots as $root) {
            if (! is_string($root) || $root === '') {
                continue;
            }

            $normalizedRoot = rtrim($root, '/');

            if ($normalizedPath === $normalizedRoot) {
                return true;
            }

            if ($normalizedRoot !== '' && str_starts_with($normalizedPath, $normalizedRoot.'/')) {
                return true;
            }
        }

        return false;
    }
}
