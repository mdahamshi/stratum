<?php

use App\Enums\AuditAction;
use App\Enums\AuditResult;
use App\Enums\VerificationRunKind;
use App\Enums\VerificationRunStatus;
use App\Jobs\RunVerificationNowJob;
use App\Models\AuditLog;
use App\Models\Server;
use App\Models\User;
use App\Models\VerificationRun;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;

uses()->group('verification');

it('owner trigger dispatches RunVerificationNowJob and page polls for the run', function (): void {
    $user = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $user->id]);

    Queue::fake();

    Livewire::actingAs($user)
        ->test('pages::servers.verification', ['server' => $server])
        ->call('runVerificationNow')
        ->assertSet('verificationPending', true)
        ->assertSeeHtml('data-test="verification-run-pending"')
        ->assertSeeHtml('wire:poll.5s="clearPendingIfStale"');

    Queue::assertPushed(RunVerificationNowJob::class, function ($job) use ($server) {
        return $job->serverId === $server->id
            && $job->connection === 'redis-long'
            && $job->queue === 'verification';
    });

    // Assert audit log entry
    $this->assertDatabaseHas('audit_logs', [
        'user_id' => $user->id,
        'action' => AuditAction::VERIFICATION_RUN_NOW->value,
        'resource_type' => 'App\Models\Server',
        'resource_id' => $server->id,
        'resource_label' => $server->name,
        'result' => AuditResult::SUCCESS->value,
    ]);
});

it('owner trigger dispatches RunVerificationNowJob with INTEGRITY kind and page polls for the run', function (): void {
    $user = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $user->id]);

    Queue::fake();

    Livewire::actingAs($user)
        ->test('pages::servers.verification', ['server' => $server])
        ->call('runIntegrityCheckNow')
        ->assertSet('integrityPending', true)
        ->assertSeeHtml('data-test="integrity-run-pending"')
        ->assertSeeHtml('wire:poll.5s="clearPendingIfStale"');

    Queue::assertPushed(RunVerificationNowJob::class, function ($job) use ($server) {
        return $job->serverId === $server->id
            && $job->kind === VerificationRunKind::INTEGRITY
            && $job->connection === 'redis-long'
            && $job->queue === 'verification';
    });

    // Assert audit log entry includes kind
    $this->assertDatabaseHas('audit_logs', [
        'user_id' => $user->id,
        'action' => AuditAction::VERIFICATION_RUN_NOW->value,
        'resource_type' => 'App\Models\Server',
        'resource_id' => $server->id,
        'resource_label' => $server->name,
        'result' => AuditResult::SUCCESS->value,
    ]);

    // Verify context includes kind
    $auditLog = AuditLog::where('user_id', $user->id)
        ->where('action', AuditAction::VERIFICATION_RUN_NOW->value)
        ->where('resource_id', $server->id)
        ->latest()->first();
    expect($auditLog->context['kind'])->toBe('integrity');
    expect($auditLog->context['server_id'])->toBe($server->id);
});

it('non-owner cannot access the verification page (403)', function (): void {
    $owner = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $owner->id]);

    $this->actingAs(User::factory()->create())
        ->get(route('servers.verification', $server))
        ->assertForbidden();
});

it('trigger while a run is in-flight is a no-op (no second dispatch)', function (): void {
    $user = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $user->id]);

    // Pre-create a QUEUED run
    VerificationRun::create([
        'server_id' => $server->id,
        'kind' => VerificationRunKind::RESTORE_TEST,
        'status' => VerificationRunStatus::QUEUED,
    ]);

    Queue::fake();

    Livewire::actingAs($user)
        ->test('pages::servers.verification', ['server' => $server])
        ->call('runVerificationNow');

    Queue::assertNotPushed(RunVerificationNowJob::class);
});

it('trigger while a run is RUNNING is a no-op (no second dispatch)', function (): void {
    $user = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $user->id]);

    // Pre-create a RUNNING run
    VerificationRun::create([
        'server_id' => $server->id,
        'kind' => VerificationRunKind::RESTORE_TEST,
        'status' => VerificationRunStatus::RUNNING,
        'started_at' => now(),
    ]);

    Queue::fake();

    Livewire::actingAs($user)
        ->test('pages::servers.verification', ['server' => $server])
        ->call('runVerificationNow');

    Queue::assertNotPushed(RunVerificationNowJob::class);
});

it('trigger while an INTEGRITY run is QUEUED is a no-op (no second dispatch)', function (): void {
    $user = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $user->id]);

    // Pre-create a QUEUED INTEGRITY run
    VerificationRun::create([
        'server_id' => $server->id,
        'kind' => VerificationRunKind::INTEGRITY,
        'status' => VerificationRunStatus::QUEUED,
    ]);

    Queue::fake();

    Livewire::actingAs($user)
        ->test('pages::servers.verification', ['server' => $server])
        ->call('runIntegrityCheckNow');

    Queue::assertNotPushed(RunVerificationNowJob::class);
});

it('trigger while an INTEGRITY run is RUNNING is a no-op (no second dispatch)', function (): void {
    $user = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $user->id]);

    // Pre-create a RUNNING INTEGRITY run
    VerificationRun::create([
        'server_id' => $server->id,
        'kind' => VerificationRunKind::INTEGRITY,
        'status' => VerificationRunStatus::RUNNING,
        'started_at' => now(),
    ]);

    Queue::fake();

    Livewire::actingAs($user)
        ->test('pages::servers.verification', ['server' => $server])
        ->call('runIntegrityCheckNow');

    Queue::assertNotPushed(RunVerificationNowJob::class);
});

it('server show page renders the verification link', function (): void {
    $user = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $user->id]);

    $this->actingAs($user)
        ->get(route('servers.show', $server))
        ->assertOk()
        ->assertSee(route('servers.verification', $server));
});
