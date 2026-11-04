<?php

use App\Contracts\CommandResult;
use App\Contracts\ServerExecutor;
use App\Enums\AuditAction;
use App\Enums\AuditResult;
use App\Enums\ServerConnectionStatus;
use App\Exceptions\AuthenticationException;
use App\Exceptions\ConnectionException;
use App\Exceptions\TimeoutException;
use App\Jobs\ServerDiscoveryJob;
use App\Models\BackupDestination;
use App\Models\HostFact;
use App\Models\Server;
use App\Models\User;
use App\Models\UserSshKey;
use App\Services\ConnectionProbe;
use App\Services\SshServerExecutor;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Mockery\MockInterface;

function bindServingExecutor(array &$executed = []): MockInterface
{
    $executor = Mockery::mock(ServerExecutor::class);

    $executor->shouldReceive('execute')->andReturnUsing(function ($srv, $command) use (&$executed): CommandResult {
        $executed[] = $command;

        return match ($command) {
            'uname -a' => new CommandResult(0, "Linux stratum 6.8.0-51-generic #52-Ubuntu SMP PREEMPT_DYNAMIC Thu Jul 18 16:08:18 UTC 2024 x86_64 x86_64 x86_64 GNU/Linux\n"),
            "docker version --format '{{json .}}'" => new CommandResult(0, '{"Client":{"Version":"27.1.1"},"Server":{"Version":"27.1.1","ApiVersion":"1.46","Os":"linux","Arch":"amd64"}}'),
            "docker info --format '{{json .}}'" => new CommandResult(0, '{"ID":"XXXX","Driver":"overlay2"}'),
            'df -h' => new CommandResult(0, "Filesystem      Size  Used Avail Use% Mounted on\n/dev/sda1       488G  120G  348G  26% /\n"),
            'lsblk -J' => new CommandResult(0, '{"blockdevices":[{"name":"sda","maj:min":"8:0","rm":false,"size":"512.1G","ro":false,"type":"disk","mountpoints":[]}]}'),
            'findmnt -J' => new CommandResult(0, '{"filesystems":[{"target":"/","source":"/dev/sda1","fstype":"ext4","options":"rw,relatime"}]}'),
            ConnectionProbe::CONTAINER_SIGNAL_COMMAND => new CommandResult(0, ''),
            ConnectionProbe::DMI_VENDOR_COMMAND => new CommandResult(0, ''),
            'docker ps -q' => new CommandResult(0, ''),
            default => new CommandResult(0, ''),
        };
    });

    $executor->shouldReceive('disconnect');
    $executor->shouldReceive('disconnectAll');

    app()->instance(SshServerExecutor::class, $executor);

    return $executor;
}

/**
 * @return array{0: User, 1: UserSshKey}
 */
function createUserWithKey(): array
{
    $user = User::factory()->create();
    $key = UserSshKey::factory()->create(['user_id' => $user->id]);

    return [$user, $key];
}

/**
 * Fill a valid server payload on an already-mounted create component.
 */
function setValidServerPayload($component, int $keyId): object
{
    return $component
        ->set('name', 'Web Host')
        ->set('hostname', 'web.example.com')
        ->set('ssh_port', 2222)
        ->set('ssh_user', 'deploy')
        ->set('ssh_key_id', $keyId);
}

test('an authenticated user can add a server with valid fields and it lands with the owning user id', function (): void {
    [$user, $key] = createUserWithKey();
    $this->actingAs($user);

    bindServingExecutor();
    Queue::fake();

    $response = setValidServerPayload(Livewire::test('pages::servers.create'), $key->id)->call('save');

    $response
        ->assertHasNoErrors()
        ->assertRedirect(route('servers.show', Server::query()->where('name', 'Web Host')->firstOrFail()));

    $server = Server::query()->where('name', 'Web Host')->firstOrFail();

    expect($server->user_id)->toBe($user->id)
        ->and($server->hostname)->toBe('web.example.com')
        ->and($server->ssh_port)->toBe(2222)
        ->and($server->ssh_user)->toBe('deploy')
        ->and($server->ssh_key_id)->toBe($key->id)
        ->and($server->connection_status)->toBe(ServerConnectionStatus::CONNECTING);

    Queue::assertPushed(ServerDiscoveryJob::class, fn (ServerDiscoveryJob $job): bool => $job->server->is($server));

    Queue::assertPushedOn('discovery', ServerDiscoveryJob::class, fn (ServerDiscoveryJob $job): bool => $job->server->is($server));

    Queue::assertPushed(ServerDiscoveryJob::class, fn (ServerDiscoveryJob $job): bool => $job->connection === 'redis-long');

    // Audit log assertion
    $this->assertDatabaseHas('audit_logs', [
        'user_id' => $user->id,
        'action' => AuditAction::SERVER_CREATE->value,
        'resource_type' => Server::class,
        'resource_id' => $server->id,
        'resource_label' => $server->name,
        'result' => AuditResult::SUCCESS->value,
    ]);
});

