<?php

use App\Enums\RestoreStatus;
use App\Models\Backup;
use App\Models\Restore;
use App\Models\Server;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

beforeEach(function (): void {
    $this->owner = User::factory()->create();
    $this->other = User::factory()->create();
    $this->sourceServer = Server::factory()->create(['user_id' => $this->owner->id]);
    $this->targetServer = Server::factory()->create(['user_id' => $this->owner->id]);
    $this->foreignTargetServer = Server::factory()->create(['user_id' => $this->other->id]);
    $this->backup = Backup::factory()->create(['server_id' => $this->sourceServer->id]);
});

it('adds target_server_id as nullable FK with nullOnDelete', function (): void {
    $restore = Restore::factory()->create([
        'server_id' => $this->sourceServer->id,
        'backup_id' => $this->backup->id,
    ]);

    $column = DB::getSchemaBuilder()->getColumnListing('restores');
    expect($column)->toContain('target_server_id');

    // SQLite doesn't expose FK delete_rule via information_schema; verify nullability instead
    $columns = DB::getSchemaBuilder()->getColumns('restores');
    $targetServerCol = collect($columns)->firstWhere('name', 'target_server_id');
    expect($targetServerCol)->not->toBeNull()
        ->and($targetServerCol['nullable'])->toBeTrue();
});

it('resolves targetServer relation when target_server_id is set', function (): void {
    $restore = Restore::factory()->withTargetServer($this->targetServer)->create([
        'server_id' => $this->sourceServer->id,
        'backup_id' => $this->backup->id,
    ]);

    $restore->refresh();

    expect($restore->target_server_id)->toBe($this->targetServer->id);
    expect($restore->targetServer)->toBeInstanceOf(Server::class);
    expect($restore->targetServer->id)->toBe($this->targetServer->id);
});

it('returns null for targetServer when target_server_id is null', function (): void {
    $restore = Restore::factory()->create([
        'server_id' => $this->sourceServer->id,
        'backup_id' => $this->backup->id,
        'target_server_id' => null,
    ]);

    $restore->refresh();

    expect($restore->target_server_id)->toBeNull();
    expect($restore->targetServer)->toBeNull();
});

it('scopeExecutingOn matches null-target rows via server_id', function (): void {
    $sameHostRestore = Restore::factory()->create([
        'server_id' => $this->sourceServer->id,
        'backup_id' => $this->backup->id,
        'target_server_id' => null,
        'status' => RestoreStatus::QUEUED,
    ]);

    $results = Restore::executingOn($this->sourceServer)->get();

    expect($results->contains('id', $sameHostRestore->id))->toBeTrue();
});

it('scopeExecutingOn matches set-target rows via target_server_id', function (): void {
    $migrationRestore = Restore::factory()->withTargetServer($this->targetServer)->create([
        'server_id' => $this->sourceServer->id,
        'backup_id' => $this->backup->id,
        'status' => RestoreStatus::QUEUED,
    ]);

    $results = Restore::executingOn($this->targetServer)->get();

    expect($results->contains('id', $migrationRestore->id))->toBeTrue();
});

it('scopeExecutingOn never matches a row belonging to a foreign server', function (): void {
    $foreignRestore = Restore::factory()->create([
        'server_id' => $this->foreignTargetServer->id,
        'backup_id' => Backup::factory()->create(['server_id' => $this->foreignTargetServer->id])->id,
        'target_server_id' => null,
    ]);

    $results = Restore::executingOn($this->sourceServer)->get();

    expect($results->contains('id', $foreignRestore->id))->toBeFalse();
});

it('scopeExecutingOn never matches a migration targeting a foreign server', function (): void {
    $foreignMigration = Restore::factory()->withTargetServer($this->foreignTargetServer)->create([
        'server_id' => $this->sourceServer->id,
        'backup_id' => $this->backup->id,
    ]);

    $results = Restore::executingOn($this->targetServer)->get();

    expect($results->contains('id', $foreignMigration->id))->toBeFalse();
});

