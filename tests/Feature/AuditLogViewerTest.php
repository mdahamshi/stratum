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
    $owner = User::factory()->create(['name' => 'Tenant A Owner']); // First user = owner
    $tenantB = User::factory()->create(['name' => 'Tenant B Admin']);

    AuditLog::factory()->create(['user_id' => $owner->id, 'action' => AuditAction::SERVER_CREATE, 'resource_label' => 'own-server']);
    AuditLog::factory()->create(['user_id' => $tenantB->id, 'action' => AuditAction::SSH_KEY_GENERATE, 'resource_label' => 'their-key']);

    $this->actingAs($owner)
        ->withSession(['auth.password_confirmed_at' => time()])
        ->get(route('audit-log.index'))
        ->assertOk()
        ->assertSee('Audit Log')
        ->assertSee('own-server')
        ->assertDontSee('their-key');
});

test('non-owner gets 403 when accessing audit log', function (): void {
    $owner = User::factory()->create(); // First user = owner
    $other = User::factory()->create();

    $this->actingAs($other)
        ->withSession(['auth.password_confirmed_at' => time()])
        ->get(route('audit-log.index'))
        ->assertForbidden();
});

test('audit log lists only the viewing user\'s own entries', function (): void {
    $owner = User::factory()->create(['name' => 'Tenant A Owner']); // First user = owner
    $tenantB = User::factory()->create(['name' => 'Tenant B Admin']);

    $ownServer = AuditLog::factory()->create([
        'user_id' => $owner->id,
        'action' => AuditAction::SERVER_CREATE,
        'resource_label' => 'own-server-1',
        'result' => AuditResult::SUCCESS,
    ]);

    $ownKey = AuditLog::factory()->create([
        'user_id' => $owner->id,
        'action' => AuditAction::SSH_KEY_GENERATE,
        'resource_label' => 'own-key-1',
        'result' => AuditResult::FAILURE,
    ]);

    $theirServer = AuditLog::factory()->create([
        'user_id' => $tenantB->id,
        'action' => AuditAction::SERVER_CREATE,
        'resource_label' => 'their-server-1',
        'result' => AuditResult::SUCCESS,
    ]);

    $theirKey = AuditLog::factory()->create([
        'user_id' => $tenantB->id,
        'action' => AuditAction::SSH_KEY_GENERATE,
        'resource_label' => 'their-key-1',
        'result' => AuditResult::FAILURE,
    ]);

    expect($ownServer->user_id)->not->toBe($theirServer->user_id);

    $this->actingAs($owner)
        ->withSession(['auth.password_confirmed_at' => time()])
        ->get(route('audit-log.index'))
        ->assertOk()
        ->assertSee($ownServer->resource_label)
        ->assertSee($ownKey->resource_label)
        ->assertDontSee($theirServer->resource_label)
        ->assertDontSee($theirKey->resource_label);
});

test('second tenant audit rows and users are invisible on the first registered user\'s audit log page', function (): void {
    $owner = User::factory()->create(['name' => 'Tenant A Owner']); // First user = owner
    $tenantBUser = User::factory()->create(['name' => 'Tenant B Admin']);

    AuditLog::factory()->create([
        'user_id' => $owner->id,
        'action' => AuditAction::SERVER_CREATE,
        'resource_label' => 'tenant-a-server-01',
    ]);

    AuditLog::factory()->create([
        'user_id' => $tenantBUser->id,
        'action' => AuditAction::DESTINATION_CREATE,
        'resource_label' => 'tenant-b-destination-01',
    ]);

    expect($tenantBUser->id)->not->toBe($owner->id);

    $this->actingAs($owner)
        ->withSession(['auth.password_confirmed_at' => time()])
        ->get(route('audit-log.index'))
        ->assertOk()
        ->assertSee('tenant-a-server-01')
        ->assertDontSee('tenant-b-destination-01')
        ->assertDontSee('Tenant B Admin')
        // The filter dropdown is scoped too: the foreign user is not offered,
        // the viewing user's own record still is.
        ->assertDontSee('<option value="'.$tenantBUser->id.'">Tenant B Admin</option>', false)
        ->assertSee('<option value="'.$owner->id.'">Tenant A Owner</option>', false);
});

test('user filter cannot widen results to another tenant', function (): void {
    $owner = User::factory()->create(['name' => 'Tenant A Owner']); // First user = owner
    $tenantBUser = User::factory()->create(['name' => 'Tenant B Admin']);

    AuditLog::factory()->create(['user_id' => $owner->id, 'action' => AuditAction::SERVER_CREATE, 'resource_label' => 'own-server']);
    AuditLog::factory()->create(['user_id' => $tenantBUser->id, 'action' => AuditAction::SERVER_CREATE, 'resource_label' => 'their-server']);

    $this->actingAs($owner)
        ->withSession(['auth.password_confirmed_at' => time()]);

    Livewire::test('pages::settings.audit-log')
        ->set('filterUserId', $owner->id)
        ->assertSee('own-server')
        ->assertDontSee('their-server')
        // A forged filter for a foreign user narrows inside the tenant scope
        // down to nothing — it never widens the result set.
        ->set('filterUserId', $tenantBUser->id)
        ->assertDontSee('their-server')
        ->assertDontSee('own-server')
        ->assertSee('No audit log entries');
});

