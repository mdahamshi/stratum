<?php

use App\Models\Alert;
use App\Models\Application;
use App\Models\Backup;
use App\Models\BackupPlan;
use App\Models\BackupPlanItem;
use App\Models\Classification;
use App\Models\DiskLayoutAdvisory;
use App\Models\HostFact;
use App\Models\RecoveryScore;
use App\Models\Restore;
use App\Models\Server;
use App\Models\StorageItem;
use App\Models\User;
use App\Models\VerificationRun;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Gate;

beforeEach(function (): void {
    $this->registerAuthorizationProbe();

    $this->owner = User::factory()->create();
    $this->other = User::factory()->create();
    $this->server = Server::factory()->create(['user_id' => $this->owner->id]);
    $this->application = Application::factory()->create(['server_id' => $this->server->id]);
    $this->storageItem = StorageItem::factory()->create([
        'server_id' => $this->server->id,
        'application_id' => $this->application->id,
    ]);
    $this->plan = BackupPlan::factory()->create(['server_id' => $this->server->id]);
});

it('denies access to another user\'s HostFact transitively through its server', function (): void {
    $hostFact = HostFact::factory()->create(['server_id' => $this->server->id]);

    $gate = Gate::forUser($this->other);

    expect($gate->denies('view', $hostFact))->toBeTrue()
        ->and($gate->denies('update', $hostFact))->toBeTrue()
        ->and($gate->denies('delete', $hostFact))->toBeTrue()
        ->and(fn () => $gate->authorize('view', $hostFact))->toThrow(AuthorizationException::class);

    $this->actingAs($this->other)
        ->get($this->actingUserForProbe('host-fact', $hostFact->id))
        ->assertForbidden();
});

it('denies access to another user\'s Application transitively through its server', function (): void {
    $application = Application::factory()->create(['server_id' => $this->server->id]);

    $gate = Gate::forUser($this->other);

    expect($gate->denies('view', $application))->toBeTrue()
        ->and($gate->denies('update', $application))->toBeTrue()
        ->and($gate->denies('delete', $application))->toBeTrue()
        ->and(fn () => $gate->authorize('view', $application))->toThrow(AuthorizationException::class);

    $this->actingAs($this->other)
        ->get($this->actingUserForProbe('application', $application->id))
        ->assertForbidden();
});

it('denies access to another user\'s StorageItem transitively through its server', function (): void {
    $storageItem = StorageItem::factory()->create([
        'server_id' => $this->server->id,
        'application_id' => $this->application->id,
        'mount_path' => '/var/lib/dupe',
    ]);

    $gate = Gate::forUser($this->other);

    expect($gate->denies('view', $storageItem))->toBeTrue()
        ->and($gate->denies('update', $storageItem))->toBeTrue()
        ->and($gate->denies('delete', $storageItem))->toBeTrue()
        ->and(fn () => $gate->authorize('view', $storageItem))->toThrow(AuthorizationException::class);

    $this->actingAs($this->other)
        ->get($this->actingUserForProbe('storage-item', $storageItem->id))
        ->assertForbidden();
});

it('denies access to another user\'s Classification transitively through its storage item', function (): void {
    $classification = Classification::factory()->create(['storage_item_id' => $this->storageItem->id]);

    $gate = Gate::forUser($this->other);

    expect($gate->denies('view', $classification))->toBeTrue()
        ->and($gate->denies('update', $classification))->toBeTrue()
        ->and($gate->denies('delete', $classification))->toBeTrue()
        ->and(fn () => $gate->authorize('view', $classification))->toThrow(AuthorizationException::class);

    $this->actingAs($this->other)
        ->get($this->actingUserForProbe('classification', $classification->id))
        ->assertForbidden();
});

it('denies access to another user\'s BackupPlan transitively through its server', function (): void {
    $backupPlan = BackupPlan::factory()->create(['server_id' => $this->server->id]);

    $gate = Gate::forUser($this->other);

    expect($gate->denies('view', $backupPlan))->toBeTrue()
        ->and($gate->denies('update', $backupPlan))->toBeTrue()
        ->and($gate->denies('delete', $backupPlan))->toBeTrue()
        ->and(fn () => $gate->authorize('view', $backupPlan))->toThrow(AuthorizationException::class);

    $this->actingAs($this->other)
        ->get($this->actingUserForProbe('backup-plan', $backupPlan->id))
        ->assertForbidden();
});

