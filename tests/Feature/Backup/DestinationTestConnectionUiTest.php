<?php

use App\Enums\BackupDriver;
use App\Enums\DestinationCheckStatus;
use App\Enums\DestinationProbePhase;
use App\Enums\ServerConnectionStatus;
use App\Models\BackupDestination;
use App\Models\BackupRepository;
use App\Models\Server;
use App\Models\User;
use App\Services\Backup\DestinationCheckResult;
use App\Services\Backup\DestinationConnectionTester;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;

/**
 * GF-26b — the connection test on the Destinations create/edit modals.
 *
 * The probe itself is GF-26a's (DestinationConnectionTester), so these tests
 * stub the tester and assert on the two things this layer owns: what the form
 * hands it (a transient destination, with edit-mode credential fallback) and
 * what the user is shown (the three verdicts, verbatim).
 *
 * A stubbed tester also keeps the test hermetic — no ServerExecutor, no SSH,
 * no docker.
 */
uses(RefreshDatabase::class);

/**
 * The opening <select> tag carrying the probe's server picker, so assertions
 * can talk about that control's `disabled` attribute and not about any other
 * select — nor about the `disabled:` Tailwind variants in its class list.
 */
function probeServerSelectTag(string $html): string
{
    preg_match('/<select[^>]*data-test="test-connection-server"[^>]*>/', $html, $matches);

    return $matches[0] ?? '';
}

/**
 * Every opening <button> tag carrying the probe's trigger (one per modal).
 *
 * @return list<string>
 */
function probeButtonTags(string $html): array
{
    preg_match_all('/<button[^>]*data-test="test-connection-button"[^>]*>/', $html, $matches);

    return $matches[0];
}
it('renders each verdict verbatim, persisting and queueing nothing', function (
    DestinationCheckResult $result,
    string $expected,
): void {
    Queue::fake();

    $user = User::factory()->create();
    $server = Server::factory()->for($user)->create(['name' => 'Web Host']);
    $destination = BackupDestination::factory()->create(['user_id' => $user->id]);
    backup_repository_for($server, $destination);
    $this->actingAs($user);

    $calls = [];
    bindProbeTester($result, $calls);

    Livewire::test('pages::backups.destinations')
        ->call('edit', $destination)
        ->set('name', 'Offsite')
        ->set('driver', BackupDriver::S3->value)
        ->set('endpoint', 'acct.example.com')
        ->set('bucket', 'stratum-backups')
        ->set('region', 'us-east-1')
        ->set('accessKey', 'AKIATYPED')
        ->set('secretKey', 'typed-secret')
        ->set('path_prefix', 'acct/stratum-backups')
        ->set('testServerId', (string) $server->id)
        ->call('testConnection')
        ->assertOk()
        ->assertSee($expected)
        ->assertSeeHtml('data-test="test-connection-result"');

    // The probe is a read, in-request, and nothing it saw may leak into storage.
    Queue::assertNothingPushed();
    $this->assertDatabaseCount('backup_destinations', 1);
    $this->assertDatabaseCount('backups', 0);

    expect($calls)->toHaveCount(1)
        ->and($calls[0]['server']->is($server))->toBeTrue()
        ->and($calls[0]['destination'])->toBeInstanceOf(BackupDestination::class)
        ->and($calls[0]['destination']->exists)->toBeFalse()
        ->and($calls[0]['destination']->name)->toBe('Offsite')
        ->and($calls[0]['destination']->endpoint)->toBe('acct.example.com')
        ->and($calls[0]['destination']->bucket)->toBe('stratum-backups')
        ->and($calls[0]['destination']->region)->toBe('us-east-1')
        ->and($calls[0]['destination']->path_prefix)->toBe('acct/stratum-backups')
        ->and($calls[0]['destination']->access_key)->toBe('AKIATYPED')
        ->and($calls[0]['destination']->secret_key)->toBe('typed-secret');
})->with([
    'initialized' => fn () => [
        DestinationCheckResult::initialized(),
        'Connected — repository initialized',
    ],
    'uninitialized' => fn () => [
        DestinationCheckResult::uninitialized(),
        'Connected — repository will be initialized on first backup',
    ],
    'failed' => fn () => [
        DestinationCheckResult::failed('restic: unable to open config file: /repository'),
        'Failed: restic: unable to open config file: /repository',
    ],
]);

