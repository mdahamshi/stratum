<?php

namespace App\Models;

use App\Enums\ProxmoxGuestType;
use Database\Factories\HostFactFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int $server_id
 * @property string|null $os
 * @property string|null $kernel
 * @property string|null $docker_version
 * @property array{lsblk: array<int, mixed>, findmnt: array<int, mixed>, df: array<int, array<string, string>>}|null $disk_layout
 * @property bool $is_proxmox_guest
 * @property ProxmoxGuestType|null $proxmox_guest_type
 * @property array<int, string>|null $proxmox_storage_pools
 * @property Carbon|null $probed_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
#[Fillable([
    'server_id',
    'os',
    'kernel',
    'docker_version',
    'disk_layout',
    'is_proxmox_guest',
    'proxmox_guest_type',
    'proxmox_storage_pools',
    'probed_at',
])]
class HostFact extends Model
{
    /** @use HasFactory<HostFactFactory> */
    use HasFactory;

    /** @return BelongsTo<Server, $this> */
    public function server(): BelongsTo
    {
        return $this->belongsTo(Server::class);
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'disk_layout' => 'array',
            'is_proxmox_guest' => 'boolean',
            'proxmox_guest_type' => ProxmoxGuestType::class,
            'proxmox_storage_pools' => 'array',
            'probed_at' => 'datetime',
        ];
    }
}
