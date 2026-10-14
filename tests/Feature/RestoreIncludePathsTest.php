<?php

use App\Models\Backup;
use App\Models\Restore;
use App\Models\Server;
use App\Models\User;
use Illuminate\Support\Facades\Schema;

beforeEach(function (): void {
    $this->owner = User::factory()->create();
    $this->server = Server::factory()->create(['user_id' => $this->owner->id]);
    $this->backup = Backup::factory()->create(['server_id' => $this->server->id]);
});

it('has include_paths column on restores table', function (): void {
    expect(Schema::hasColumn('restores', 'include_paths'))->toBeTrue();
});

it('round-trips include_paths array when provided', function (): void {
    $paths = ['/srv/a', '/srv/b', '/var/lib/docker/volumes/data'];
    $restore = Restore::factory()->create([
        'server_id' => $this->server->id,
        'backup_id' => $this->backup->id,
        'include_paths' => $paths,
    ]);

    $restore->refresh();

    expect($restore->include_paths)->toBeArray()
        ->and($restore->include_paths)->toEqual($paths);
});

it('yields null for include_paths when not provided', function (): void {
    $restore = Restore::factory()->create([
        'server_id' => $this->server->id,
        'backup_id' => $this->backup->id,
    ]);

    $restore->refresh();

    expect($restore->include_paths)->toBeNull();
});

it('factory does not set include_paths by default', function (): void {
    $restore = Restore::factory()->create([
        'server_id' => $this->server->id,
        'backup_id' => $this->backup->id,
    ]);

    expect($restore->include_paths)->toBeNull();
});

it('handles empty array for include_paths', function (): void {
    $restore = Restore::factory()->create([
        'server_id' => $this->server->id,
        'backup_id' => $this->backup->id,
        'include_paths' => [],
    ]);

    $restore->refresh();

    expect($restore->include_paths)->toBeArray()
        ->and($restore->include_paths)->toEqual([]);
});