it('probes the stored secrets when the edit form leaves them blank, and typed ones when it does not', function (): void {
    $user = User::factory()->create();
    $server = Server::factory()->for($user)->create();
    $destination = BackupDestination::factory()->create([
        'user_id' => $user->id,
        'access_key' => 'AKIASTORED',
        'secret_key' => 'stored-secret',
    ]);
    backup_repository_for($server, $destination);
    $this->actingAs($user);

    $calls = [];
    bindProbeTester(DestinationCheckResult::uninitialized(), $calls);

    // Edit() blanks every credential field: blank means "unchanged", so the
    // probe has to be given the stored (decrypted) values, not nulls.
    Livewire::test('pages::backups.destinations')
        ->call('edit', $destination)
        ->set('testServerId', (string) $server->id)
        ->call('testConnection')
        ->assertOk()
        ->assertSee('Connected — repository will be initialized on first backup');

    expect($calls)->toHaveCount(1)
        ->and($calls[0]['destination']->access_key)->toBe('AKIASTORED')
        ->and($calls[0]['destination']->secret_key)->toBe('stored-secret');

    // A retyped key is what the user wants tested, and only that key.
    $calls = [];

    Livewire::test('pages::backups.destinations')
        ->call('edit', $destination)
        ->set('testServerId', (string) $server->id)
        ->set('secretKey', 'rotated-secret')
        ->call('testConnection')
        ->assertOk();

    expect($calls)->toHaveCount(1)
        ->and($calls[0]['destination']->secret_key)->toBe('rotated-secret')
        ->and($calls[0]['destination']->access_key)->toBe('AKIASTORED')
        ->and($calls[0]['destination']->exists)->toBeFalse();

    // Reading the stored secrets for a probe must not rewrite the row.
    $destination->refresh();
    expect($destination->secret_key)->toBe('stored-secret');
});

it('offers only the current user\'s connected servers', function (): void {
    $user = User::factory()->create();
    Server::factory()->for($user)->create(['name' => 'Alpha Host']);
    Server::factory()->for($user)->create([
        'name' => 'Broken Host',
        'connection_status' => ServerConnectionStatus::FAILED,
    ]);
    Server::factory()->create(['name' => 'Someone Elses Host']);
    $destination = BackupDestination::factory()->create(['user_id' => $user->id]);
    $this->actingAs($user);

    // The connection test renders only on the edit form (editingDestination set);
    // the create form renders none of it.
    $html = Livewire::test('pages::backups.destinations')
        ->call('edit', $destination)
        ->assertSee('Alpha Host')
        ->assertDontSee('Broken Host')
        ->assertDontSee('Someone Elses Host')
        ->html();

    // Both modals render server-side; on edit the shared editingDestination is
    // set, so each modal carries a picker, neither disabled.
    expect(substr_count($html, 'data-test="test-connection-server"'))->toBe(2)
        ->and(probeServerSelectTag($html))->not->toContain('disabled="disabled"');
});

it('disables the probe and points at adding a server when none is connected', function (): void {
    $user = User::factory()->create();
    $destination = BackupDestination::factory()->create(['user_id' => $user->id]);
    Server::factory()->for($user)->create([
        'name' => 'Broken Host',
        'connection_status' => ServerConnectionStatus::PENDING,
    ]);
    $this->actingAs($user);

    $html = Livewire::test('pages::backups.destinations')
        ->call('edit', $destination)
        ->assertSee('Add a server first')
        ->assertSeeHtml('data-test="test-connection-no-servers"')
        ->html();

    expect(probeServerSelectTag($html))->toContain('disabled="disabled"')
        ->and(probeButtonTags($html))->toHaveCount(2);

    foreach (probeButtonTags($html) as $button) {
        expect($button)->toContain('disabled="disabled"');
    }
});