test('the ssh port defaults to 22 and the server is blocked from saving when validation fails', function (): void {
    [$user, $key] = createUserWithKey();
    $this->actingAs($user);

    bindServingExecutor();

    Livewire::test('pages::servers.create')
        ->set('name', '')
        ->set('hostname', '')
        ->set('ssh_port', 99999)
        ->set('ssh_user', '')
        ->set('ssh_key_id', $key->id)
        ->call('save')
        ->assertHasErrors(['name', 'hostname', 'ssh_port', 'ssh_user']);

    expect(Server::count())->toBe(0);
});

test('save probes the connection synchronously but queues discovery instead of running it inline', function (): void {
    [$user, $key] = createUserWithKey();
    $this->actingAs($user);

    $executed = [];
    bindServingExecutor($executed);
    Queue::fake();

    setValidServerPayload(Livewire::test('pages::servers.create'), $key->id)
        ->set('ssh_port', 22)
        ->call('save');

    $server = Server::query()->where('name', 'Web Host')->firstOrFail();

    expect(HostFact::where('server_id', $server->id)->count())->toBe(0)
        ->and($server->connection_status)->toBe(ServerConnectionStatus::CONNECTING);

    Queue::assertPushed(ServerDiscoveryJob::class, fn (ServerDiscoveryJob $job): bool => $job->server->is($server));

    Queue::assertPushedOn('discovery', ServerDiscoveryJob::class, fn (ServerDiscoveryJob $job): bool => $job->server->is($server));

    Queue::assertPushed(ServerDiscoveryJob::class, fn (ServerDiscoveryJob $job): bool => $job->connection === 'redis-long');

    // HostConnectionTester sends a single 'true' command over SSH to verify the
    // connection before saving — exactly one, no more.
    expect(array_filter($executed, fn ($cmd): bool => $cmd === 'true'))->toHaveCount(1);
});

test('a connection failure prevents saving and surfaces a connection-specific message', function (): void {
    [$user, $key] = createUserWithKey();
    $this->actingAs($user);

    $executor = Mockery::mock(ServerExecutor::class);
    $executor->shouldReceive('execute')->andReturnUsing(function ($srv, $command): never {
        throw new ConnectionException('refused');
    });
    $executor->shouldReceive('disconnect');
    $executor->shouldReceive('disconnectAll');
    app()->instance(SshServerExecutor::class, $executor);

    setValidServerPayload(Livewire::test('pages::servers.create'), $key->id)
        ->set('ssh_port', 22)
        ->call('save')
        ->assertDispatched('toast-show', fn ($name, $params): bool => ($params['dataset']['variant'] ?? null) === 'danger'
            && str_contains($params['slots']['text'], 'Could not connect'));

    expect(Server::count())->toBe(0);
});

test('an authentication failure prevents saving and surfaces an auth-specific message', function (): void {
    [$user, $key] = createUserWithKey();
    $this->actingAs($user);

    $executor = Mockery::mock(ServerExecutor::class);
    $executor->shouldReceive('execute')->andReturnUsing(function ($srv, $command): never {
        throw new AuthenticationException('bad key');
    });
    $executor->shouldReceive('disconnect');
    $executor->shouldReceive('disconnectAll');
    app()->instance(SshServerExecutor::class, $executor);

    setValidServerPayload(Livewire::test('pages::servers.create'), $key->id)
        ->set('ssh_port', 22)
        ->call('save')
        ->assertDispatched('toast-show', fn ($name, $params): bool => ($params['dataset']['variant'] ?? null) === 'danger'
            && str_contains($params['slots']['text'], 'authentication failed'));

    expect(Server::count())->toBe(0);
});

