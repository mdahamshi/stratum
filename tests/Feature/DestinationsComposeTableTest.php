<?php

use App\Enums\BackupStatus;
use App\Models\Backup;
use App\Models\BackupDestination;
use App\Models\Server;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;

uses(RefreshDatabase::class);

it('renders a row per compose_files entry', function (): void {
    $user = User::factory()->create();
    $this->actingAs($user);

    $destination = BackupDestination::factory()->create(['user_id' => $user->id]);

    Backup::factory()->create([
        'repository_id' => backup_repository_for(Server::factory()->create(['user_id' => $user->id]), $destination)->id,
        'status' => BackupStatus::COMPLETED,
        'manifest' => [
            'compose_files' => [
                ['project' => 'myproj', 'files' => ['/a/docker-compose.yml'], 'status' => 'verified', 'reason' => 'backed up'],
                ['project' => 'other', 'files' => ['/b/docker-compose.yml', '/c/override.yml'], 'status' => 'failed', 'reason' => 'connection refused'],
            ],
        ],
    ]);

    Livewire::test('pages::backups.destinations')
        ->call('setActiveTab', 'history')
        ->assertSee('Compose Files')
        ->assertSee('unknown-compose-project')
        ->assertSee('docker-compose.yml')
        ->assertSee('override.yml')
        ->assertSee('backed up')
        ->assertSee('connection refused')
        ->assertSee('Verified')
        ->assertSee('Failed');
});

it('omits the section when no compose_files key', function (): void {
    $user = User::factory()->create();
    $this->actingAs($user);

    $destination = BackupDestination::factory()->create(['user_id' => $user->id]);

    Backup::factory()->create([
        'repository_id' => backup_repository_for(Server::factory()->create(['user_id' => $user->id]), $destination)->id,
        'status' => BackupStatus::COMPLETED,
        'manifest' => ['snapshot' => ['snapshot_id' => 'x']],
    ]);

    Livewire::test('pages::backups.destinations')
        ->call('setActiveTab', 'history')
        ->assertDontSee('Compose Files');
});

it('maps compose status colors including verified', function (): void {
    $component = Livewire::test('pages::backups.destinations');

    expect($component->instance()->getDbDumpStatusColor('verified'))->toBe('teal');
    expect($component->instance()->getDbDumpStatusColor('ok'))->toBe('green');
    expect($component->instance()->getDbDumpStatusColor('skipped'))->toBe('amber');
    expect($component->instance()->getDbDumpStatusColor('failed'))->toBe('red');
    expect($component->instance()->getDbDumpStatusColor('unknown-value'))->toBe('gray');
});

it('returns unknown-compose-project when the backup server is missing', function (): void {
    $user = User::factory()->create();
    $this->actingAs($user);

    $destination = BackupDestination::factory()->create(['user_id' => $user->id]);

    $backup = Backup::factory()->create([
        'repository_id' => backup_repository_for(Server::factory()->create(['user_id' => $user->id]), $destination)->id,
        'status' => BackupStatus::COMPLETED,
    ]);

    $backup->setRelation('server', null);

    expect(Livewire::test('pages::backups.destinations')->instance()->composeStackLabel($backup, ['project' => 'termix']))->toBe('unknown-compose-project');
});