it('probes nothing when no server is chosen', function (): void {
    $user = User::factory()->create();
    Server::factory()->for($user)->create();
    $this->actingAs($user);

    $calls = [];
    bindProbeTester(DestinationCheckResult::initialized(), $calls);

    Livewire::test('pages::backups.destinations')
        ->call('create')
        ->set('testServerId', '')
        ->call('testConnection')
        ->assertOk()
        ->assertDontSeeHtml('data-test="test-connection-result"');

    expect($calls)->toBe([]);
});

it('refuses to probe a server outside the user\'s connected set', function (): void {
    $user = User::factory()->create();
    $mine = Server::factory()->for($user)->create(['name' => 'Alpha Host']);
    $someoneElses = Server::factory()->create(['name' => 'Victim Host']);
    $this->actingAs($user);

    $calls = [];
    bindProbeTester(DestinationCheckResult::initialized(), $calls);

    Livewire::test('pages::backups.destinations')
        ->call('create')
        ->set('testServerId', (string) $someoneElses->id)
        ->call('testConnection')
        ->assertOk();

    expect($calls)->toBe([]);

    // A server of the user's that has since gone FAILED is equally off-limits.
    $mine->update(['connection_status' => ServerConnectionStatus::FAILED]);

    $calls = [];

    Livewire::test('pages::backups.destinations')
        ->call('create')
        ->set('testServerId', (string) $mine->id)
        ->call('testConnection')
        ->assertOk();

    expect($calls)->toBe([]);
});

it('drops a verdict when the server it came from is changed', function (): void {
    $user = User::factory()->create();
    $first = Server::factory()->for($user)->create(['name' => 'Alpha Host']);
    Server::factory()->for($user)->create(['name' => 'Beta Host']);
    $this->actingAs($user);

    $destination = BackupDestination::factory()->create(['user_id' => $user->id]);
    backup_repository_for($first, $destination);

    $calls = [];
    bindProbeTester(DestinationCheckResult::initialized(), $calls);

    $otherId = Server::query()
        ->where('user_id', $user->id)
        ->where('name', 'Beta Host')
        ->value('id');

    Livewire::test('pages::backups.destinations')
        ->call('edit', $destination)
        ->set('testServerId', (string) $first->id)
        ->call('testConnection')
        ->assertSee('Connected — repository initialized')
        ->set('testServerId', (string) $otherId)
        ->assertSet('testStatus', null)
        ->assertSet('testMessage', null)
        ->assertDontSee('Connected — repository initialized');
});

it('wires the probe for a live round trip in both modals', function (): void {
    $user = User::factory()->create();
    $server = Server::factory()->for($user)->create();
    $destination = BackupDestination::factory()->create(['user_id' => $user->id]);
    $this->actingAs($user);

    // The connection test is absent from the create form (editingDestination is
    // null) and present on the edit form.
    $createHtml = Livewire::test('pages::backups.destinations')
        ->call('create')
        ->html();

    expect(substr_count($createHtml, 'data-test="test-connection-button"'))->toBe(0)
        ->and(substr_count($createHtml, 'data-test="test-connection-server"'))->toBe(0)
        ->and(substr_count($createHtml, 'data-test="test-connection-loading"'))->toBe(0)
        // The explicit wire:loading feedback beside the button...
        ->and(substr_count($createHtml, 'wire:loading wire:target="testConnection"'))->toBe(0);

    $html = Livewire::test('pages::backups.destinations')
        ->call('edit', $destination)
        ->html();

    expect(substr_count($html, 'data-test="test-connection-button"'))->toBe(2)
        ->and(substr_count($html, 'data-test="test-connection-server"'))->toBe(2)
        ->and(substr_count($html, 'data-test="test-connection-loading"'))->toBe(2)
        // The explicit wire:loading feedback beside the button...
        ->and(substr_count($html, 'wire:loading wire:target="testConnection"'))->toBe(2);

    foreach (probeButtonTags($html) as $button) {
        // ...and Flux's own loading state on the button itself, scoped to this
        // action so the two never show each other's spinner. type=button keeps
        // the click out of the surrounding wire:submit form.
        expect($button)
            ->toContain('type="button"')
            ->toContain('wire:click="testConnection"')
            ->toContain('wire:target="testConnection"')
            ->toContain('wire:loading.attr="data-flux-loading"');
    }
});

