<?php

use App\Models\HostFact;
use App\Models\Server;
use App\Models\User;
use App\Services\Reports\ReportSnapshotBuilder;
use App\Services\Verification\RecoveryScoreCalculator;
use App\Services\Verification\VerificationCadence;
use Livewire\Livewire;

test('servers show page header wraps on mobile and button cluster wraps', function (): void {
    $user = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $user->id, 'name' => 'Test Server', 'hostname' => 'test.example.com']);

    // Need host fact to avoid "not probed yet" callout
    $hostFact = HostFact::factory()->create([
        'server_id' => $server->id,
        'os' => 'Linux',
        'kernel' => '6.8.0-51-generic',
        'docker_version' => '27.1.1',
        'probed_at' => now()->subDay(),
    ]);

    $component = Livewire::actingAs($user)
        ->test('pages::servers.show', ['server' => $server])
        ->assertStatus(200);

    $html = $component->html();

    // Assert header container has the new responsive classes (anchored to the header div with breadcrumbs as sibling)
    expect(preg_match('/class="[^"]*flex flex-col gap-3 items-start[^"]*sm:flex-row[^"]*sm:items-start[^"]*sm:justify-between[^"]*sm:gap-4[^"]*"/', $html))->toBe(1);

    // Assert button cluster has flex-wrap
    expect(preg_match('/class="[^"]*flex flex-wrap items-center gap-2[^"]*"/', $html))->toBe(1);
});

test('servers report page header wraps on mobile and button cluster wraps', function (): void {
    $user = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $user->id]);
    $calculator = app(RecoveryScoreCalculator::class);
    $cadence = app(VerificationCadence::class);
    $builder = new ReportSnapshotBuilder($calculator, $cadence);
    $report = $builder->build($server);

    $component = Livewire::actingAs($user)
        ->test('pages::servers.report', ['server' => $server, 'report' => $report])
        ->assertStatus(200);

    $html = $component->html();

    // Assert header container has the new responsive classes (anchored to the header div with breadcrumbs as sibling)
    expect(preg_match('/class="[^"]*flex flex-col gap-3 items-start[^"]*sm:flex-row[^"]*sm:items-center[^"]*sm:justify-between[^"]*mb-4 print:hidden[^"]*"/', $html))->toBe(1);

    // Assert button cluster has flex-wrap
    expect(preg_match('/class="[^"]*flex flex-wrap items-center gap-2[^"]*"/', $html))->toBe(1);
});

test('servers index page header wraps on mobile', function (): void {
    $user = User::factory()->create();
    $this->actingAs($user);

    $component = Livewire::test('pages::servers.index')
        ->assertStatus(200);

    $html = $component->html();

    // Assert header container has the new responsive classes
    expect(preg_match('/class="[^"]*flex flex-col gap-3 items-start[^"]*sm:flex-row[^"]*sm:items-center[^"]*sm:justify-between[^"]*"/', $html))->toBe(1);
});

test('backup destinations page header wraps on mobile', function (): void {
    $user = User::factory()->create();
    $this->actingAs($user);

    $component = Livewire::test('pages::backups.destinations')
        ->assertStatus(200);

    $html = $component->html();

    // Assert header container has the new responsive classes (anchored to the header div with "Backups" heading as sibling)
    expect(preg_match('/class="[^"]*flex flex-col gap-3 items-start[^"]*sm:flex-row[^"]*sm:items-center[^"]*sm:justify-between[^"]*mb-6[^"]*"/', $html))->toBe(1);
});
