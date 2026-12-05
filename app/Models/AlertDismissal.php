<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Per-key dismissal for coverage-gap alerts.
 *
 * A row means "silence this (server, dedup_key) until the gap resolves".
 * Purge-on-resolve (StorageDiscoveryService stale→fresh, ServerDiscoveryJob
 * NEW_MOUNTS resolve) deletes the row so a future episode can re-nag.
 *
 * @property int $id
 * @property int $server_id
 * @property string $dedup_key
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
#[Fillable(['server_id', 'dedup_key'])]
class AlertDismissal extends Model
{
    /** @return BelongsTo<Server, $this> */
    public function server(): BelongsTo
    {
        return $this->belongsTo(Server::class);
    }
}
