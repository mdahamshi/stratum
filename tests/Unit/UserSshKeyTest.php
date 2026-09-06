<?php

use App\Models\Server;
use App\Models\User;
use App\Models\UserSshKey;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

it('stores the private key encrypted at rest', function (): void {
    $key = UserSshKey::factory()->create();

    $plaintext = $key->private_key;
    $raw = DB::table('user_ssh_keys')->where('id', $key->id)->value('private_key');

    expect($raw)->not->toBe($plaintext)
        ->and((string) $raw)->not->toBe('');

    $key->refresh();

    expect($key->private_key)->toBe($plaintext);
});

it('never exposes the private key in the model json array', function (): void {
    $key = UserSshKey::factory()->create();

    expect(in_array('private_key', $key->getHidden(), true))->toBeTrue()
        ->and($key->toArray())->not->toHaveKey('private_key');
});

it('stores the public key and fingerprint in clear text', function (): void {
    $key = UserSshKey::factory()->create();

    expect($key->public_key)->toStartWith('ssh-ed25519 ')
        ->and($key->key_fingerprint)->toStartWith('SHA256:');

    $raw = DB::table('user_ssh_keys')->where('id', $key->id)->value('public_key');

    expect($raw)->toBe($key->public_key);
});

it('casts is_active as a boolean and defaults to active', function (): void {
    $key = UserSshKey::factory()->create();

    expect($key->is_active)->toBeTrue();

    $key->is_active = false;
    $key->save();

    expect($key->refresh()->is_active)->toBeFalse();
});

it('belongs to its owning user', function (): void {
    $user = User::factory()->create();
    $key = UserSshKey::factory()->create(['user_id' => $user->id]);

    expect($key->user->is($user))->toBeTrue();
});

it('surfaces the servers that reference it', function (): void {
    $user = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $user->id]);

    $key = UserSshKey::query()->withCount('servers')->find($server->ssh_key_id);

    expect($key)->not->toBeNull()
        ->and($key->servers()->pluck('servers.id'))->toContain($server->id)
        ->and($key->servers_count)->toBe(1);
});
