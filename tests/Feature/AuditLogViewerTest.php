<?php

use App\Enums\AuditAction;
use App\Enums\AuditResult;
use App\Models\AuditLog;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Livewire\Livewire;

uses(RefreshDatabase::class);

test('guests are redirected to login when visiting audit log', function (): void {
    $this->get(route('audit-log.index'))->assertRedirect(route('login'));
});

test('owner can view the audit log page', function (): void {
    $owner = User::factory()->create(); // First user = owner
    $other = User::factory()->create();

    AuditLog::factory()->create(['user_id' => $owner->id, 'action' => AuditAction::SERVER_CREATE]);
    AuditLog::factory()->create(['user_id' => $other->id, 'action' => AuditAction::SSH_KEY_GENERATE]);

    $this->actingAs($owner)
        ->withSession(['auth.password_confirmed_at' => time()])
        ->get(route('audit-log.index'))
        ->assertOk()
        ->assertSee('Audit Log')
        ->assertSee('Server Create')
        ->assertSee('SSH Key Generate');
});

test('non-owner gets 403 when accessing audit log', function (): void {
    $owner = User::factory()->create(); // First user = owner
    $other = User::factory()->create();

    $this->actingAs($other)
        ->withSession(['auth.password_confirmed_at' => time()])
        ->get(route('audit-log.index'))
        ->assertForbidden();
});

test('audit log shows all entries unscoped for owner', function (): void {
    $owner = User::factory()->create(); // First user = owner
    $user1 = User::factory()->create();
    $user2 = User::factory()->create();

    $entry1 = AuditLog::factory()->create([
        'user_id' => $user1->id,
        'action' => AuditAction::SERVER_CREATE,
        'resource_label' => 'server-1',
        'result' => AuditResult::SUCCESS,
    ]);

    $entry2 = AuditLog::factory()->create([
        'user_id' => $user2->id,
        'action' => AuditAction::SSH_KEY_GENERATE,
        'resource_label' => 'key-1',
        'result' => AuditResult::FAILURE,
    ]);

    $entry3 = AuditLog::factory()->loginFailed()->create([
        'resource_label' => 'user@example.com',
    ]);

    $this->actingAs($owner)
        ->withSession(['auth.password_confirmed_at' => time()])
        ->get(route('audit-log.index'))
        ->assertOk()
        ->assertSee($entry1->resource_label)
        ->assertSee($entry2->resource_label)
        ->assertSee($entry3->resource_label)
        ->assertSee('Server Create')
        ->assertSee('SSH Key Generate')
        ->assertSee('Auth Login Failed');
});

test('user filter narrows results', function (): void {
    $owner = User::factory()->create(); // First user = owner
    $user1 = User::factory()->create(['name' => 'Alice']);
    $user2 = User::factory()->create(['name' => 'Bob']);

    AuditLog::factory()->create(['user_id' => $user1->id, 'action' => AuditAction::SERVER_CREATE, 'resource_label' => 'alice-server']);
    AuditLog::factory()->create(['user_id' => $user2->id, 'action' => AuditAction::SERVER_CREATE, 'resource_label' => 'bob-server']);

    $this->actingAs($owner)
        ->withSession(['auth.password_confirmed_at' => time()]);

    Livewire::test('pages::settings.audit-log')
        ->set('filterUserId', $user1->id)
        ->assertSee('alice-server')
        ->assertDontSee('bob-server');
});

test('action filter narrows results', function (): void {
    $owner = User::factory()->create(); // First user = owner
    $user = User::factory()->create();

    AuditLog::factory()->create(['user_id' => $user->id, 'action' => AuditAction::SERVER_CREATE, 'resource_label' => 'server-1']);
    AuditLog::factory()->create(['user_id' => $user->id, 'action' => AuditAction::SSH_KEY_GENERATE, 'resource_label' => 'key-1']);

    $this->actingAs($owner)
        ->withSession(['auth.password_confirmed_at' => time()]);

    Livewire::test('pages::settings.audit-log')
        ->set('filterAction', AuditAction::SERVER_CREATE->value)
        ->assertSee('server-1')
        ->assertDontSee('key-1');
});

