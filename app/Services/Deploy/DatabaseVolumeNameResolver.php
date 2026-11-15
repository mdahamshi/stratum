<?php

namespace App\Services\Deploy;

final class DatabaseVolumeNameResolver
{
    /**
     * @param  array<int|string, mixed>  $volumeKeys
     * @param  array<string, mixed>  $declarations
     * @return list<string>
     */
    public function resolve(string $slug, array $volumeKeys, array $declarations): array
    {
        $names = [];

        foreach ($volumeKeys as $volumeKey) {
            if (! is_string($volumeKey) && ! is_int($volumeKey)) {
                continue;
            }

            $volumeKey = (string) $volumeKey;

            $declaration = $declarations[$volumeKey] ?? [];
            if (! is_array($declaration)) {
                $declaration = [];
            }

            if (isset($declaration['name']) && is_string($declaration['name']) && $declaration['name'] !== '') {
                $names[] = $declaration['name'];
            } else {
                $names[] = $slug !== '' ? $slug.'_'.$volumeKey : $volumeKey;
            }
        }

        return array_values(array_unique($names));
    }
}