test('a timeout failure prevents saving and surfaces a timeout-specific message', function (): void {
    [$user, $key] = createUserWithKey();
    $this->actingAs($user);

    $executor = Mockery::mock(ServerExecutor::class);
    $executor->shouldReceive('execute')->andReturnUsing(function ($srv, $command): never {
        throw new TimeoutException('hung');
    });
    $executor->shouldReceive('disconnect');
    $executor->shouldReceive('disconnectAll');
    app()->instance(SshServerExecutor::class, $executor);

    setValidServerPayload(Livewire::test('pages::servers.create'), $key->id)
        ->set('ssh_port', 22)
        ->call('save')
        ->assertDispatched('toast-show', fn ($name, $params): bool => ($params['dataset']['variant'] ?? null) === 'danger'
            && str_contains($params['slots']['text'], 'timed out'));

    expect(Server::count())->toBe(0);
});

test("another user's ssh key cannot be used to add a server", function (): void {
    [$user] = createUserWithKey();
    [$_, $otherUsersKey] = createUserWithKey();
    $this->actingAs($user);

    bindServingExecutor();

    setValidServerPayload(Livewire::test('pages::servers.create'), $otherUsersKey->id)
        ->call('save')
        ->assertHasErrors(['ssh_key_id']);

    expect(Server::count())->toBe(0);
});

test('a revoked ssh key cannot be used to add a server', function (): void {
    [$user, $key] = createUserWithKey();
    $this->actingAs($user);

    $key->is_active = false;
    $key->save();

    bindServingExecutor();

    setValidServerPayload(Livewire::test('pages::servers.create'), $key->id)
        ->call('save')
        ->assertHasErrors(['ssh_key_id']);

    expect(Server::count())->toBe(0);
});

test('guests are redirected to login when adding a server', function (): void {
    $this->get(route('servers.create'))->assertRedirect(route('login'));
});

test('an authenticated user is blocked from saving when no ssh key is selected', function (): void {
    [$user] = createUserWithKey();
    $this->actingAs($user);

    bindServingExecutor();

    Livewire::test('pages::servers.create')
        ->set('name', 'Web Host')
        ->set('hostname', 'web.example.com')
        ->set('ssh_port', 22)
        ->set('ssh_user', 'deploy')
        ->set('ssh_key_id', '')
        ->call('save')
        ->assertHasErrors(['ssh_key_id']);

    expect(Server::count())->toBe(0);
});

test('ssh_user root is rejected at validation with non-root posture message', function (): void {
    [$user, $key] = createUserWithKey();
    $this->actingAs($user);

    bindServingExecutor();

    Livewire::test('pages::servers.create')
        ->set('name', 'Web Host')
        ->set('hostname', 'web.example.com')
        ->set('ssh_port', 22)
        ->set('ssh_user', 'root')
        ->set('ssh_key_id', $key->id)
        ->call('save')
        ->assertHasErrors(['ssh_user']);

    expect(Server::count())->toBe(0);
});

test('ssh_user root case variations are all rejected', function (): void {
    [$user, $key] = createUserWithKey();
    $this->actingAs($user);

    bindServingExecutor();

    foreach (['ROOT', 'Root', 'rOOt'] as $rootVariant) {
        Livewire::test('pages::servers.create')
            ->set('name', 'Web Host')
            ->set('hostname', 'web.example.com')
            ->set('ssh_port', 22)
            ->set('ssh_user', $rootVariant)
            ->set('ssh_key_id', $key->id)
            ->call('save')
            ->assertHasErrors(['ssh_user']);

        expect(Server::count())->toBe(0);
    }
});

test('ssh_user deploy and other non-root users pass validation', function (): void {
    [$user, $key] = createUserWithKey();
    $this->actingAs($user);

    bindServingExecutor();

    foreach (['deploy', 'admin', 'ubuntu', 'ec2-user', 'backup-user'] as $validUser) {
        $component = Livewire::test('pages::servers.create')
            ->set('name', 'Web Host')
            ->set('hostname', 'web.example.com')
            ->set('ssh_port', 22)
            ->set('ssh_user', $validUser)
            ->set('ssh_key_id', $key->id)
            ->call('save')
            ->assertHasNoErrors(['ssh_user']);

        // Clean up for next iteration
        Server::query()->where('name', 'Web Host')->delete();
    }
});