it('renders the phase name and elapsed seconds in the failure callout', function (): void {
    Queue::fake();

    $user = User::factory()->create();
    $server = Server::factory()->for($user)->create(['name' => 'Web Host']);
    $destination = BackupDestination::factory()->create(['user_id' => $user->id]);
    backup_repository_for($server, $destination);
    $this->actingAs($user);

    $calls = [];
    bindProbeTester(
        DestinationCheckResult::failedAt(DestinationProbePhase::RESTIC, 5000, 'restic: timeout'),
        $calls,
    );

    Livewire::test('pages::backups.destinations')
        ->call('edit', $destination)
        ->set('name', 'Offsite')
        ->set('driver', BackupDriver::S3->value)
        ->set('endpoint', 'acct.example.com')
        ->set('bucket', 'stratum-backups')
        ->set('region', 'us-east-1')
        ->set('accessKey', 'AKIATYPED')
        ->set('secretKey', 'typed-secret')
        ->set('path_prefix', 'acct/stratum-backups')
        ->set('testServerId', (string) $server->id)
        ->call('testConnection')
        ->assertOk()
        ->assertSee('RESTIC')
        ->assertSee('5')
        ->assertSeeHtml('data-test="test-connection-result"');
});

it('renders a phased SSH failure as Failed at SSH after 1 s', function (): void {
    Queue::fake();

    $user = User::factory()->create();
    $server = Server::factory()->for($user)->create(['name' => 'Web Host']);
    $destination = BackupDestination::factory()->create(['user_id' => $user->id]);
    backup_repository_for($server, $destination);
    $this->actingAs($user);

    $calls = [];
    bindProbeTester(
        DestinationCheckResult::failedAt(DestinationProbePhase::SSH, 1000, 'boom'),
        $calls,
    );

    Livewire::test('pages::backups.destinations')
        ->call('edit', $destination)
        ->set('name', 'Offsite')
        ->set('driver', BackupDriver::S3->value)
        ->set('endpoint', 'acct.example.com')
        ->set('bucket', 'stratum-backups')
        ->set('region', 'us-east-1')
        ->set('accessKey', 'AKIATYPED')
        ->set('secretKey', 'typed-secret')
        ->set('path_prefix', 'acct/stratum-backups')
        ->set('testServerId', (string) $server->id)
        ->call('testConnection')
        ->assertOk()
        ->assertSee('Failed at SSH after 1 s: boom')
        ->assertSeeHtml('data-test="test-connection-result"');
});

it('refuses to test an account with no repository for the selected server', function (): void {
    $user = User::factory()->create();
    $server = Server::factory()->for($user)->create(['name' => 'Web Host']);
    $destination = BackupDestination::factory()->create(['user_id' => $user->id]);
    $this->actingAs($user);

    $calls = [];
    bindProbeTester(DestinationCheckResult::initialized(), $calls);

    Livewire::test('pages::backups.destinations')
        ->call('edit', $destination)
        ->set('testServerId', (string) $server->id)
        ->call('testConnection')
        ->assertOk()
        ->assertSet('testStatus', DestinationCheckStatus::FAILED->value)
        ->assertSet('testMessage', __('Save this destination and assign it to the server before testing its repository.'))
        ->assertSet('testPhase', null)
        ->assertSet('testElapsedMs', null)
        ->assertSee('Failed: Save this destination and assign it to the server before testing its repository.')
        ->assertSeeHtml('data-test="test-connection-result"');

    expect($calls)->toBe([]);
});