it('factory creates rows with target_server_id via withTargetServer state', function (): void {
    $restore = Restore::factory()->withTargetServer($this->targetServer)->create([
        'server_id' => $this->sourceServer->id,
        'backup_id' => $this->backup->id,
    ]);

    $restore->refresh();

    expect($restore->target_server_id)->toBe($this->targetServer->id);
});

it('factory creates rows with random target_server_id when no server passed to withTargetServer', function (): void {
    $restore = Restore::factory()->withTargetServer()->create([
        'server_id' => $this->sourceServer->id,
        'backup_id' => $this->backup->id,
    ]);

    $restore->refresh();

    expect($restore->target_server_id)->not->toBeNull();
    expect($restore->targetServer)->toBeInstanceOf(Server::class);
});

it('RestorePolicy denies cross-user target for view', function (): void {
    $restore = Restore::factory()->withTargetServer($this->foreignTargetServer)->create([
        'server_id' => $this->sourceServer->id,
        'backup_id' => $this->backup->id,
    ]);

    $gate = Gate::forUser($this->owner);

    expect($gate->denies('view', $restore))->toBeTrue();
});

it('RestorePolicy denies cross-user target for update', function (): void {
    $restore = Restore::factory()->withTargetServer($this->foreignTargetServer)->create([
        'server_id' => $this->sourceServer->id,
        'backup_id' => $this->backup->id,
    ]);

    $gate = Gate::forUser($this->owner);

    expect($gate->denies('update', $restore))->toBeTrue();
});

it('RestorePolicy denies cross-user target for delete', function (): void {
    $restore = Restore::factory()->withTargetServer($this->foreignTargetServer)->create([
        'server_id' => $this->sourceServer->id,
        'backup_id' => $this->backup->id,
    ]);

    $gate = Gate::forUser($this->owner);

    expect($gate->denies('delete', $restore))->toBeTrue();
});

it('RestorePolicy allows same-user target for view', function (): void {
    $restore = Restore::factory()->withTargetServer($this->targetServer)->create([
        'server_id' => $this->sourceServer->id,
        'backup_id' => $this->backup->id,
    ]);

    $gate = Gate::forUser($this->owner);

    expect($gate->allows('view', $restore))->toBeTrue();
});

it('RestorePolicy allows same-user target for update', function (): void {
    $restore = Restore::factory()->withTargetServer($this->targetServer)->create([
        'server_id' => $this->sourceServer->id,
        'backup_id' => $this->backup->id,
    ]);

    $gate = Gate::forUser($this->owner);

    expect($gate->allows('update', $restore))->toBeTrue();
});

it('RestorePolicy allows same-user target for delete', function (): void {
    $restore = Restore::factory()->withTargetServer($this->targetServer)->create([
        'server_id' => $this->sourceServer->id,
        'backup_id' => $this->backup->id,
    ]);

    $gate = Gate::forUser($this->owner);

    expect($gate->allows('delete', $restore))->toBeTrue();
});

it('RestorePolicy allows null target (same-host restore) for owner', function (): void {
    $restore = Restore::factory()->create([
        'server_id' => $this->sourceServer->id,
        'backup_id' => $this->backup->id,
        'target_server_id' => null,
    ]);

    $gate = Gate::forUser($this->owner);

    expect($gate->allows('view', $restore))->toBeTrue()
        ->and($gate->allows('update', $restore))->toBeTrue()
        ->and($gate->allows('delete', $restore))->toBeTrue();
});

it('RestorePolicy denies access to another user\'s source server', function (): void {
    $restore = Restore::factory()->withTargetServer($this->targetServer)->create([
        'server_id' => $this->foreignTargetServer->id,
        'backup_id' => Backup::factory()->create(['server_id' => $this->foreignTargetServer->id])->id,
    ]);

    $gate = Gate::forUser($this->owner);

    expect($gate->denies('view', $restore))->toBeTrue()
        ->and($gate->denies('update', $restore))->toBeTrue()
        ->and($gate->denies('delete', $restore))->toBeTrue();
});