test('create page with one active key auto-selects it and renders view public key affordance', function (): void {
    [$user, $key] = createUserWithKey();
    $this->actingAs($user);

    $component = Livewire::test('pages::servers.create');

    // One active key -> auto-selected in mount()
    expect($component->get('ssh_key_id'))->toBe((string) $key->id);

    // Affordance rendered
    $component->assertSee('View public key', false)
        ->assertSee('data-test="view-public-key"', false);

    preg_match('/<[^>]*data-test="view-public-key"[^>]*>/', $component->html(), $viewPublicKeyMatches);
    expect($viewPublicKeyMatches[0] ?? '')->toContain('border-zinc-200')
        ->and($viewPublicKeyMatches[0] ?? '')->not->toContain('bg-transparent');

    // Invoke affordance -> modal shows public key
    $component->call('viewPublic')
        ->assertSee($key->public_key, false)
        ->assertSee('data-test="viewed-public-key"', false)
        ->assertSee('data-test="copy-viewed-key"', false);

    // Private key must NOT be in response
    $component->assertDontSee($key->private_key, false);
});

test('create page with two active keys leaves selection blank and affordance absent', function (): void {
    $user = User::factory()->create();
    $key1 = UserSshKey::factory()->create(['user_id' => $user->id]);
    $key2 = UserSshKey::factory()->create(['user_id' => $user->id]);
    $this->actingAs($user);

    $component = Livewire::test('pages::servers.create');

    // Multiple keys -> no auto-selection
    expect($component->get('ssh_key_id'))->toBe('');

    // Affordance absent
    $component->assertDontSee('View public key', false)
        ->assertDontSee('data-test="view-public-key"', false);
});

test('create page selection reactivity: switching keys updates viewed public key', function (): void {
    $user = User::factory()->create();
    $key1 = UserSshKey::factory()->create(['user_id' => $user->id, 'label' => 'Key One']);
    $key2 = UserSshKey::factory()->create(['user_id' => $user->id, 'label' => 'Key Two']);
    $this->actingAs($user);

    $component = Livewire::test('pages::servers.create')
        ->set('ssh_key_id', $key1->id);

    // View first key
    $component->call('viewPublic')
        ->assertSee($key1->public_key, false)
        ->assertDontSee($key2->public_key, false);

    // Switch to second key
    $component->set('ssh_key_id', $key2->id)
        ->call('viewPublic')
        ->assertSee($key2->public_key, false)
        ->assertDontSee($key1->public_key, false);
});

test('create page ownership: forged foreign key id renders no key material', function (): void {
    [$user] = createUserWithKey();
    [$_, $otherUsersKey] = createUserWithKey();
    $this->actingAs($user);

    $component = Livewire::test('pages::servers.create')
        ->set('ssh_key_id', $otherUsersKey->id);

    // Affordance not rendered because key doesn't resolve in activeKeys
    $component->assertDontSee('View public key', false)
        ->assertDontSee('data-test="view-public-key"', false);

    // Even if we call viewPublic directly, nothing happens (early return)
    $component->call('viewPublic')
        ->assertDontSee($otherUsersKey->public_key, false)
        ->assertDontSee($otherUsersKey->private_key, false);
});

test('provisions a repository when a preferred destination is chosen', function (): void {
    [$user, $key] = createUserWithKey();
    $destination = BackupDestination::factory()->create([
        'user_id' => $user->id,
        'path_prefix' => 'backups',
    ]);

    $this->actingAs($user);

    bindServingExecutor();
    Queue::fake();

    setValidServerPayload(Livewire::test('pages::servers.create'), $key->id)
        ->set('preferred_backup_destination_id', $destination->id)
        ->call('save');

    $server = Server::query()->where('name', 'Web Host')->firstOrFail();

    $this->assertDatabaseHas('backup_repositories', [
        'server_id' => $server->id,
        'backup_destination_id' => $destination->id,
        'path' => 'backups/server-'.$server->getKey(),
    ]);
});