test('action filter narrows results', function (): void {
    $owner = User::factory()->create(); // First user = owner

    AuditLog::factory()->create(['user_id' => $owner->id, 'action' => AuditAction::SERVER_CREATE, 'resource_label' => 'server-1']);
    AuditLog::factory()->create(['user_id' => $owner->id, 'action' => AuditAction::SSH_KEY_GENERATE, 'resource_label' => 'key-1']);

    $this->actingAs($owner)
        ->withSession(['auth.password_confirmed_at' => time()]);

    Livewire::test('pages::settings.audit-log')
        ->set('filterAction', AuditAction::SERVER_CREATE->value)
        ->assertSee('server-1')
        ->assertDontSee('key-1');
});

test('result filter narrows results', function (): void {
    $owner = User::factory()->create(); // First user = owner

    AuditLog::factory()->create(['user_id' => $owner->id, 'action' => AuditAction::SERVER_CREATE, 'result' => AuditResult::SUCCESS, 'resource_label' => 'success-entry']);
    AuditLog::factory()->create(['user_id' => $owner->id, 'action' => AuditAction::SERVER_DELETE, 'result' => AuditResult::FAILURE, 'resource_label' => 'failure-entry']);

    $this->actingAs($owner)
        ->withSession(['auth.password_confirmed_at' => time()]);

    Livewire::test('pages::settings.audit-log')
        ->set('filterResult', AuditResult::SUCCESS->value)
        ->assertSee('success-entry')
        ->assertDontSee('failure-entry');
});

test('date filter narrows results', function (): void {
    $owner = User::factory()->create(); // First user = owner

    $today = now()->toDateString();
    $yesterday = now()->subDay()->toDateString();

    AuditLog::factory()->create([
        'user_id' => $owner->id,
        'action' => AuditAction::SERVER_CREATE,
        'resource_label' => 'today-entry',
        'created_at' => now(),
    ]);

    AuditLog::factory()->create([
        'user_id' => $owner->id,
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

    AuditLog::factory()->create(['user_id' => $owner->id, 'action' => AuditAction::SERVER_CREATE, 'resource_label' => 'entry-1']);
    AuditLog::factory()->create(['user_id' => $owner->id, 'action' => AuditAction::SSH_KEY_GENERATE, 'resource_label' => 'entry-2']);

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

    AuditLog::factory()->create(['user_id' => $owner->id, 'result' => AuditResult::SUCCESS, 'resource_label' => 'success-entry']);
    AuditLog::factory()->create(['user_id' => $owner->id, 'result' => AuditResult::FAILURE, 'resource_label' => 'failure-entry']);

    $this->actingAs($owner)
        ->withSession(['auth.password_confirmed_at' => time()])
        ->get(route('audit-log.index'))
        ->assertOk()
        ->assertSee('success-entry')
        ->assertSee('failure-entry')
        // flux renders the badge color prop as these palette classes.
        ->assertSee('bg-green-400/20')  // SUCCESS badge renders green
        ->assertSee('bg-red-400/20');    // FAILURE badge renders red
});

test('system entries with a null user are invisible to every tenant', function (): void {
    $owner = User::factory()->create(); // First user = owner

    AuditLog::factory()->loginFailed()->create(['resource_label' => 'failed-login']);

    $this->actingAs($owner)
        ->withSession(['auth.password_confirmed_at' => time()])
        ->get(route('audit-log.index'))
        ->assertOk()
        ->assertDontSee('failed-login')
        ->assertSee('No audit log entries');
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

    AuditLog::factory()->create(['user_id' => $owner->id, 'action' => AuditAction::SERVER_CREATE, 'resource_label' => 'server-1']);

    $this->actingAs($owner)
        ->withSession(['auth.password_confirmed_at' => time()]);

    Livewire::test('pages::settings.audit-log')
        ->set('filterAction', AuditAction::SSH_KEY_GENERATE->value)
        ->assertSee('No audit log entries')
        ->assertSee('No entries match the current filters');
});

test('the audit log table renders as a horizontally scrollable region', function (): void {
    $owner = User::factory()->create();

    $this->actingAs($owner)
        ->withSession(['auth.password_confirmed_at' => time()]);

    $html = $this->get(route('audit-log.index'))->getContent();

    assertScrollRegion($html, 'Audit log', 'min-w-[48rem]');
});

test('clear filters button uses outline styling', function (): void {
    $owner = User::factory()->create();

    AuditLog::factory()->create(['user_id' => $owner->id, 'action' => AuditAction::SERVER_CREATE, 'resource_label' => 'entry-1']);

    $this->actingAs($owner)
        ->withSession(['auth.password_confirmed_at' => time()]);

    $component = Livewire::test('pages::settings.audit-log')
        ->set('filterAction', AuditAction::SERVER_CREATE->value);

    preg_match('/<[^>]*data-test="clear-audit-filters"[^>]*>/', $component->html(), $matches);

    expect($matches[0] ?? '')->toContain('border-zinc-200');
});