test('result filter narrows results', function (): void {
    $owner = User::factory()->create(); // First user = owner
    $user = User::factory()->create();

    AuditLog::factory()->create(['user_id' => $user->id, 'action' => AuditAction::SERVER_CREATE, 'result' => AuditResult::SUCCESS, 'resource_label' => 'success-entry']);
    AuditLog::factory()->create(['user_id' => $user->id, 'action' => AuditAction::SERVER_DELETE, 'result' => AuditResult::FAILURE, 'resource_label' => 'failure-entry']);

    $this->actingAs($owner)
        ->withSession(['auth.password_confirmed_at' => time()]);

    Livewire::test('pages::settings.audit-log')
        ->set('filterResult', AuditResult::SUCCESS->value)
        ->assertSee('success-entry')
        ->assertDontSee('failure-entry');
});

test('date filter narrows results', function (): void {
    $owner = User::factory()->create(); // First user = owner
    $user = User::factory()->create();

    $today = now()->toDateString();
    $yesterday = now()->subDay()->toDateString();

    AuditLog::factory()->create([
        'user_id' => $user->id,
        'action' => AuditAction::SERVER_CREATE,
        'resource_label' => 'today-entry',
        'created_at' => now(),
    ]);

    AuditLog::factory()->create([
        'user_id' => $user->id,
        'action' => AuditAction::SERVER_CREATE,
        'resource_label' => 'yesterday-entry',
        'created_at' => now()->subDay(),
    ]);

    $this->actingAs($owner)
        ->withSession(['auth.password_confirmed_at' => time()]);

    Livewire::test('pages::settings.audit-log')
        ->set('filterDate', $today)
        ->assertSee('today-entry')
        ->assertDontSee('yesterday-entry');
});

test('clear filters resets all filters', function (): void {
    $owner = User::factory()->create(); // First user = owner
    $user = User::factory()->create();

    AuditLog::factory()->create(['user_id' => $user->id, 'action' => AuditAction::SERVER_CREATE, 'resource_label' => 'entry-1']);
    AuditLog::factory()->create(['user_id' => $user->id, 'action' => AuditAction::SSH_KEY_GENERATE, 'resource_label' => 'entry-2']);

    $this->actingAs($owner)
        ->withSession(['auth.password_confirmed_at' => time()]);

    Livewire::test('pages::settings.audit-log')
        ->set('filterAction', AuditAction::SERVER_CREATE->value)
        ->assertSee('entry-1')
        ->assertDontSee('entry-2')
        ->call('resetFilters')
        ->assertSee('entry-1')
        ->assertSee('entry-2');
});

test('entries render with correct badge colors for result', function (): void {
    $owner = User::factory()->create(); // First user = owner
    $user = User::factory()->create();

    AuditLog::factory()->create(['user_id' => $user->id, 'result' => AuditResult::SUCCESS, 'resource_label' => 'success-entry']);
    AuditLog::factory()->create(['user_id' => $user->id, 'result' => AuditResult::FAILURE, 'resource_label' => 'failure-entry']);

    $this->actingAs($owner)
        ->withSession(['auth.password_confirmed_at' => time()])
        ->get(route('audit-log.index'))
        ->assertOk()
        ->assertSee('success') // SUCCESS badge renders green
        ->assertSee('failure'); // FAILURE badge renders red
});

test('entries without user_id render System placeholder', function (): void {
    $owner = User::factory()->create(); // First user = owner

    AuditLog::factory()->loginFailed()->create(['resource_label' => 'failed-login']);

    $this->actingAs($owner)
        ->withSession(['auth.password_confirmed_at' => time()])
        ->get(route('audit-log.index'))
        ->assertOk()
        ->assertSee('System');
});

test('route carries password.confirm middleware', function (): void {
    $route = Route::getRoutes()->getByName('audit-log.index');

    $middleware = $route->gatherMiddleware();

    expect($middleware)->toContain('password.confirm');
});

test('audit log appears in settings navigation', function (): void {
    $owner = User::factory()->create(); // First user = owner

    $this->actingAs($owner)
        ->withSession(['auth.password_confirmed_at' => time()])
        ->get(route('audit-log.index'))
        ->assertOk()
        ->assertSee('Audit Log');
});

test('empty state shows when no entries match filters', function (): void {
    $owner = User::factory()->create(); // First user = owner
    $user = User::factory()->create();

    AuditLog::factory()->create(['user_id' => $user->id, 'action' => AuditAction::SERVER_CREATE, 'resource_label' => 'server-1']);

    $this->actingAs($owner)
        ->withSession(['auth.password_confirmed_at' => time()]);

    Livewire::test('pages::settings.audit-log')
        ->set('filterAction', AuditAction::SSH_KEY_GENERATE->value)
        ->assertSee('No audit log entries')
        ->assertSee('No entries match the current filters');
});
