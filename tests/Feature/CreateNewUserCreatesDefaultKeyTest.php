<?php

use App\Actions\Fortify\CreateNewUser;
use App\Models\User;
use App\Models\UserSshKey;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

test('registration generates an active default keypair for the new user', function (): void {
    $action = app(CreateNewUser::class);

    $user = $action->create([
        'name' => 'Ada Lovelace',
        'email' => 'ada@example.com',
        'password' => 'correct-horse-battery-staple',
        'password_confirmation' => 'correct-horse-battery-staple',
    ]);

    $key = UserSshKey::query()->where('user_id', $user->id)->sole();

    expect($user)->toBeInstanceOf(User::class)
        ->and($key->label)->toBe('default')
        ->and($key->is_active)->toBeTrue()
        ->and($key->public_key)->toStartWith('ssh-ed25519 ')
        ->and($key->private_key)->toContain('OPENSSH PRIVATE KEY')
        ->and($key->key_fingerprint)->toStartWith('SHA256:');

    $raw = DB::table('user_ssh_keys')
        ->where('id', $key->id)
        ->value('private_key');

    expect($raw)->not->toBe($key->private_key);
});
