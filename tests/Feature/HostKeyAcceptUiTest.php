<?php

use App\Enums\ServerConnectionStatus;
use App\Models\Server;
use App\Models\User;
use Livewire\Livewire;

test('the server show page displays the stored host key fingerprint when present', function (): void {
    $user = User::factory()->create();
    $server = Server::factory()->create([
        'user_id' => $user->id,
        'host_key_fingerprint' => 'SHA256:abc123def456',
    ]);

    $this->actingAs($user)
        ->get(route('servers.show', $server))
        ->assertOk()
        ->assertSee('SHA256:abc123def456');
});

test('the server show page does not display host key fingerprint when null', function (): void {
    $user = User::factory()->create();
    $server = Server::factory()->create([
        'user_id' => $user->id,
        'host_key_fingerprint' => null,
    ]);

    $this->actingAs($user)
        ->get(route('servers.show', $server))
        ->assertOk()
        ->assertDontSee('Host key fingerprint:');
});

test('accept new host key button appears when scan failed due to host key mismatch', function (): void {
    $user = User::factory()->create();
    $server = Server::factory()->create([
        'user_id' => $user->id,
        'connection_status' => ServerConnectionStatus::HOST_KEY_MISMATCH,
        'last_scan_error' => 'Scan failed unexpectedly: Host key for example.com has changed. Expected SHA256:old, got SHA256:new',
        'host_key_fingerprint' => 'SHA256:old',
    ]);

    $this->actingAs($user)
        ->get(route('servers.show', $server))
        ->assertOk()
        // The danger callout must still render for the structured status: the
        // operator sees last_scan_error + Retry scan rather than just the affordance.
        ->assertSee('data-test="scan-failed"', escape: false)
        ->assertSee('data-test="retry-scan"', escape: false)
        ->assertSee('Accept new host key')
        ->assertSee('data-test="accept-host-key"', escape: false);
});

test('accept new host key button does not appear for other failure reasons', function (): void {
    $user = User::factory()->create();
    $server = Server::factory()->create([
        'user_id' => $user->id,
        'connection_status' => ServerConnectionStatus::FAILED,
        'last_scan_error' => 'Could not connect to the host. Check the hostname and SSH port.',
        'host_key_fingerprint' => 'SHA256:abc123',
    ]);

    $this->actingAs($user)
        ->get(route('servers.show', $server))
        ->assertOk()
        // flux:modal markup is always in the DOM (open/close is client-side), so the
        // modal's heading/label can never be assertDontSee'd — prove the trigger's
        // absence via its wire:click and data-test instead.
        ->assertDontSee('confirmAcceptHostKey')
        ->assertDontSee('data-test="accept-host-key"', escape: false);
});

test('accept new host key button does not appear when scan is connected', function (): void {
    $user = User::factory()->create();
    $server = Server::factory()->create([
        'user_id' => $user->id,
        'connection_status' => ServerConnectionStatus::CONNECTED,
        'host_key_fingerprint' => 'SHA256:abc123',
    ]);

    $this->actingAs($user)
        ->get(route('servers.show', $server))
        ->assertOk()
        // flux:modal markup is always in the DOM (open/close is client-side), so the
        // modal's heading/label can never be assertDontSee'd — prove the trigger's
        // absence via its wire:click and data-test instead.
        ->assertDontSee('confirmAcceptHostKey')
        ->assertDontSee('data-test="accept-host-key"', escape: false);
});

test('acceptHostKey action clears the host_key_fingerprint and shows success toast', function (): void {
    $user = User::factory()->create();
    $server = Server::factory()->create([
        'user_id' => $user->id,
        'connection_status' => ServerConnectionStatus::HOST_KEY_MISMATCH,
        'last_scan_error' => 'Scan failed unexpectedly: Host key for example.com has changed. Expected SHA256:old, got SHA256:new',
        'host_key_fingerprint' => 'SHA256:old',
    ]);

    $this->actingAs($user);

    Livewire::test('pages::servers.show', ['server' => $server])
        ->call('confirmAcceptHostKey')
        ->assertSet('showAcceptHostKeyModal', true)
        ->call('acceptHostKey')
        ->assertHasNoErrors()
        ->assertDispatched('toast-show', fn ($name, $params): bool => ($params['dataset']['variant'] ?? null) === 'success'
            && str_contains($params['slots']['text'], 'Host key cleared')
        );

    expect($server->refresh()->host_key_fingerprint)->toBeNull();
});

