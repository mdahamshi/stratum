<?php

namespace App\Support;

final class Version
{
    public static function display(?string $version): string
    {
        $trimmed = trim((string) $version);

        if ($trimmed === '') {
            return 'dev';
        }

        if (preg_match('/^[0-9a-f]{40}$/i', $trimmed) === 1) {
            return substr($trimmed, 0, 7);
        }

        return $trimmed;
    }
}
