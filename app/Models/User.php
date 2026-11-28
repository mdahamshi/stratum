<?php

namespace App\Models;

use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Laravel\Fortify\Contracts\PasskeyUser;
use Laravel\Fortify\PasskeyAuthenticatable;
use Laravel\Fortify\TwoFactorAuthenticatable;

/**
 * @property int $id
 * @property string $name
 * @property string $email
 * @property string|null $timezone
 * @property Carbon|null $email_verified_at
 * @property string $password
 * @property string|null $two_factor_secret
 * @property string|null $two_factor_recovery_codes
 * @property Carbon|null $two_factor_confirmed_at
 * @property string|null $remember_token
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property Carbon|null $onboarded_at
 * @property Carbon|null $alerts_seen_at
 */
#[Fillable(['name', 'email', 'timezone', 'password'])]
#[Hidden(['password', 'two_factor_secret', 'two_factor_recovery_codes', 'remember_token'])]
class User extends Authenticatable implements PasskeyUser
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, Notifiable, PasskeyAuthenticatable, TwoFactorAuthenticatable;

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'onboarded_at' => 'datetime',
            'alerts_seen_at' => 'datetime',
        ];
    }

    /** @return HasMany<Server, $this> */
    public function servers(): HasMany
    {
        return $this->hasMany(Server::class);
    }

    /** @return HasMany<UserSshKey, $this> */
    public function sshKeys(): HasMany
    {
        return $this->hasMany(UserSshKey::class);
    }

    /** @return HasMany<UserClassificationCorrection, $this> */
    public function userClassificationCorrections(): HasMany
    {
        return $this->hasMany(UserClassificationCorrection::class);
    }

    /** @return HasMany<BackupDestination, $this> */
    public function backupDestinations(): HasMany
    {
        return $this->hasMany(BackupDestination::class);
    }

    /**
     * Get the user's initials
     */
    public function initials(): string
    {
        $initials = Str::initials($this->name, true);

        return Str::length($initials) > 1
            ? Str::substr($initials, 0, 1).Str::substr($initials, -1)
            : $initials;
    }

    /**
     * Check if the user is the owner (first-registered user).
     * Memoized per request using Laravel's once() helper.
     */
    public function isOwner(): bool
    {
        return once(function (): bool {
            $ownerId = self::query()->min('id');

            return $this->id === $ownerId;
        });
    }

    /**
     * Resolve the user's display timezone, falling back to the app timezone.
     *
     * This is a display preference and does not affect scheduling.
     */
    public function timezoneOrDefault(): string
    {
        return $this->timezone ?: config('app.timezone', 'UTC');
    }
}