it('denies access to another user\'s BackupPlanItem transitively through its plan', function (): void {
    $item = BackupPlanItem::factory()->create([
        'plan_id' => $this->plan->id,
        'storage_item_id' => $this->storageItem->id,
    ]);

    $gate = Gate::forUser($this->other);

    expect($gate->denies('view', $item))->toBeTrue()
        ->and($gate->denies('update', $item))->toBeTrue()
        ->and($gate->denies('delete', $item))->toBeTrue()
        ->and(fn () => $gate->authorize('view', $item))->toThrow(AuthorizationException::class);

    $this->actingAs($this->other)
        ->get($this->actingUserForProbe('backup-plan-item', $item->id))
        ->assertForbidden();
});

it('denies access to another user\'s Backup transitively through its server', function (): void {
    $backup = Backup::factory()->create(['server_id' => $this->server->id]);

    $gate = Gate::forUser($this->other);

    expect($gate->denies('view', $backup))->toBeTrue()
        ->and($gate->denies('update', $backup))->toBeTrue()
        ->and($gate->denies('delete', $backup))->toBeTrue()
        ->and(fn () => $gate->authorize('view', $backup))->toThrow(AuthorizationException::class);

    $this->actingAs($this->other)
        ->get($this->actingUserForProbe('backup', $backup->id))
        ->assertForbidden();
});

it('denies access to another user\'s Restore transitively through its server', function (): void {
    $restore = Restore::factory()->create(['server_id' => $this->server->id]);

    $gate = Gate::forUser($this->other);

    expect($gate->denies('view', $restore))->toBeTrue()
        ->and($gate->denies('update', $restore))->toBeTrue()
        ->and($gate->denies('delete', $restore))->toBeTrue()
        ->and(fn () => $gate->authorize('view', $restore))->toThrow(AuthorizationException::class);

    $this->actingAs($this->other)
        ->get($this->actingUserForProbe('restore', $restore->id))
        ->assertForbidden();
});

it('denies access to another user\'s Restore when target_server is cross-user', function (): void {
    $targetServer = Server::factory()->create(['user_id' => $this->other->id]);
    $restore = Restore::factory()->withTargetServer($targetServer)->create([
        'server_id' => $this->server->id,
    ]);

    $gate = Gate::forUser($this->owner);

    expect($gate->denies('view', $restore))->toBeTrue()
        ->and($gate->denies('update', $restore))->toBeTrue()
        ->and($gate->denies('delete', $restore))->toBeTrue()
        ->and(fn () => $gate->authorize('view', $restore))->toThrow(AuthorizationException::class);
});

it('allows access to the owner\'s Restore when target_server is same-user', function (): void {
    $targetServer = Server::factory()->create(['user_id' => $this->owner->id]);
    $restore = Restore::factory()->withTargetServer($targetServer)->create([
        'server_id' => $this->server->id,
    ]);

    $gate = Gate::forUser($this->owner);

    expect($gate->allows('view', $restore))->toBeTrue()
        ->and($gate->allows('update', $restore))->toBeTrue()
        ->and($gate->allows('delete', $restore))->toBeTrue();
});

it('denies access to another user\'s VerificationRun transitively through its server', function (): void {
    $verificationRun = VerificationRun::factory()->create(['server_id' => $this->server->id]);

    $gate = Gate::forUser($this->other);

    expect($gate->denies('view', $verificationRun))->toBeTrue()
        ->and($gate->denies('update', $verificationRun))->toBeTrue()
        ->and($gate->denies('delete', $verificationRun))->toBeTrue()
        ->and(fn () => $gate->authorize('view', $verificationRun))->toThrow(AuthorizationException::class);

    $this->actingAs($this->other)
        ->get($this->actingUserForProbe('verification-run', $verificationRun->id))
        ->assertForbidden();
});