test('a non-owner gets 403 when trying to accept host key', function (): void {
    $owner = User::factory()->create();
    $server = Server::factory()->create([
        'user_id' => $owner->id,
        'connection_status' => ServerConnectionStatus::HOST_KEY_MISMATCH,
        'last_scan_error' => 'Scan failed unexpectedly: Host key for example.com has changed. Expected SHA256:old, got SHA256:new',
        'host_key_fingerprint' => 'SHA256:old',
    ]);

    $this->actingAs(User::factory()->create())
        ->get(route('servers.show', $server))
        ->assertForbidden();
});

test('accept host key requires modal confirmation - no one-click clear path', function (): void {
    $user = User::factory()->create();
    $server = Server::factory()->create([
        'user_id' => $user->id,
        'connection_status' => ServerConnectionStatus::HOST_KEY_MISMATCH,
        'last_scan_error' => 'Scan failed unexpectedly: Host key for example.com has changed. Expected SHA256:old, got SHA256:new',
        'host_key_fingerprint' => 'SHA256:old',
    ]);

    $this->actingAs($user);

    // acceptHostKey() is guarded by showAcceptHostKeyModal — calling it directly
    // with the modal never opened is a no-op; only the modal's confirm submit
    // (wire:submit="acceptHostKey" inside flux:modal) can clear the fingerprint.
    Livewire::test('pages::servers.show', ['server' => $server])
        ->call('acceptHostKey')
        ->assertHasNoErrors();

    expect($server->refresh()->host_key_fingerprint)->toBe('SHA256:old');
});

test('after accepting host key, the next scan re-captures the fingerprint', function (): void {
    $user = User::factory()->create();
    $server = Server::factory()->create([
        'user_id' => $user->id,
        'connection_status' => ServerConnectionStatus::HOST_KEY_MISMATCH,
        'last_scan_error' => 'Scan failed unexpectedly: Host key for example.com has changed. Expected SHA256:old, got SHA256:new',
        'host_key_fingerprint' => 'SHA256:old',
    ]);

    $this->actingAs($user);

    // Clear the fingerprint via the accept action
    Livewire::test('pages::servers.show', ['server' => $server])
        ->call('confirmAcceptHostKey')
        ->call('acceptHostKey')
        ->assertHasNoErrors();

    expect($server->refresh()->host_key_fingerprint)->toBeNull();

    // Now simulate a new scan - the executor's verifyHostKey will re-capture
    // This is tested at the executor level in SshServerExecutorTest.php
    // Here we just verify the column is null and ready for re-capture
    $server->update(['connection_status' => ServerConnectionStatus::CONNECTING]);
    expect($server->host_key_fingerprint)->toBeNull();
});

test('accept host key modal shows current stored fingerprint', function (): void {
    $user = User::factory()->create();
    $server = Server::factory()->create([
        'user_id' => $user->id,
        'connection_status' => ServerConnectionStatus::HOST_KEY_MISMATCH,
        'last_scan_error' => 'Scan failed unexpectedly: Host key for example.com has changed. Expected SHA256:old, got SHA256:new',
        'host_key_fingerprint' => 'SHA256:abc123def456',
    ]);

    $this->actingAs($user)
        ->get(route('servers.show', $server))
        ->assertOk();

    Livewire::test('pages::servers.show', ['server' => $server])
        ->call('confirmAcceptHostKey')
        ->assertSee('SHA256:abc123def456');
});

test('accept new host key button does not appear for FAILED with mismatch-looking error (fail-closed)', function (): void {
    $user = User::factory()->create();
    $server = Server::factory()->create([
        'user_id' => $user->id,
        'connection_status' => ServerConnectionStatus::FAILED,
        'last_scan_error' => 'Scan failed unexpectedly: Host key for example.com has changed. Expected SHA256:old, got SHA256:new',
        'host_key_fingerprint' => 'SHA256:old',
    ]);

    $this->actingAs($user)
        ->get(route('servers.show', $server))
        ->assertOk()
        // FAILED with mismatch-looking error text must NOT get the accept affordance
        ->assertDontSee('confirmAcceptHostKey')
        ->assertDontSee('data-test="accept-host-key"', escape: false);
});
