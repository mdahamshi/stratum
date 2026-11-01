<?php

use App\Enums\AuditAction;
use App\Enums\BackupStatus;
use App\Enums\RestoreStatus;
use App\Models\AuditLog;
use App\Models\Backup;
use App\Models\BackupDestination;
use App\Models\Restore;
use App\Models\Server;
use App\Models\User;
use App\Services\Backup\BackupRunDeleter;
use App\Services\Backup\ResticWrapper;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

it('forgets before delete and records snapshot_forgotten true', function (): void {
    $user = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $user->id]);
    $destination = BackupDestination::factory()->create(['user_id' => $user->id]);
    $backup = Backup::factory()->create([
        'server_id' => $server->id,
        'repository_id' => backup_repository_for($server, $destination)->id,
        'status' => BackupStatus::COMPLETED,
        'snapshot_id' => 'snap-xyz',
    ]);

    $wrapper = Mockery::mock(ResticWrapper::class);
    $wrapper->shouldReceive('forgetSnapshot')
        ->once()
        ->with(Mockery::type(Server::class), Mockery::type('array'), 'snap-xyz');
    app()->instance(ResticWrapper::class, $wrapper);

    $this->actingAs($user);

    $deleter = app(BackupRunDeleter::class);
    $deleter->delete($backup);

    expect(Backup::find($backup->id))->toBeNull();

    $log = AuditLog::where('resource_id', $backup->id)->where('action', AuditAction::BACKUP_RUN->value)->first();
    expect($log->context['snapshot_forgotten'])->toBeTrue();
});

it('keeps the run when forget fails', function (): void {
    $user = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $user->id]);
    $destination = BackupDestination::factory()->create(['user_id' => $user->id]);
    $backup = Backup::factory()->create([
        'server_id' => $server->id,
        'repository_id' => backup_repository_for($server, $destination)->id,
        'status' => BackupStatus::COMPLETED,
        'snapshot_id' => 'snap-xyz',
    ]);

    Restore::factory()->create([
        'server_id' => $server->id,
        'backup_id' => $backup->id,
        'status' => RestoreStatus::COMPLETED,
    ]);

    $wrapper = Mockery::mock(ResticWrapper::class);
    $wrapper->shouldReceive('forgetSnapshot')
        ->once()
        ->andThrow(new RuntimeException('boom'));
    app()->instance(ResticWrapper::class, $wrapper);

    $this->actingAs($user);

    $deleter = app(BackupRunDeleter::class);

    expect(fn () => $deleter->delete($backup))->toThrow(RuntimeException::class);

    expect(Backup::find($backup->id))->not->toBeNull()
        ->and(Restore::where('backup_id', $backup->id)->count())->toBe(1);
});

it('refuses when a restore is queued or running', function (): void {
    $user = User::factory()->create();

    foreach ([RestoreStatus::QUEUED, RestoreStatus::RUNNING] as $status) {
        $server = Server::factory()->create(['user_id' => $user->id]);
        $destination = BackupDestination::factory()->create(['user_id' => $user->id]);
        $b = Backup::factory()->create([
            'server_id' => $server->id,
            'repository_id' => backup_repository_for($server, $destination)->id,
            'status' => BackupStatus::COMPLETED,
            'snapshot_id' => 'snap-xyz2',
        ]);
        Restore::factory()->create([
            'server_id' => $server->id,
            'backup_id' => $b->id,
            'status' => $status,
        ]);

        $wrapper = Mockery::mock(ResticWrapper::class);
        $wrapper->shouldNotReceive('forgetSnapshot');
        app()->instance(ResticWrapper::class, $wrapper);

        $this->actingAs($user);

        $deleter = app(BackupRunDeleter::class);

        expect(fn () => $deleter->delete($b))->toThrow(RuntimeException::class, 'Cannot delete a run while one of its restores is queued or running.');

        expect(Backup::find($b->id))->not->toBeNull();
    }
});

it('never calls forgetSnapshot for a null snapshot', function (): void {
    $user = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $user->id]);
    $destination = BackupDestination::factory()->create(['user_id' => $user->id]);
    $backup = Backup::factory()->create([
        'server_id' => $server->id,
        'repository_id' => backup_repository_for($server, $destination)->id,
        'status' => BackupStatus::COMPLETED,
        'snapshot_id' => null,
    ]);

    $wrapper = Mockery::mock(ResticWrapper::class);
    $wrapper->shouldNotReceive('forgetSnapshot');
    app()->instance(ResticWrapper::class, $wrapper);

    $this->actingAs($user);

    $deleter = app(BackupRunDeleter::class);
    $deleter->delete($backup);

    expect(Backup::find($backup->id))->toBeNull();
});

it('deleteRecordOnly never calls restic', function (): void {
    $user = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $user->id]);
    $destination = BackupDestination::factory()->create(['user_id' => $user->id]);
    $backup = Backup::factory()->create([
        'server_id' => $server->id,
        'repository_id' => backup_repository_for($server, $destination)->id,
        'status' => BackupStatus::COMPLETED,
        'snapshot_id' => 'snap-xyz',
    ]);

    $wrapper = Mockery::mock(ResticWrapper::class);
    $wrapper->shouldNotReceive('forgetSnapshot');
    app()->instance(ResticWrapper::class, $wrapper);

    $this->actingAs($user);

    $deleter = app(BackupRunDeleter::class);
    $deleter->deleteRecordOnly($backup);

    expect(Backup::find($backup->id))->toBeNull();

    $log = AuditLog::where('resource_id', $backup->id)->where('action', AuditAction::BACKUP_RUN->value)->first();
    expect($log->context['snapshot_forgotten'])->toBeFalse();
});
