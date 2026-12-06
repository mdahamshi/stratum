<?php

use App\Enums\AuditAction;
use App\Enums\AuditResult;
use App\Models\Server;
use App\Models\User;
use App\Models\UserSshKey;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Livewire\Livewire;

uses(RefreshDatabase::class);

test('an authenticated user can view their own SSH keys page', function (): void {
    $user = User::factory()->create();
    $key = UserSshKey::factory()->create([
        'user_id' => $user->id,
        'label' => 'workstation',
    ]);

    $this->actingAs($user)
        ->get(route('ssh-keys.index'))
        ->assertOk()
        ->assertSee($key->label)
        ->assertSee($key->key_fingerprint);
});

test('guests are redirected to login on the SSH keys page', function (): void {
    $this->get(route('ssh-keys.index'))->assertRedirect(route('login'));
});

test('a user can generate a new key and sees the public key export block', function (): void {
    $user = User::factory()->create();

    $this->actingAs($user);

    Livewire::test('pages::settings.ssh-keys')
        ->set('label', 'backup-server')
        ->call('generate')
        ->assertHasNoErrors()
        ->assertSet('newlyGenerated.public_key', fn ($value) => str_starts_with($value, 'ssh-ed25519 '))
        ->assertSee('backup-server', escape: false)
        ->assertSee('mt-3 text-xs break-all', escape: false);

    $key = UserSshKey::query()->where('user_id', $user->id)->sole();

    expect($key->label)->toBe('backup-server')
        ->and($key->is_active)->toBeTrue()
        ->and($key->public_key)->toStartWith('ssh-ed25519 ');

    // Audit log assertion for generate
    $this->assertDatabaseHas('audit_logs', [
        'user_id' => $user->id,
        'action' => AuditAction::SSH_KEY_GENERATE->value,
        'resource_type' => UserSshKey::class,
        'resource_id' => $key->id,
        'resource_label' => 'backup-server',
        'result' => AuditResult::SUCCESS->value,
    ]);
});

test('generation requires a non-empty label', function (): void {
    $user = User::factory()->create();

    $this->actingAs($user);

    Livewire::test('pages::settings.ssh-keys')
        ->set('label', '')
        ->call('generate')
        ->assertHasErrors(['label']);

    expect(UserSshKey::count())->toBe(0);
});

test('a user can view the public key of one of their keys', function (): void {
    $user = User::factory()->create();
    $key = UserSshKey::factory()->create(['user_id' => $user->id]);

    $this->actingAs($user);

    Livewire::test('pages::settings.ssh-keys')
        ->call('viewPublic', $key->id)
        ->assertSee($key->public_key)
        ->assertSee($key->label);
});

test('revoking a key that a server references is blocked and lists that server', function (): void {
    $user = User::factory()->create();
    $server = Server::factory()->create([
        'user_id' => $user->id,
        'name' => 'Media Box',
    ]);
    $key = $server->sshKey;

    $this->actingAs($user);

    Livewire::test('pages::settings.ssh-keys')
        ->call('confirmRevoke', $key->id)
        ->assertSee('Media Box')
        ->call('revoke')
        ->assertDispatched('toast-show', fn ($name, $params): bool => ($params['dataset']['variant'] ?? null) === 'danger'
            && str_contains($params['slots']['text'], 'Media Box'));

    expect($key->refresh()->is_active)->toBeTrue()
        ->and($server->refresh()->ssh_key_id)->toBe($key->id);

    // Audit log assertion for blocked revoke (FAILURE)
    $this->assertDatabaseHas('audit_logs', [
        'user_id' => $user->id,
        'action' => AuditAction::SSH_KEY_REVOKE->value,
        'resource_type' => UserSshKey::class,
        'resource_id' => $key->id,
        'resource_label' => $key->label,
        'result' => AuditResult::FAILURE->value,
    ]);
});

