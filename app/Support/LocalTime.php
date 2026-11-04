<?php

namespace App\Support;

use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Auth;

class LocalTime
{
    public static function timezone(?User $user = null): string
    {
        $user ??= Auth::user();

        return $user instanceof User ? $user->timezoneOrDefault() : config('app.timezone', 'UTC');
    }

    public static function format(?CarbonInterface $at, string $format = 'Y-m-d H:i', ?User $user = null): ?string
    {
        if ($at === null) {
            return null;
        }

        return $at->copy()->setTimezone(self::timezone($user))->format($format);
    }
}