it('probes the real repository for the selected server', function (): void {
    $user = User::factory()->create();
    $server = Server::factory()->for($user)->create(['name' => 'Web Host']);
    $destination = BackupDestination::factory()->create(['user_id' => $user->id]);
    $repository = backup_repository_for($server, $destination);
    $this->actingAs($user);

    $calls = [];
    $tester = Mockery::mock(DestinationConnectionTester::class);
    $tester->shouldReceive('test')->once()->andReturnUsing(
        function (Server $server, BackupDestination $destination, BackupRepository $repository) use (&$calls): DestinationCheckResult {
            $calls[] = ['server' => $server, 'destination' => $destination, 'repository' => $repository];

            return DestinationCheckResult::uninitialized();
        },
    );

    app()->instance(DestinationConnectionTester::class, $tester);

    Livewire::test('pages::backups.destinations')
        ->call('edit', $destination)
        ->set('testServerId', (string) $server->id)
        ->call('testConnection')
        ->assertOk()
        ->assertSet('testStatus', DestinationCheckStatus::UNINITIALIZED->value);

    expect($calls)->toHaveCount(1)
        ->and($calls[0]['server']->is($server))->toBeTrue();

    expect($calls[0]['repository'])->toBeInstanceOf(BackupRepository::class);
    expect($calls[0]['repository']->getKey())->toBe($repository->getKey());
    expect($calls[0]['repository']->server_id)->toBe($server->id);
    expect($calls[0]['repository']->backup_destination_id)->toBe($destination->id);
});

it('does not render the connection test on the create form', function (): void {
    $user = User::factory()->create();
    $this->actingAs($user);

    Livewire::test('pages::backups.destinations')
        ->call('create')
        ->assertDontSee('Test Connection')
        ->assertDontSeeHtml('data-test="test-connection-result"');
});

it('renders the connection test on the edit form', function (): void {
    $user = User::factory()->create();
    $server = Server::factory()->for($user)->create([
        'name' => 'Web Host',
        'connection_status' => ServerConnectionStatus::CONNECTED,
    ]);
    $destination = BackupDestination::factory()->create(['user_id' => $user->id]);
    $this->actingAs($user);

    Livewire::test('pages::backups.destinations')
        ->call('edit', $destination)
        ->set('testServerId', (string) $server->id)
        ->call('testConnection')
        ->assertSee('Test Connection')
        ->assertSeeHtml('data-test="test-connection-result"');
});

it('a non-owner cannot forge the editingDestination selector to probe another account', function (): void {
    $user = User::factory()->create();
    $otherUser = User::factory()->create();
    $otherDestination = BackupDestination::factory()->create(['user_id' => $otherUser->id]);

    $this->actingAs($user);

    $calls = [];
    bindProbeTester(DestinationCheckResult::initialized(), $calls);

    $this->expectException(CannotUpdateLockedPropertyException::class);
    Livewire::test('pages::backups.destinations')
        ->set('editingDestination', $otherDestination)
        ->call('testConnection');

    expect($calls)->toBe([]);
});

it('a non-owner cannot probe a destination they do not own, and the probe does not run', function (): void {
    $user = User::factory()->create();
    $otherUser = User::factory()->create();
    $destination = BackupDestination::factory()->create(['user_id' => $otherUser->id]);
    $server = Server::factory()->for($user)->create([
        'name' => 'Web Host',
        'connection_status' => ServerConnectionStatus::CONNECTED,
    ]);
    $this->actingAs($user);

    $calls = [];
    bindProbeTester(DestinationCheckResult::initialized(), $calls);

    Livewire::test('pages::backups.destinations', ['editingDestination' => $destination])
        ->set('testServerId', (string) $server->id)
        ->call('testConnection')
        ->assertForbidden();

    expect($calls)->toBe([]);
});