test('revoking an unused key soft-revokes it with is_active false', function (): void {
    $user = User::factory()->create();
    $key = UserSshKey::factory()->create(['user_id' => $user->id]);

    $this->actingAs($user);

    Livewire::test('pages::settings.ssh-keys')
        ->call('confirmRevoke', $key->id)
        ->call('revoke')
        ->assertDispatched('toast-show', fn ($name, $params): bool => ($params['dataset']['variant'] ?? null) === 'success')
        ->assertSet('revokingKeyId', null);

    expect($key->refresh()->is_active)->toBeFalse()
        ->and($key->key_fingerprint)->not->toBeNull();

    // Audit log assertion for successful revoke (SUCCESS)
    $this->assertDatabaseHas('audit_logs', [
        'user_id' => $user->id,
        'action' => AuditAction::SSH_KEY_REVOKE->value,
        'resource_type' => UserSshKey::class,
        'resource_id' => $key->id,
        'resource_label' => $key->label,
        'result' => AuditResult::SUCCESS->value,
    ]);
});

test('a revoked key still appears in the list but without a revoke action', function (): void {
    $user = User::factory()->create();
    $key = UserSshKey::factory()->create([
        'user_id' => $user->id,
        'is_active' => false,
    ]);

    $this->actingAs($user);

    $this->get(route('ssh-keys.index'))
        ->assertOk()
        ->assertSee('Revoked')
        ->assertDontSee('data-test="revoke-trigger-'.$key->id.'"', escape: false);
});

test('a user cannot view or manage another user\'s key through the actions', function (): void {
    $owner = User::factory()->create();
    $foreignKey = UserSshKey::factory()->create(['user_id' => $owner->id]);

    $intruder = User::factory()->create();
    $this->actingAs($intruder);

    Livewire::test('pages::settings.ssh-keys')
        ->call('viewPublic', $foreignKey->id)
        ->assertStatus(404);
});

test('the policy only allows the owning user to view, update and delete a key', function (): void {
    $owner = User::factory()->create();
    $key = UserSshKey::factory()->create(['user_id' => $owner->id]);
    $intruder = User::factory()->create();

    expect(Gate::forUser($owner)->allows('view', $key))->toBeTrue()
        ->and(Gate::forUser($owner)->allows('update', $key))->toBeTrue()
        ->and(Gate::forUser($owner)->allows('delete', $key))->toBeTrue()
        ->and(Gate::forUser($intruder)->denies('view', $key))->toBeTrue()
        ->and(Gate::forUser($intruder)->denies('update', $key))->toBeTrue()
        ->and(Gate::forUser($intruder)->denies('delete', $key))->toBeTrue();
});

test('the ssh keys table renders as a horizontally scrollable region', function (): void {
    $user = User::factory()->create();
    $key = UserSshKey::factory()->create(['user_id' => $user->id]);

    $this->actingAs($user);

    $html = $this->get(route('ssh-keys.index'))->getContent();

    assertScrollRegion($html, 'SSH keys', 'min-w-[48rem]');

    // The trailing Actions cell pins to the right edge so View/Revoke stay
    // reachable while the table scrolls horizontally.
    $dom = new DOMDocument;
    libxml_use_internal_errors(true);
    $dom->loadHTML('<?xml encoding="utf-8" ?>'.$html);
    libxml_clear_errors();

    $actionsCell = (new DOMXPath($dom))
        ->query('//*[@data-test="view-public-'.$key->id.'"]/ancestor::td[1]')
        ->item(0);

    expect($actionsCell)->not->toBeNull()
        ->and($actionsCell->getAttribute('class'))->toContain('last:sticky');
});

test('the generate form wraps on mobile', function (): void {
    $user = User::factory()->create();
    $this->actingAs($user);

    $this->get(route('ssh-keys.index'))
        ->assertOk()
        ->assertSeeHtml('flex flex-wrap items-end gap-3')
        ->assertSee('Generate');
});

test('ssh key row actions use row-action classes', function (): void {
    $user = User::factory()->create();
    $key = UserSshKey::factory()->create(['user_id' => $user->id]);

    $this->actingAs($user);

    $html = Livewire::test('pages::settings.ssh-keys')->html();

    assertElementHasClass($html, 'view-public-'.$key->id, 'row-action');
    assertElementHasClass($html, 'revoke-trigger-'.$key->id, 'row-action-danger');
});