it('denies access to another user\'s Alert transitively through its server', function (): void {
    $alert = Alert::factory()->create(['server_id' => $this->server->id]);

    $gate = Gate::forUser($this->other);

    expect($gate->denies('view', $alert))->toBeTrue()
        ->and($gate->denies('update', $alert))->toBeTrue()
        ->and($gate->denies('delete', $alert))->toBeTrue()
        ->and(fn () => $gate->authorize('view', $alert))->toThrow(AuthorizationException::class);

    $this->actingAs($this->other)
        ->get($this->actingUserForProbe('alert', $alert->id))
        ->assertForbidden();
});

it('denies access to another user\'s RecoveryScore transitively through its server', function (): void {
    $recoveryScore = RecoveryScore::factory()->create(['server_id' => $this->server->id]);

    $gate = Gate::forUser($this->other);

    expect($gate->denies('view', $recoveryScore))->toBeTrue()
        ->and($gate->denies('update', $recoveryScore))->toBeTrue()
        ->and($gate->denies('delete', $recoveryScore))->toBeTrue()
        ->and(fn () => $gate->authorize('view', $recoveryScore))->toThrow(AuthorizationException::class);

    $this->actingAs($this->other)
        ->get($this->actingUserForProbe('recovery-score', $recoveryScore->id))
        ->assertForbidden();
});

it('denies access to another user\'s DiskLayoutAdvisory transitively through its storage item', function (): void {
    $advisory = DiskLayoutAdvisory::factory()->create(['storage_item_id' => $this->storageItem->id]);

    $gate = Gate::forUser($this->other);

    expect($gate->denies('view', $advisory))->toBeTrue()
        ->and($gate->denies('update', $advisory))->toBeTrue()
        ->and($gate->denies('delete', $advisory))->toBeTrue()
        ->and(fn () => $gate->authorize('view', $advisory))->toThrow(AuthorizationException::class);

    $this->actingAs($this->other)
        ->get($this->actingUserForProbe('disk-layout-advisory', $advisory->id))
        ->assertForbidden();
});

it('allows the owning user to view the transitive models through their server', function (): void {
    $classification = Classification::factory()->create(['storage_item_id' => $this->storageItem->id]);
    $backupPlanItem = BackupPlanItem::factory()->create([
        'plan_id' => $this->plan->id,
        'storage_item_id' => $this->storageItem->id,
    ]);
    $backup = Backup::factory()->create(['server_id' => $this->server->id]);
    $restore = Restore::factory()->create(['server_id' => $this->server->id]);
    $verificationRun = VerificationRun::factory()->create(['server_id' => $this->server->id]);
    $recoveryScore = RecoveryScore::factory()->create(['server_id' => $this->server->id]);
    $advisory = DiskLayoutAdvisory::factory()->create(['storage_item_id' => $this->storageItem->id]);
    $hostFact = HostFact::factory()->create(['server_id' => $this->server->id]);
    $alert = Alert::factory()->create(['server_id' => $this->server->id]);

    $this->actingAs($this->owner);

    expect(Gate::forUser($this->owner)->allows('view', $classification))->toBeTrue();
    expect(Gate::forUser($this->owner)->allows('view', $alert))->toBeTrue();

    $this->get($this->actingUserForProbe('host-fact', $hostFact->id))->assertOk();
    $this->get($this->actingUserForProbe('classification', $classification->id))->assertOk();
    $this->get($this->actingUserForProbe('backup-plan-item', $backupPlanItem->id))->assertOk();
    $this->get($this->actingUserForProbe('backup', $backup->id))->assertOk();
    $this->get($this->actingUserForProbe('restore', $restore->id))->assertOk();
    $this->get($this->actingUserForProbe('verification-run', $verificationRun->id))->assertOk();
    $this->get($this->actingUserForProbe('recovery-score', $recoveryScore->id))->assertOk();
    $this->get($this->actingUserForProbe('disk-layout-advisory', $advisory->id))->assertOk();
    $this->get($this->actingUserForProbe('alert', $alert->id))->assertOk();
});
