<?php

use App\Enums\AuditAction;
use App\Enums\AuditResult;
use App\Enums\DataNature;
use App\Enums\DiskLayoutAdvisoryStatus;
use App\Enums\ProxmoxGuestType;
use App\Enums\RestoreTestFailureClass;
use App\Enums\Tier;
use App\Enums\VerificationRunApplicationStatus;
use App\Enums\VerificationRunKind;
use App\Enums\VerificationRunStatus;
use App\Models\Application;
use App\Models\AuditLog;
use App\Models\BackupPlan;
use App\Models\Classification;
use App\Models\DiskLayoutAdvisory;
use App\Models\HostFact;
use App\Models\RecoveryScore;
use App\Models\Server;
use App\Models\StorageItem;
use App\Models\User;
use App\Models\VerificationRun;
use App\Models\VerificationRunApplication;
use App\Models\VerificationRunStack;
use App\Services\AuditLogger;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

uses()->group('verification');

/**
 * Serialize an element's opening tag only.
 */
function serverVerificationPageOpeningTag(DOMElement $element): string
{
    $html = $element->ownerDocument->saveHTML($element);
    $end = strpos($html, '>');

    return $end === false ? $html : substr($html, 0, $end + 1);
}

function makeVerificationPageServer(array $overrides = []): array
{
    $user = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $user->id]);

    $hostFact = HostFact::factory()->proxmoxGuest(ProxmoxGuestType::VM)->create([
        'server_id' => $server->id,
        'proxmox_storage_pools' => ['local-zfs'],
        'disk_layout' => [
            'lsblk' => [
                ['name' => 'sda', 'size' => '512G', 'type' => 'disk', 'children' => [
                    ['name' => 'sda1', 'size' => '512G', 'type' => 'part'],
                ]],
            ],
            'findmnt' => [
                ['target' => '/', 'source' => '/dev/sda1', 'fstype' => 'ext4', 'children' => [
                    ['target' => '/var/lib/docker', 'source' => '/dev/sda1', 'fstype' => 'ext4'],
                ]],
            ],
        ],
    ]);

    $item = StorageItem::factory()->create([
        'server_id' => $server->id,
        'name' => 'jellyfin_cache',
        'host_path' => '/var/lib/docker/cache',
        'mount_path' => '/cache',
        'size_bytes' => 10 * 1024 ** 3,
    ]);

    Classification::factory()->create([
        'storage_item_id' => $item->id,
        'data_nature' => DataNature::DERIVED,
        'tier' => Tier::CONFIDENT,
    ]);

    return ['user' => $user, 'server' => $server, 'hostFact' => $hostFact, 'item' => $item];
}

it('owner sees the score card, run history, and restore-safety branch display', function (): void {
    $f = makeVerificationPageServer();

    // Create a recovery score with a verification run
    $run = VerificationRun::factory()->create([
        'server_id' => $f['server']->id,
        'kind' => VerificationRunKind::RESTORE_TEST,
        'status' => VerificationRunStatus::PASSED,
        'rto_seconds' => 272, // 4m32s
        'started_at' => now()->subMinutes(10),
        'completed_at' => now()->subMinutes(5),
    ]);

    $score = RecoveryScore::factory()->create([
        'server_id' => $f['server']->id,
        'verification_run_id' => $run->id,
        'total' => 94,
    ]);

    // Create additional verification runs for history
    VerificationRun::factory()->create([
        'server_id' => $f['server']->id,
        'kind' => VerificationRunKind::INTEGRITY,
        'status' => VerificationRunStatus::PASSED,
        'started_at' => now()->subDays(7),
        'completed_at' => now()->subDays(7)->addMinutes(2),
    ]);

    VerificationRun::factory()->failed()->create([
        'server_id' => $f['server']->id,
        'kind' => VerificationRunKind::RESTORE_TEST,
        'started_at' => now()->subDays(14),
        'completed_at' => now()->subDays(14)->addMinutes(5),
    ]);

    // Create a DiskLayoutAdvisory with restore-safety result
    $advisory = DiskLayoutAdvisory::factory()->create([
        'storage_item_id' => $f['item']->id,
        'proxmox_guest_type' => ProxmoxGuestType::VM,
        'status' => DiskLayoutAdvisoryStatus::USER_CONFIRMED_RUN,
        'last_restore_safety_result_id' => $run->id,
    ]);

    $this->actingAs($f['user'])
        ->get(route('servers.verification', $f['server']))
        ->assertOk()
        ->assertSee('Recovery Score')
        ->assertSee('94')
        ->assertSee('Verification History')
        ->assertSee('Restore-Safety Check')
        ->assertSee('VM')
        ->assertSee('Passed');
});

it('non-owner gets HTTP 403 at render', function (): void {
    $owner = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $owner->id]);

    $this->actingAs(User::factory()->create())
        ->get(route('servers.verification', $server))
        ->assertForbidden();
});

it('empty states render when server has no score, no runs, no advisories', function (): void {
    $user = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $user->id]);

    HostFact::factory()->create([
        'server_id' => $server->id,
        'is_proxmox_guest' => false,
    ]);

    $this->actingAs($user)
        ->get(route('servers.verification', $server))
        ->assertOk()
        ->assertSee('No Recovery Score available')
        ->assertSee('No verification runs recorded')
        ->assertSee('No restore-safety checks available');
});

it('restore-safety shows LXC branch outcome correctly', function (): void {
    $user = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $user->id]);

    $hostFact = HostFact::factory()->proxmoxGuest(ProxmoxGuestType::LXC)->create([
        'server_id' => $server->id,
        'proxmox_storage_pools' => ['local-zfs'],
    ]);

    $item = StorageItem::factory()->create([
        'server_id' => $server->id,
        'name' => 'redis_cache',
        'host_path' => '/var/lib/redis',
        'mount_path' => '/data',
        'size_bytes' => 5 * 1024 ** 3,
    ]);

    Classification::factory()->create([
        'storage_item_id' => $item->id,
        'data_nature' => DataNature::REGENERATABLE,
        'tier' => Tier::CONFIDENT,
    ]);

    $run = VerificationRun::factory()->create([
        'server_id' => $server->id,
        'kind' => VerificationRunKind::RESTORE_SAFETY,
        'status' => VerificationRunStatus::PASSED,
        'started_at' => now()->subMinutes(5),
        'completed_at' => now(),
    ]);

    $advisory = DiskLayoutAdvisory::factory()->create([
        'storage_item_id' => $item->id,
        'proxmox_guest_type' => ProxmoxGuestType::LXC,
        'status' => DiskLayoutAdvisoryStatus::USER_CONFIRMED_RUN,
        'last_restore_safety_result_id' => $run->id,
    ]);

    $this->actingAs($user)
        ->get(route('servers.verification', $server))
        ->assertOk()
        ->assertSee('LXC')
        ->assertSee('Passed');
});

it('run history table shows kind, status badge, RTO, started/completed', function (): void {
    $f = makeVerificationPageServer();

    $run1 = VerificationRun::factory()->create([
        'server_id' => $f['server']->id,
        'kind' => VerificationRunKind::RESTORE_TEST,
        'status' => VerificationRunStatus::PASSED,
        'rto_seconds' => 272,
        'started_at' => now()->subMinutes(10),
        'completed_at' => now()->subMinutes(5),
    ]);

    $run2 = VerificationRun::factory()->create([
        'server_id' => $f['server']->id,
        'kind' => VerificationRunKind::INTEGRITY,
        'status' => VerificationRunStatus::PASSED,
        'started_at' => now()->subDays(7),
        'completed_at' => now()->subDays(7)->addMinutes(2),
    ]);

    $run3 = VerificationRun::factory()->failed()->create([
        'server_id' => $f['server']->id,
        'kind' => VerificationRunKind::RESTORE_TEST,
        'started_at' => now()->subDays(14),
        'completed_at' => now()->subDays(14)->addMinutes(5),
    ]);

    $this->actingAs($f['user'])
        ->get(route('servers.verification', $f['server']))
        ->assertOk()
        ->assertSee('Restore test')
        ->assertSee('Integrity')
        ->assertSee('4m32s')
        ->assertSee('Passed')
        ->assertSee('Failed');
});

it('score card shows unknown data penalty when present', function (): void {
    $f = makeVerificationPageServer();

    $run = VerificationRun::factory()->create([
        'server_id' => $f['server']->id,
        'kind' => VerificationRunKind::RESTORE_TEST,
        'status' => VerificationRunStatus::PASSED,
    ]);

    $plan = BackupPlan::factory()->create([
        'server_id' => $f['server']->id,
        'unknown_size_bytes' => 32 * 1024 ** 3, // 32 GB
        'finalized_at' => now(),
    ]);

    $score = RecoveryScore::factory()->create([
        'server_id' => $f['server']->id,
        'verification_run_id' => $run->id,
        'unknown_data_penalty' => 6,
        'total' => 88,
    ]);

    $this->actingAs($f['user'])
        ->get(route('servers.verification', $f['server']))
        ->assertOk()
        ->assertSee('32 GB unknown data')
        ->assertSee('−6');
});

it('score card shows staleness cap banner when capped', function (): void {
    $f = makeVerificationPageServer();

    $run = VerificationRun::factory()->create([
        'server_id' => $f['server']->id,
        'kind' => VerificationRunKind::RESTORE_TEST,
        'status' => VerificationRunStatus::PASSED,
    ]);

    $score = RecoveryScore::factory()->create([
        'server_id' => $f['server']->id,
        'verification_run_id' => $run->id,
        'staleness_capped' => true,
        'total' => 50,
    ]);

    $this->actingAs($f['user'])
        ->get(route('servers.verification', $f['server']))
        ->assertOk()
        ->assertSee('Capped at 50')
        ->assertSee('restore not verified within');
});

it('restore-safety section shows multiple advisories', function (): void {
    $f = makeVerificationPageServer();

    $run = VerificationRun::factory()->create([
        'server_id' => $f['server']->id,
        'kind' => VerificationRunKind::RESTORE_SAFETY,
        'status' => VerificationRunStatus::PASSED,
    ]);

    // Create a second storage item with advisory
    $item2 = StorageItem::factory()->create([
        'server_id' => $f['server']->id,
        'name' => 'prometheus_data',
        'host_path' => '/var/lib/prometheus',
        'mount_path' => '/metrics',
        'size_bytes' => 20 * 1024 ** 3,
    ]);

    Classification::factory()->create([
        'storage_item_id' => $item2->id,
        'data_nature' => DataNature::DERIVED,
        'tier' => Tier::CONFIDENT,
    ]);

    $advisory1 = DiskLayoutAdvisory::factory()->create([
        'storage_item_id' => $f['item']->id,
        'proxmox_guest_type' => ProxmoxGuestType::VM,
        'status' => DiskLayoutAdvisoryStatus::USER_CONFIRMED_RUN,
        'last_restore_safety_result_id' => $run->id,
    ]);

    $advisory2 = DiskLayoutAdvisory::factory()->create([
        'storage_item_id' => $item2->id,
        'proxmox_guest_type' => ProxmoxGuestType::VM,
        'status' => DiskLayoutAdvisoryStatus::USER_CONFIRMED_RUN,
        'last_restore_safety_result_id' => $run->id,
    ]);

    $this->actingAs($f['user'])
        ->get(route('servers.verification', $f['server']))
        ->assertOk()
        ->assertSee('jellyfin_cache')
        ->assertSee('prometheus_data')
        ->assertSee('VM', 2); // both advisories are VM type
});

it('guest users are redirected to login', function (): void {
    $server = Server::factory()->create();

    $this->get(route('servers.verification', $server))
        ->assertRedirect(route('login'));
});

it('in-flight RESTORE_TEST run renders the sticky bar with correct label and badge', function (): void {
    $user = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $user->id]);

    HostFact::factory()->create([
        'server_id' => $server->id,
        'is_proxmox_guest' => false,
    ]);

    // Create an in-flight RESTORE_TEST run
    VerificationRun::factory()->create([
        'server_id' => $server->id,
        'kind' => VerificationRunKind::RESTORE_TEST,
        'status' => VerificationRunStatus::RUNNING,
        'started_at' => now()->subMinutes(2),
    ]);

    $this->actingAs($user)
        ->get(route('servers.verification', $server))
        ->assertOk()
        ->assertSee('in-flight-bar', false) // data-test attribute
        ->assertSee('Verification run in progress')
        ->assertSee('Running'); // badge label from status
});

it('in-flight INTEGRITY run renders the sticky bar with correct label and badge', function (): void {
    $user = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $user->id]);

    HostFact::factory()->create([
        'server_id' => $server->id,
        'is_proxmox_guest' => false,
    ]);

    // Create an in-flight INTEGRITY run
    VerificationRun::factory()->create([
        'server_id' => $server->id,
        'kind' => VerificationRunKind::INTEGRITY,
        'status' => VerificationRunStatus::QUEUED,
        'started_at' => now()->subMinutes(1),
    ]);

    $this->actingAs($user)
        ->get(route('servers.verification', $server))
        ->assertOk()
        ->assertSee('in-flight-bar', false) // data-test attribute
        ->assertSee('Integrity check in progress')
        ->assertSee('Queued'); // badge label from status
});

it('both in-flight runs render the sticky bar with combined label and restore-test badge', function (): void {
    $user = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $user->id]);

    HostFact::factory()->create([
        'server_id' => $server->id,
        'is_proxmox_guest' => false,
    ]);

    // Create both in-flight runs
    VerificationRun::factory()->create([
        'server_id' => $server->id,
        'kind' => VerificationRunKind::RESTORE_TEST,
        'status' => VerificationRunStatus::RUNNING,
        'started_at' => now()->subMinutes(2),
    ]);

    VerificationRun::factory()->create([
        'server_id' => $server->id,
        'kind' => VerificationRunKind::INTEGRITY,
        'status' => VerificationRunStatus::QUEUED,
        'started_at' => now()->subMinutes(1),
    ]);

    $this->actingAs($user)
        ->get(route('servers.verification', $server))
        ->assertOk()
        ->assertSee('in-flight-bar', false) // data-test attribute
        ->assertSee('2 checks running — latest: Verification run in progress')
        ->assertSee('Running'); // badge from restore-test run (latest)
});

it('deep link via run query renders highlighted row', function (): void {
    $f = makeVerificationPageServer();

    $run = VerificationRun::factory()->create([
        'server_id' => $f['server']->id,
        'kind' => VerificationRunKind::RESTORE_TEST,
        'status' => VerificationRunStatus::PASSED,
        'started_at' => now()->subMinutes(10),
        'completed_at' => now()->subMinutes(5),
    ]);

    $response = $this->actingAs($f['user'])
        ->get(route('servers.verification', ['server' => $f['server'], 'run' => $run->id]));
    $response->assertOk()
        ->assertSeeHtml('data-test="run-highlight-'.$run->id.'"');

    $xpath = tableDom($response->getContent());
    $highlight = $xpath->query('//*[@data-test="run-highlight-'.$run->id.'"]')->item(0);
    expect($highlight)->not->toBeNull();
    $openingTag = serverVerificationPageOpeningTag($highlight);
    expect($openingTag)->toContain('ring-2')
        ->and($openingTag)->toContain('ring-access-blue')
        ->and($openingTag)->toContain('scrollIntoView');
});

it('deep link via query string sets runId for an owned run and renders the highlight marker', function (): void {
    $f = makeVerificationPageServer();

    $run = VerificationRun::factory()->create([
        'server_id' => $f['server']->id,
        'kind' => VerificationRunKind::RESTORE_TEST,
        'status' => VerificationRunStatus::PASSED,
        'started_at' => now()->subMinutes(10),
        'completed_at' => now()->subMinutes(5),
    ]);

    $this->actingAs($f['user']);

    Livewire::withQueryParams(['run' => $run->id])
        ->test('pages::servers.verification', ['server' => $f['server']])
        ->assertSet('runId', $run->id)
        ->assertSeeHtml('run-highlight-'.$run->id);
});

it('ignores a run id belonging to another server', function (): void {
    $f = makeVerificationPageServer();

    $otherUser = User::factory()->create();
    $otherServer = Server::factory()->create(['user_id' => $otherUser->id]);
    $foreignRun = VerificationRun::factory()->create([
        'server_id' => $otherServer->id,
        'kind' => VerificationRunKind::RESTORE_TEST,
        'status' => VerificationRunStatus::PASSED,
    ]);

    $this->actingAs($f['user']);

    Livewire::withQueryParams(['run' => $foreignRun->id])
        ->test('pages::servers.verification', ['server' => $f['server']])
        ->assertSet('runId', null)
        ->assertDontSeeHtml('run-highlight-');
});

it('neither in-flight run hides the sticky bar', function (): void {
    $user = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $user->id]);

    HostFact::factory()->create([
        'server_id' => $server->id,
        'is_proxmox_guest' => false,
    ]);

    // No in-flight runs, only completed ones
    VerificationRun::factory()->create([
        'server_id' => $server->id,
        'kind' => VerificationRunKind::RESTORE_TEST,
        'status' => VerificationRunStatus::PASSED,
        'started_at' => now()->subDays(1),
        'completed_at' => now()->subDays(1)->addMinutes(5),
    ]);

    $this->actingAs($user)
        ->get(route('servers.verification', $server))
        ->assertOk()
        ->assertDontSee('in-flight-bar', false); // data-test attribute should not be present
});

it('dismiss lifecycle: bar hides on dismiss and re-appears on new in-flight run after clear', function (): void {
    $user = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $user->id]);

    HostFact::factory()->create([
        'server_id' => $server->id,
        'is_proxmox_guest' => false,
    ]);

    // Create an in-flight RESTORE_TEST run
    $run = VerificationRun::factory()->create([
        'server_id' => $server->id,
        'kind' => VerificationRunKind::RESTORE_TEST,
        'status' => VerificationRunStatus::RUNNING,
        'started_at' => now()->subMinutes(2),
    ]);

    // First, verify bar is visible
    $this->actingAs($user)
        ->get(route('servers.verification', $server))
        ->assertOk()
        ->assertSee('in-flight-bar', false)
        ->assertSee('Verification run in progress');

    // Now test via Livewire component test to test the dismiss action
    $component = Livewire::test('pages::servers.verification', ['server' => $server])
        ->assertSee('in-flight-bar')
        ->call('dismissOpsBar')
        ->assertDontSee('in-flight-bar');

    // Mark the run as completed (terminal)
    $run->update([
        'status' => VerificationRunStatus::PASSED,
        'completed_at' => now(),
    ]);

    // Call clearPendingIfStale (which is the poll method) to reset the dismissal flag
    $component->call('clearPendingIfStale');

    // Create a NEW in-flight run
    $newRun = VerificationRun::factory()->create([
        'server_id' => $server->id,
        'kind' => VerificationRunKind::RESTORE_TEST,
        'status' => VerificationRunStatus::RUNNING,
        'started_at' => now()->subMinutes(1),
    ]);

    // Re-mount the component to pick up the new run
    $component = Livewire::test('pages::servers.verification', ['server' => $server]);

    // The bar should re-appear
    $component->assertSee('in-flight-bar')
        ->assertSee('Verification run in progress');
});

it('renders the cancel controls for a running run and canceling writes canceled, completed_at, and the note', function (): void {
    $f = makeVerificationPageServer();

    $run = VerificationRun::factory()->create([
        'server_id' => $f['server']->id,
        'kind' => VerificationRunKind::RESTORE_TEST,
        'status' => VerificationRunStatus::RUNNING,
        'started_at' => now()->subMinutes(2),
        'completed_at' => null,
        'results' => ['health_check' => 'healthy'],
    ]);

    $this->actingAs($f['user']);

    Livewire::test('pages::servers.verification', ['server' => $f['server']])
        // The history row action and the sticky-bar control both render for a RUNNING run.
        ->assertSeeHtml('data-test="cancel-verification-run-'.$run->id.'"')
        ->assertSeeHtml('data-test="cancel-verification-run-bar"')
        ->assertSeeHtml('data-test="in-flight-bar"')
        ->call('confirmCancelVerificationRun', $run->id)
        ->assertSet('showCancelVerificationModal', true)
        ->assertSet('cancelingVerificationRunId', $run->id)
        ->assertSeeHtml('data-test="confirm-cancel-verification-run"')
        ->call('cancelVerificationRun', app(AuditLogger::class))
        ->assertDispatched('toast-show', function ($name, $params): bool {
            return ($params['dataset']['variant'] ?? null) === 'success'
                && ($params['slots']['text'] ?? '') === 'Verification run canceled';
        })
        ->assertSet('showCancelVerificationModal', false)
        // Terminal run: the in-flight bar and its cancel control clear.
        ->assertDontSeeHtml('data-test="in-flight-bar"')
        ->assertDontSeeHtml('data-test="cancel-verification-run-bar"');

    $run->refresh();

    expect($run->status)->toBe(VerificationRunStatus::CANCELED)
        ->and($run->status->label())->toBe('Canceled')
        ->and($run->status->badgeColor())->toBe('amber')
        ->and($run->completed_at)->not->toBeNull()
        // The note is merged into results, not a replacement of them.
        ->and($run->results['canceled_note'] ?? null)->toBe('Canceled by operator')
        ->and($run->results['health_check'] ?? null)->toBe('healthy');

    $auditLog = AuditLog::latest('id')->first();

    expect($auditLog)->not->toBeNull()
        ->and($auditLog->action)->toBe(AuditAction::VERIFICATION_RUN)
        ->and($auditLog->result)->toBe(AuditResult::FAILURE)
        ->and($auditLog->resource_type)->toBe(VerificationRun::class)
        ->and($auditLog->resource_id)->toBe($run->id)
        ->and($auditLog->resource_label)->toBe("Verification run #{$run->id} canceled by operator");
});

it('cancels a queued run the same way', function (): void {
    $f = makeVerificationPageServer();

    $run = VerificationRun::factory()->create([
        'server_id' => $f['server']->id,
        'kind' => VerificationRunKind::RESTORE_TEST,
        'status' => VerificationRunStatus::QUEUED,
        'started_at' => null,
        'completed_at' => null,
        'results' => null,
    ]);

    $this->actingAs($f['user']);

    Livewire::test('pages::servers.verification', ['server' => $f['server']])
        ->assertSeeHtml('data-test="cancel-verification-run-'.$run->id.'"')
        ->assertSeeHtml('data-test="cancel-verification-run-bar"')
        ->call('confirmCancelVerificationRun', $run->id)
        ->assertSet('showCancelVerificationModal', true)
        ->call('cancelVerificationRun', app(AuditLogger::class))
        ->assertDispatched('toast-show', function ($name, $params): bool {
            return ($params['dataset']['variant'] ?? null) === 'success'
                && ($params['slots']['text'] ?? '') === 'Verification run canceled';
        })
        ->assertSet('showCancelVerificationModal', false);

    $run->refresh();

    expect($run->status)->toBe(VerificationRunStatus::CANCELED)
        ->and($run->completed_at)->not->toBeNull()
        ->and($run->results['canceled_note'] ?? null)->toBe('Canceled by operator');
});

it('rejects canceling a passed run with a danger toast and leaves it unchanged', function (): void {
    $f = makeVerificationPageServer();

    $run = VerificationRun::factory()->create([
        'server_id' => $f['server']->id,
        'kind' => VerificationRunKind::RESTORE_TEST,
        'status' => VerificationRunStatus::PASSED,
        'started_at' => now()->subMinutes(10),
        'completed_at' => now()->subMinutes(5),
        'results' => ['health_check' => 'healthy'],
    ]);

    $originalCompletedAt = $run->completed_at?->getTimestamp();

    $this->actingAs($f['user']);

    Livewire::test('pages::servers.verification', ['server' => $f['server']])
        // A terminal row exposes no cancel control.
        ->assertDontSeeHtml('data-test="cancel-verification-run-'.$run->id.'"')
        ->call('confirmCancelVerificationRun', $run->id)
        ->assertSet('showCancelVerificationModal', true)
        ->call('cancelVerificationRun', app(AuditLogger::class))
        ->assertDispatched('toast-show', function ($name, $params): bool {
            return ($params['dataset']['variant'] ?? null) === 'danger'
                && ($params['slots']['text'] ?? '') === 'The run is no longer queued or running';
        });

    $run->refresh();

    expect($run->status)->toBe(VerificationRunStatus::PASSED)
        ->and($run->completed_at?->getTimestamp())->toBe($originalCompletedAt)
        ->and($run->results)->toBe(['health_check' => 'healthy'])
        ->and(AuditLog::count())->toBe(0);
});

it('rejects a run id belonging to another server and leaves that run unchanged', function (): void {
    $f = makeVerificationPageServer();

    $otherUser = User::factory()->create();
    $otherServer = Server::factory()->create(['user_id' => $otherUser->id]);
    $foreignRun = VerificationRun::factory()->create([
        'server_id' => $otherServer->id,
        'kind' => VerificationRunKind::RESTORE_TEST,
        'status' => VerificationRunStatus::RUNNING,
        'started_at' => now()->subMinutes(2),
        'completed_at' => null,
    ]);

    $this->actingAs($f['user']);

    Livewire::test('pages::servers.verification', ['server' => $f['server']])
        ->call('confirmCancelVerificationRun', $foreignRun->id)
        ->assertSet('showCancelVerificationModal', true)
        ->call('cancelVerificationRun', app(AuditLogger::class))
        ->assertDispatched('toast-show', function ($name, $params): bool {
            return ($params['dataset']['variant'] ?? null) === 'danger'
                && ($params['slots']['text'] ?? '') === 'The run is no longer queued or running';
        });

    $foreignRun->refresh();

    expect($foreignRun->status)->toBe(VerificationRunStatus::RUNNING)
        ->and($foreignRun->completed_at)->toBeNull()
        ->and($foreignRun->results['canceled_note'] ?? null)->toBeNull()
        // The page server's relationship resolves the run: nothing was written anywhere.
        ->and(VerificationRun::where('server_id', $f['server']->id)->count())->toBe(0)
        ->and(AuditLog::count())->toBe(0);
});

it('shows failure details for failed run with error', function (): void {
    $f = makeVerificationPageServer();

    $run = VerificationRun::factory()->failed()->create([
        'server_id' => $f['server']->id,
        'kind' => VerificationRunKind::RESTORE_TEST,
        'started_at' => now()->subMinutes(10),
        'completed_at' => now()->subMinutes(5),
        'results' => ['error' => 'Restore failed: permission denied'],
    ]);

    $this->actingAs($f['user']);
    $component = Livewire::test('pages::servers.verification', ['server' => $f['server']])
        ->call('toggleRunDetails', $run->id);
    $component->assertSeeHtml('data-test="toggle-run-details-'.$run->id.'"')
        ->assertSeeHtml('data-test="run-details-'.$run->id.'"')
        ->assertSee('Restore failed: permission denied');

    $html = $component->html();
    assertElementHasClass($html, 'toggle-run-details-'.$run->id, 'row-action');
});

it('shows placeholder for failed run without error', function (): void {
    $f = makeVerificationPageServer();

    $run = VerificationRun::factory()->failed()->create([
        'server_id' => $f['server']->id,
        'kind' => VerificationRunKind::RESTORE_TEST,
        'started_at' => now()->subMinutes(10),
        'completed_at' => now()->subMinutes(5),
        'results' => [],
    ]);

    $this->actingAs($f['user']);
    Livewire::test('pages::servers.verification', ['server' => $f['server']])
        ->call('toggleRunDetails', $run->id)
        ->assertSeeHtml('data-test="toggle-run-details-'.$run->id.'"')
        ->assertSeeHtml('data-test="run-details-'.$run->id.'"')
        ->assertSee('Run failed — no error output was captured.');
});

it('shows health_check and disk_space for passed run when present', function (): void {
    $f = makeVerificationPageServer();

    $run = VerificationRun::factory()->create([
        'server_id' => $f['server']->id,
        'kind' => VerificationRunKind::RESTORE_TEST,
        'status' => VerificationRunStatus::PASSED,
        'started_at' => now()->subMinutes(10),
        'completed_at' => now()->subMinutes(5),
        'results' => [
            'health_check' => 'ok',
            'disk_space' => ['free' => '100GB'],
        ],
    ]);

    $this->actingAs($f['user']);
    Livewire::test('pages::servers.verification', ['server' => $f['server']])
        ->call('toggleRunDetails', $run->id)
        ->assertSeeHtml('data-test="toggle-run-details-'.$run->id.'"')
        ->assertSeeHtml('data-test="run-details-'.$run->id.'"')
        ->assertSee('health_check')
        ->assertSee('ok')
        ->assertSee('disk_space')
        ->assertSee('whitespace-pre-wrap break-all font-mono text-sm', false);
});

it('renders the verification history table as a horizontally scrollable region', function (): void {
    $f = makeVerificationPageServer();

    $run = VerificationRun::factory()->create([
        'server_id' => $f['server']->id,
        'kind' => VerificationRunKind::RESTORE_TEST,
        'status' => VerificationRunStatus::PASSED,
        'started_at' => now()->subMinutes(10),
        'completed_at' => now()->subMinutes(5),
    ]);

    $this->actingAs($f['user']);

    $html = Livewire::test('pages::servers.verification', ['server' => $f['server']])->html();

    assertScrollRegion($html, 'Verification history', 'min-w-[48rem]');

    // The trailing Details cell pins to the right edge so the build action
    // stays reachable while the table scrolls horizontally.
    $actionsCell = tableDom($html)
        ->query('//*[@data-test="toggle-run-details-'.$run->id.'"]/ancestor::td[1]')
        ->item(0);

    expect($actionsCell)->not->toBeNull()
        ->and($actionsCell->getAttribute('class'))->toContain('last:sticky');
});

it('verification run action group uses stacked-on-mobile layout', function (): void {
    $f = makeVerificationPageServer();

    VerificationRun::factory()->create([
        'server_id' => $f['server']->id,
        'kind' => VerificationRunKind::RESTORE_TEST,
        'status' => VerificationRunStatus::QUEUED,
    ]);

    $this->actingAs($f['user']);

    Livewire::test('pages::servers.verification', ['server' => $f['server']])
        ->assertSee('flex flex-col items-end gap-1 sm:flex-row sm:items-center sm:justify-end sm:gap-2', false);
});

it('restore-safety card header stacks on mobile', function (): void {
    $f = makeVerificationPageServer();

    $run = VerificationRun::factory()->create([
        'server_id' => $f['server']->id,
        'kind' => VerificationRunKind::RESTORE_SAFETY,
        'status' => VerificationRunStatus::PASSED,
        'started_at' => now()->subMinutes(5),
        'completed_at' => now(),
    ]);

    DiskLayoutAdvisory::factory()->create([
        'storage_item_id' => $f['item']->id,
        'proxmox_guest_type' => ProxmoxGuestType::VM,
        'status' => DiskLayoutAdvisoryStatus::USER_CONFIRMED_RUN,
        'last_restore_safety_result_id' => $run->id,
    ]);

    $this->actingAs($f['user']);

    $html = Livewire::test('pages::servers.verification', ['server' => $f['server']])->html();

    expect($html)->toContain('flex flex-col gap-2 sm:flex-row sm:items-start sm:justify-between')
        ->and($html)->toContain('break-all')
        ->and($html)->toContain('flex flex-wrap items-center gap-2');
});

it('renders one row per child for a multi-application run with status, health, RTO, and error', function (): void {
    $f = makeVerificationPageServer();

    $run = VerificationRun::factory()->create([
        'server_id' => $f['server']->id,
        'kind' => VerificationRunKind::RESTORE_TEST,
        'status' => VerificationRunStatus::PASSED,
        'rto_seconds' => 300,
        'started_at' => now()->subMinutes(10),
        'completed_at' => now()->subMinutes(5),
        'results' => ['health_check' => 'healthy'],
    ]);

    VerificationRunApplication::create([
        'verification_run_id' => $run->id,
        'application_name' => 'Jellyfin',
        'status' => VerificationRunApplicationStatus::PASSED,
        'health_check' => 'healthy',
        'rto_seconds' => 120,
        'error' => null,
    ]);

    VerificationRunApplication::create([
        'verification_run_id' => $run->id,
        'application_name' => 'Immich',
        'status' => VerificationRunApplicationStatus::FAILED,
        'health_check' => 'unhealthy',
        'rto_seconds' => 90,
        'error' => 'restore failed: permission denied',
    ]);

    $this->actingAs($f['user']);
    Livewire::test('pages::servers.verification', ['server' => $f['server']])
        ->call('toggleRunDetails', $run->id)
        ->assertSeeHtml('data-test="run-details-'.$run->id.'"')
        ->assertSee('Jellyfin')
        ->assertSee('Immich')
        ->assertSee('Passed')
        ->assertSee('Failed')
        ->assertSee('healthy')
        ->assertSee('unhealthy')
        ->assertSee('2m00s')
        ->assertSee('1m30s')
        ->assertSee('restore failed: permission denied');
});

it('still renders the health_check/disk_space/restore_safety block for a legacy run with no children', function (): void {
    $f = makeVerificationPageServer();

    $run = VerificationRun::factory()->create([
        'server_id' => $f['server']->id,
        'kind' => VerificationRunKind::RESTORE_TEST,
        'status' => VerificationRunStatus::PASSED,
        'started_at' => now()->subMinutes(10),
        'completed_at' => now()->subMinutes(5),
        'results' => [
            'health_check' => 'ok',
            'disk_space' => ['free' => '100GB'],
            'restore_safety' => 'safe',
        ],
    ]);

    $this->actingAs($f['user']);
    Livewire::test('pages::servers.verification', ['server' => $f['server']])
        ->call('toggleRunDetails', $run->id)
        ->assertSeeHtml('data-test="run-details-'.$run->id.'"')
        ->assertSee('health_check')
        ->assertSee('ok')
        ->assertSee('disk_space')
        ->assertSee('restore_safety')
        ->assertSee('safe');
});

it('keeps the aggregate status and RTO row unchanged for a multi-application run', function (): void {
    $f = makeVerificationPageServer();

    $run = VerificationRun::factory()->create([
        'server_id' => $f['server']->id,
        'kind' => VerificationRunKind::RESTORE_TEST,
        'status' => VerificationRunStatus::PASSED,
        'rto_seconds' => 300,
        'started_at' => now()->subMinutes(10),
        'completed_at' => now()->subMinutes(5),
    ]);

    VerificationRunApplication::create([
        'verification_run_id' => $run->id,
        'application_name' => 'Jellyfin',
        'status' => VerificationRunApplicationStatus::PASSED,
        'health_check' => 'healthy',
        'rto_seconds' => 120,
    ]);

    $this->actingAs($f['user'])
        ->get(route('servers.verification', $f['server']))
        ->assertOk()
        ->assertSee('Passed')
        ->assertSee('5m00s');
});

it('renders per-application rows in ascending child id order', function (): void {
    $f = makeVerificationPageServer();

    $run = VerificationRun::factory()->create([
        'server_id' => $f['server']->id,
        'kind' => VerificationRunKind::RESTORE_TEST,
        'status' => VerificationRunStatus::PASSED,
        'rto_seconds' => 300,
        'started_at' => now()->subMinutes(10),
        'completed_at' => now()->subMinutes(5),
    ]);

    // Inserted first => lower id, but named so it sorts after the second by name.
    VerificationRunApplication::create([
        'verification_run_id' => $run->id,
        'application_name' => 'ZetaApp',
        'status' => VerificationRunApplicationStatus::PASSED,
        'health_check' => 'healthy',
        'rto_seconds' => 120,
        'error' => null,
    ]);

    VerificationRunApplication::create([
        'verification_run_id' => $run->id,
        'application_name' => 'AlphaApp',
        'status' => VerificationRunApplicationStatus::FAILED,
        'health_check' => 'unhealthy',
        'rto_seconds' => 90,
        'error' => 'restore failed: permission denied',
    ]);

    $this->actingAs($f['user']);
    Livewire::test('pages::servers.verification', ['server' => $f['server']])
        ->call('toggleRunDetails', $run->id)
        ->assertSeeInOrder(['ZetaApp', 'AlphaApp']);
});

it('eager-loads applications for the history query without one child query per run', function (): void {
    $f = makeVerificationPageServer();

    $runCount = 4;
    for ($i = 0; $i < $runCount; $i++) {
        $run = VerificationRun::factory()->create([
            'server_id' => $f['server']->id,
            'kind' => VerificationRunKind::RESTORE_TEST,
            'status' => VerificationRunStatus::PASSED,
            'rto_seconds' => 300,
            'started_at' => now()->subMinutes(10 + $i),
            'completed_at' => now()->subMinutes(5 + $i),
        ]);

        VerificationRunApplication::create([
            'verification_run_id' => $run->id,
            'application_name' => 'App'.$i,
            'status' => VerificationRunApplicationStatus::PASSED,
            'health_check' => 'healthy',
            'rto_seconds' => 60,
            'error' => null,
        ]);
    }

    $this->actingAs($f['user']);

    DB::enableQueryLog();
    Livewire::test('pages::servers.verification', ['server' => $f['server']])->assertOk();
    $queries = DB::getQueryLog();
    DB::disableQueryLog();

    $childQueries = array_values(array_filter($queries, static function (array $query): bool {
        return str_contains($query['query'], 'verification_run_apps');
    }));

    expect(count($childQueries))->toBeLessThan($runCount)
        ->and(count($childQueries))->toBeLessThanOrEqual(1);
});

it('wraps a long failure error and exposes a copy button carrying the full error', function (): void {
    $f = makeVerificationPageServer();

    $error = 'Restore failed: '.str_repeat('permission denied ', 40);

    $run = VerificationRun::factory()->failed()->create([
        'server_id' => $f['server']->id,
        'kind' => VerificationRunKind::RESTORE_TEST,
        'started_at' => now()->subMinutes(10),
        'completed_at' => now()->subMinutes(5),
        'results' => ['error' => $error],
    ]);

    $this->actingAs($f['user']);
    $component = Livewire::test('pages::servers.verification', ['server' => $f['server']])
        ->call('toggleRunDetails', $run->id);

    $html = $component->html();

    assertElementHasClass($html, 'failure-note-text', 'whitespace-pre-wrap');
    assertElementHasClass($html, 'failure-note-text', 'text-red-600');
    assertElementLacksClass($html, 'failure-note-text', 'overflow-auto');
    expect($html)->toContain('data-test="copy-failure-note"');

    preg_match('/^.*data-test="copy-failure-note".*$/m', $html, $matches);
    expect($matches[0] ?? '')->toContain($error);
});

it('keeps the expanded run-details row as the immediate next tr sibling of its run row', function (): void {
    $f = makeVerificationPageServer();

    $olderRun = VerificationRun::factory()->create([
        'server_id' => $f['server']->id,
        'kind' => VerificationRunKind::RESTORE_TEST,
        'status' => VerificationRunStatus::PASSED,
        'started_at' => now()->subDay(),
        'completed_at' => now()->subDay()->addMinutes(5),
        'created_at' => now()->subDay(),
    ]);

    $latestRun = VerificationRun::factory()->create([
        'server_id' => $f['server']->id,
        'kind' => VerificationRunKind::RESTORE_TEST,
        'status' => VerificationRunStatus::PASSED,
        'started_at' => now(),
        'completed_at' => now()->addMinutes(5),
        'created_at' => now(),
    ]);

    $this->actingAs($f['user']);

    $component = Livewire::test('pages::servers.verification', ['server' => $f['server']])
        ->call('toggleRunDetails', $latestRun->id);

    $html = $component->html();

    $xpath = tableDom($html);

    $runRow = null;
    foreach ($xpath->query('//tr') as $candidate) {
        if ($candidate->getAttribute('wire:key') === 'table-'.$latestRun->id) {
            $runRow = $candidate;
            break;
        }
    }
    expect($runRow)->not->toBeNull();

    // The run row and its details row share the same keyed tbody (flux:table.rows).
    $runTbody = $runRow->parentNode;
    while ($runTbody && $runTbody->nodeType !== XML_ELEMENT_NODE) {
        $runTbody = $runTbody->parentNode;
    }
    expect($runTbody)->not->toBeNull();
    expect($runTbody->nodeName)->toBe('tbody');
    expect($runTbody->getAttribute('wire:key'))->toBe('run-'.$latestRun->id);

    $detailsRow = $runRow->nextSibling;
    while ($detailsRow && $detailsRow->nodeType !== XML_ELEMENT_NODE) {
        $detailsRow = $detailsRow->nextSibling;
    }

    expect($detailsRow)->not->toBeNull();
    expect($detailsRow->nodeName)->toBe('tr');
    expect($detailsRow->getAttribute('wire:key'))->toBe('run-details-'.$latestRun->id);
    expect($detailsRow->parentNode)->toBe($runTbody);

    // The first/latest group is not the last group: a following keyed tbody exists.
    $followingTbody = $runTbody->nextSibling;
    while ($followingTbody && $followingTbody->nodeType !== XML_ELEMENT_NODE) {
        $followingTbody = $followingTbody->nextSibling;
    }
    expect($followingTbody)->not->toBeNull();
    expect($followingTbody->nodeName)->toBe('tbody');
    expect($followingTbody->getAttribute('wire:key'))->not->toBe('');
});

it('renders the placeholder and no copy button for a failed run without an error', function (): void {
    $f = makeVerificationPageServer();

    $run = VerificationRun::factory()->failed()->create([
        'server_id' => $f['server']->id,
        'kind' => VerificationRunKind::RESTORE_TEST,
        'started_at' => now()->subMinutes(10),
        'completed_at' => now()->subMinutes(5),
        'results' => [],
    ]);

    $this->actingAs($f['user']);
    $html = Livewire::test('pages::servers.verification', ['server' => $f['server']])
        ->call('toggleRunDetails', $run->id)
        ->html();

    expect($html)->toContain('Run failed — no error output was captured.')
        ->and($html)->not->toContain('data-test="copy-failure-note"');
});

it('wraps a long application error and exposes a copy button carrying the full error', function (): void {
    $f = makeVerificationPageServer();

    $error = 'restore failed: '.str_repeat('permission denied ', 40);

    $run = VerificationRun::factory()->create([
        'server_id' => $f['server']->id,
        'kind' => VerificationRunKind::RESTORE_TEST,
        'status' => VerificationRunStatus::PASSED,
        'started_at' => now()->subMinutes(10),
        'completed_at' => now()->subMinutes(5),
        'results' => ['health_check' => 'healthy'],
    ]);

    VerificationRunApplication::create([
        'verification_run_id' => $run->id,
        'application_name' => 'Immich',
        'status' => VerificationRunApplicationStatus::FAILED,
        'health_check' => 'unhealthy',
        'rto_seconds' => 90,
        'error' => $error,
    ]);

    $this->actingAs($f['user']);
    $html = Livewire::test('pages::servers.verification', ['server' => $f['server']])
        ->call('toggleRunDetails', $run->id)
        ->html();

    expect($html)->toContain('whitespace-pre-wrap break-all font-mono text-sm')
        ->and($html)->toContain('overflow-y-auto')
        ->and($html)->toContain('x-on:click.stop');

    preg_match_all('/navigator\.clipboard\?\.writeText\((.*?)\);/s', $html, $matches);
    $matched = '';
    foreach ($matches[0] as $candidate) {
        if (str_contains($candidate, $error)) {
            $matched = $candidate;
            break;
        }
    }
    expect($matched)->toContain($error);
});

it('renders the placeholder and no copy button for a null application error', function (): void {
    $f = makeVerificationPageServer();

    $run = VerificationRun::factory()->create([
        'server_id' => $f['server']->id,
        'kind' => VerificationRunKind::RESTORE_TEST,
        'status' => VerificationRunStatus::PASSED,
        'started_at' => now()->subMinutes(10),
        'completed_at' => now()->subMinutes(5),
        'results' => [],
    ]);

    VerificationRunApplication::create([
        'verification_run_id' => $run->id,
        'application_name' => 'Jellyfin',
        'status' => VerificationRunApplicationStatus::PASSED,
        'health_check' => 'healthy',
        'rto_seconds' => 120,
        'error' => null,
    ]);

    $this->actingAs($f['user']);
    $html = Livewire::test('pages::servers.verification', ['server' => $f['server']])
        ->call('toggleRunDetails', $run->id)
        ->html();

    expect($html)->toContain('—')
        ->and($html)->not->toContain('navigator.clipboard?.writeText(');
});

it('wraps a long results value and exposes a copy button carrying the full results text', function (): void {
    $f = makeVerificationPageServer();

    $longValue = str_repeat('healthy-', 40);

    $run = VerificationRun::factory()->create([
        'server_id' => $f['server']->id,
        'kind' => VerificationRunKind::RESTORE_TEST,
        'status' => VerificationRunStatus::PASSED,
        'started_at' => now()->subMinutes(10),
        'completed_at' => now()->subMinutes(5),
        'results' => [
            'health_check' => $longValue,
        ],
    ]);

    $this->actingAs($f['user']);
    $html = Livewire::test('pages::servers.verification', ['server' => $f['server']])
        ->call('toggleRunDetails', $run->id)
        ->html();

    expect($html)->toContain('whitespace-pre-wrap break-all font-mono text-sm')
        ->and($html)->toContain('overflow-y-auto');

    $resultLines = 'health_check: '.$longValue;

    preg_match_all('/navigator\.clipboard\?\.writeText\((.*?)\);/s', $html, $matches);
    $matched = '';
    foreach ($matches[0] as $candidate) {
        if (str_contains($candidate, $longValue)) {
            $matched = $candidate;
            break;
        }
    }
    expect($matched)->toContain($longValue);
});

it('shows failure class details for a failed run with results.failure', function (): void {
    $f = makeVerificationPageServer();

    $failureClass = RestoreTestFailureClass::Connect;

    $run = VerificationRun::factory()->failed()->create([
        'server_id' => $f['server']->id,
        'kind' => VerificationRunKind::RESTORE_TEST,
        'started_at' => now()->subMinutes(10),
        'completed_at' => now()->subMinutes(5),
        'results' => [
            'error' => 'Restore failed: permission denied',
            'failure' => [
                'class' => $failureClass->value,
                'label' => $failureClass->label(),
                'hint' => $failureClass->hint(),
                'retryable' => true,
                'application' => 'Immich',
            ],
        ],
    ]);

    VerificationRunApplication::create([
        'verification_run_id' => $run->id,
        'application_name' => 'Immich',
        'status' => VerificationRunApplicationStatus::FAILED,
        'health_check' => 'unhealthy',
        'rto_seconds' => 90,
        'error' => 'restore failed: permission denied',
        'failure_class' => $failureClass,
    ]);

    $this->actingAs($f['user']);
    $html = Livewire::test('pages::servers.verification', ['server' => $f['server']])
        ->call('toggleRunDetails', $run->id)
        ->html();

    expect($html)->toContain('data-test="failure-class"')
        ->and($html)->toContain($failureClass->label())
        ->and($html)->toContain($failureClass->hint())
        ->and($html)->toContain('data-test="failure-retryable"')
        ->and($html)->toContain('data-test="child-failure-class"')
        ->and($html)->toContain($failureClass->label());
});

it('shows Readiness failure details without retryable marker', function (): void {
    $f = makeVerificationPageServer();

    $failureClass = RestoreTestFailureClass::Readiness;

    $run = VerificationRun::factory()->failed()->create([
        'server_id' => $f['server']->id,
        'kind' => VerificationRunKind::RESTORE_TEST,
        'started_at' => now()->subMinutes(10),
        'completed_at' => now()->subMinutes(5),
        'results' => [
            'error' => 'Restore failed: readiness check timed out',
            'failure' => [
                'class' => $failureClass->value,
                'label' => $failureClass->label(),
                'hint' => $failureClass->hint(),
                'retryable' => false,
                'application' => 'Immich',
            ],
        ],
    ]);

    VerificationRunApplication::create([
        'verification_run_id' => $run->id,
        'application_name' => 'Immich',
        'status' => VerificationRunApplicationStatus::FAILED,
        'health_check' => 'unhealthy',
        'rto_seconds' => 90,
        'error' => 'restore failed: readiness check timed out',
        'failure_class' => $failureClass,
    ]);

    $this->actingAs($f['user']);
    $html = Livewire::test('pages::servers.verification', ['server' => $f['server']])
        ->call('toggleRunDetails', $run->id)
        ->html();

    expect($html)->toContain('data-test="failure-class"')
        ->and($html)->toContain($failureClass->label())
        ->and($html)->toContain($failureClass->hint())
        ->and($html)->toContain('HEALTHCHECK')
        ->and($html)->not->toContain('data-test="failure-retryable"')
        ->and($html)->toContain('data-test="child-failure-class"')
        ->and($html)->toContain($failureClass->label());
});

it('shows no failure class for a legacy failed run without results.failure', function (): void {
    $f = makeVerificationPageServer();

    $run = VerificationRun::factory()->failed()->create([
        'server_id' => $f['server']->id,
        'kind' => VerificationRunKind::RESTORE_TEST,
        'started_at' => now()->subMinutes(10),
        'completed_at' => now()->subMinutes(5),
        'results' => ['error' => 'Restore failed: permission denied'],
    ]);

    VerificationRunApplication::create([
        'verification_run_id' => $run->id,
        'application_name' => 'Immich',
        'status' => VerificationRunApplicationStatus::FAILED,
        'health_check' => 'unhealthy',
        'rto_seconds' => 90,
        'error' => 'restore failed: permission denied',
        'failure_class' => null,
    ]);

    $this->actingAs($f['user']);
    $html = Livewire::test('pages::servers.verification', ['server' => $f['server']])
        ->call('toggleRunDetails', $run->id)
        ->html();

    expect($html)->not->toContain('data-test="failure-class"')
        ->and($html)->toContain('data-test="failure-note"')
        ->and($html)->toContain('data-test="child-failure-class">—</span>');
});

it('renders the Config files not staged block when a run carries dropped_env_files', function (): void {
    $f = makeVerificationPageServer();

    VerificationRun::factory()->create([
        'server_id' => $f['server']->id,
        'kind' => VerificationRunKind::RESTORE_TEST,
        'status' => VerificationRunStatus::PASSED,
        'started_at' => now()->subMinutes(10),
        'completed_at' => now()->subMinutes(5),
        'results' => [
            'dropped_env_files' => [
                ['project' => 'my-stack', 'service' => 'web', 'path' => '/data/coolify/source/.env'],
            ],
        ],
    ]);

    $this->actingAs($f['user']);
    Livewire::test('pages::servers.verification', ['server' => $f['server']])
        ->assertSee('Config files not staged')
        ->assertSee('my-stack')
        ->assertSee('web')
        ->assertSee('/data/coolify/source/.env')
        ->assertSee('the verification helper container sees only the staged tree; the stack ran without it');
});

it('does not render the Config files not staged block when no run carries dropped_env_files', function (): void {
    $f = makeVerificationPageServer();

    VerificationRun::factory()->create([
        'server_id' => $f['server']->id,
        'kind' => VerificationRunKind::RESTORE_TEST,
        'status' => VerificationRunStatus::PASSED,
        'started_at' => now()->subMinutes(10),
        'completed_at' => now()->subMinutes(5),
        'results' => ['health_check' => 'healthy'],
    ]);

    $this->actingAs($f['user']);
    Livewire::test('pages::servers.verification', ['server' => $f['server']])
        ->assertDontSee('Config files not staged');
});

it('renders the Skipped orphaned volumes block when a run carries skipped_volumes', function (): void {
    $f = makeVerificationPageServer();

    VerificationRun::factory()->create([
        'server_id' => $f['server']->id,
        'kind' => VerificationRunKind::RESTORE_TEST,
        'status' => VerificationRunStatus::PASSED,
        'started_at' => now()->subMinutes(10),
        'completed_at' => now()->subMinutes(5),
        'results' => [
            'skipped_volumes' => [
                ['project' => 'my-stack', 'volume' => 'orphan-data', 'message' => 'volume orphan-data is not declared in the compose files of project my-stack'],
            ],
        ],
    ]);

    $this->actingAs($f['user']);
    Livewire::test('pages::servers.verification', ['server' => $f['server']])
        ->assertSee('Skipped orphaned volumes')
        ->assertSee('volume orphan-data is not declared in the compose files of project my-stack');
});

it('does not render the Skipped orphaned volumes block when no run carries skipped_volumes', function (): void {
    $f = makeVerificationPageServer();

    VerificationRun::factory()->create([
        'server_id' => $f['server']->id,
        'kind' => VerificationRunKind::RESTORE_TEST,
        'status' => VerificationRunStatus::PASSED,
        'started_at' => now()->subMinutes(10),
        'completed_at' => now()->subMinutes(5),
        'results' => ['health_check' => 'healthy'],
    ]);

    $this->actingAs($f['user']);
    Livewire::test('pages::servers.verification', ['server' => $f['server']])
        ->assertDontSee('Skipped orphaned volumes');
});

it('shows run and application ids in verification history', function (): void {
    $f = makeVerificationPageServer();

    $run = VerificationRun::factory()->create([
        'server_id' => $f['server']->id,
        'kind' => VerificationRunKind::RESTORE_TEST,
        'status' => VerificationRunStatus::PASSED,
        'rto_seconds' => 300,
        'started_at' => now()->subMinutes(10),
        'completed_at' => now()->subMinutes(5),
    ]);

    $application = Application::factory()->create(['server_id' => $f['server']->id]);

    VerificationRunApplication::create([
        'verification_run_id' => $run->id,
        'application_id' => $application->id,
        'application_name' => 'Jellyfin',
        'status' => VerificationRunApplicationStatus::PASSED,
        'health_check' => 'healthy',
        'rto_seconds' => 120,
        'error' => null,
    ]);

    $this->actingAs($f['user']);
    $html = Livewire::test('pages::servers.verification', ['server' => $f['server']])
        ->call('toggleRunDetails', $run->id)
        ->html();

    expect($html)->toContain('data-test="run-id-'.$run->id.'"')
        ->and($html)->toContain('#'.$run->id)
        ->and($html)->toContain('data-test="child-application-id-'.$application->id.'"')
        ->and($html)->toContain('app #'.$application->id)
        ->and($html)->toContain('colspan="7"');
});

it('renders missing application id marker without error', function (): void {
    $f = makeVerificationPageServer();

    $run = VerificationRun::factory()->create([
        'server_id' => $f['server']->id,
        'kind' => VerificationRunKind::RESTORE_TEST,
        'status' => VerificationRunStatus::PASSED,
        'rto_seconds' => 300,
        'started_at' => now()->subMinutes(10),
        'completed_at' => now()->subMinutes(5),
    ]);

    VerificationRunApplication::create([
        'verification_run_id' => $run->id,
        'application_id' => null,
        'application_name' => 'Jellyfin',
        'status' => VerificationRunApplicationStatus::PASSED,
        'health_check' => 'healthy',
        'rto_seconds' => 120,
        'error' => null,
    ]);

    $this->actingAs($f['user']);
    $html = Livewire::test('pages::servers.verification', ['server' => $f['server']])
        ->call('toggleRunDetails', $run->id)
        ->html();

    expect($html)->toContain('data-test="child-application-id-missing"');
});

it('renders stack summary row with display name, status, health, RTO, failure class/hint, and error with data-test hooks', function (): void {
    $f = makeVerificationPageServer();

    $run = VerificationRun::factory()->create([
        'server_id' => $f['server']->id,
        'kind' => VerificationRunKind::RESTORE_TEST,
        'status' => VerificationRunStatus::PASSED,
        'rto_seconds' => 300,
        'started_at' => now()->subMinutes(10),
        'completed_at' => now()->subMinutes(5),
        'results' => ['health_check' => 'healthy'],
    ]);

    $stack = VerificationRunStack::create([
        'verification_run_id' => $run->id,
        'stack_key' => 'jellyfin-stack',
        'display_name' => 'Jellyfin Stack',
        'status' => VerificationRunApplicationStatus::FAILED,
        'health_check' => 'unhealthy',
        'rto_seconds' => 180,
        'error' => 'stack restore failed: permission denied',
        'failure_class' => RestoreTestFailureClass::Connect,
        'started_at' => now()->subMinutes(10),
        'completed_at' => now()->subMinutes(5),
    ]);

    // Two services belonging to the stack
    VerificationRunApplication::create([
        'verification_run_id' => $run->id,
        'verification_run_stack_id' => $stack->id,
        'application_name' => 'Jellyfin',
        'status' => VerificationRunApplicationStatus::FAILED,
        'health_check' => 'unhealthy',
        'rto_seconds' => 120,
        'error' => 'restore failed: permission denied',
        'failure_class' => RestoreTestFailureClass::Connect,
    ]);

    VerificationRunApplication::create([
        'verification_run_id' => $run->id,
        'verification_run_stack_id' => $stack->id,
        'application_name' => 'PostgreSQL',
        'status' => VerificationRunApplicationStatus::PASSED,
        'health_check' => 'healthy',
        'rto_seconds' => 60,
        'error' => null,
        'failure_class' => null,
    ]);

    // Standalone child (no stack)
    VerificationRunApplication::create([
        'verification_run_id' => $run->id,
        'application_name' => 'StandaloneApp',
        'status' => VerificationRunApplicationStatus::PASSED,
        'health_check' => 'healthy',
        'rto_seconds' => 90,
        'error' => null,
    ]);

    $this->actingAs($f['user']);
    $html = Livewire::test('pages::servers.verification', ['server' => $f['server']])
        ->call('toggleRunDetails', $run->id)
        ->html();

    // Stack row exists with correct data-test
    expect($html)->toContain('data-test="run-stack-'.$stack->id.'"')
        ->and($html)->toContain('Jellyfin Stack')
        ->and($html)->toContain('Failed')
        ->and($html)->toContain('unhealthy')
        ->and($html)->toContain('3m00s')
        ->and($html)->toContain('stack restore failed: permission denied');

    // Stack failure class and hint with data-test hooks
    expect($html)->toContain('data-test="stack-failure-class"')
        ->and($html)->toContain(RestoreTestFailureClass::Connect->label())
        ->and($html)->toContain('data-test="stack-failure-hint"')
        ->and($html)->toContain(RestoreTestFailureClass::Connect->hint());

    // Nested service rows under the stack (keyed tbody)
    expect($html)->toContain('wire:key="stack-tbody-'.$stack->id.'"')
        ->and($html)->toContain('Jellyfin')
        ->and($html)->toContain('PostgreSQL')
        ->and($html)->toContain('data-test="child-failure-class"')
        ->and($html)->toContain(RestoreTestFailureClass::Connect->label());

    // Standalone child still renders in the existing table (keyed tbody)
    expect($html)->toContain('wire:key="standalone-tbody"')
        ->and($html)->toContain('StandaloneApp')
        ->and($html)->toContain('1m30s');
});

it('shows stale-plan callout when a newer unfinalized plan exists', function (): void {
    $f = makeVerificationPageServer();

    $finalizedPlan = BackupPlan::factory()->create([
        'server_id' => $f['server']->id,
        'finalized_at' => now()->subDay(),
        'blocked_reason' => null,
    ]);

    $run = VerificationRun::factory()->create([
        'server_id' => $f['server']->id,
        'kind' => VerificationRunKind::RESTORE_TEST,
        'status' => VerificationRunStatus::PASSED,
    ]);

    RecoveryScore::factory()->create([
        'server_id' => $f['server']->id,
        'verification_run_id' => $run->id,
        'calculated_at' => now(),
    ]);

    // Newer unfinalized plan (higher id)
    BackupPlan::factory()->create([
        'server_id' => $f['server']->id,
        'finalized_at' => null,
        'blocked_reason' => null,
    ]);

    $this->actingAs($f['user'])
        ->get(route('servers.verification', $f['server']))
        ->assertOk()
        ->assertSeeHtml('data-test="verification-plan-stale"')
        ->assertSee('A newer backup plan exists')
        ->assertSee('Review and finalize the plan, then run verification to refresh the score.');
});

it('shows stale-plan callout when score predates latest finalized plan', function (): void {
    $f = makeVerificationPageServer();

    $plan = BackupPlan::factory()->create([
        'server_id' => $f['server']->id,
        'finalized_at' => now(),
        'blocked_reason' => null,
    ]);

    $run = VerificationRun::factory()->create([
        'server_id' => $f['server']->id,
        'kind' => VerificationRunKind::RESTORE_TEST,
        'status' => VerificationRunStatus::PASSED,
    ]);

    RecoveryScore::factory()->create([
        'server_id' => $f['server']->id,
        'verification_run_id' => $run->id,
        'calculated_at' => now()->subDay(),
    ]);

    $this->actingAs($f['user'])
        ->get(route('servers.verification', $f['server']))
        ->assertOk()
        ->assertSeeHtml('data-test="verification-plan-stale"')
        ->assertSee('Run verification to refresh the score.');
});

it('does not show stale-plan callout when latest plan matches score', function (): void {
    $f = makeVerificationPageServer();

    $plan = BackupPlan::factory()->create([
        'server_id' => $f['server']->id,
        'finalized_at' => now()->subDay(),
        'blocked_reason' => null,
    ]);

    $run = VerificationRun::factory()->create([
        'server_id' => $f['server']->id,
        'kind' => VerificationRunKind::RESTORE_TEST,
        'status' => VerificationRunStatus::PASSED,
    ]);

    RecoveryScore::factory()->create([
        'server_id' => $f['server']->id,
        'verification_run_id' => $run->id,
        'calculated_at' => now(),
    ]);

    $this->actingAs($f['user'])
        ->get(route('servers.verification', $f['server']))
        ->assertOk()
        ->assertDontSeeHtml('data-test="verification-plan-stale"');
});

it('passes the calculator details to the card for a failing score', function (): void {
    $f = makeVerificationPageServer();

    $run = VerificationRun::factory()->create([
        'server_id' => $f['server']->id,
        'kind' => VerificationRunKind::RESTORE_TEST,
        'status' => VerificationRunStatus::PASSED,
        'rto_seconds' => 272,
        'started_at' => now()->subMinutes(10),
        'completed_at' => now()->subMinutes(5),
    ]);

    RecoveryScore::factory()->create([
        'server_id' => $f['server']->id,
        'verification_run_id' => $run->id,
        'backup_completed_score' => 0,
        'total' => 70,
    ]);

    $this->actingAs($f['user'])
        ->get(route('servers.verification', $f['server']))
        ->assertOk()
        ->assertSee('No completed backup yet.')
        ->assertSee('Details');
});

it('opens a score detail when toggled through the page', function (): void {
    $f = makeVerificationPageServer();

    $run = VerificationRun::factory()->create([
        'server_id' => $f['server']->id,
        'kind' => VerificationRunKind::RESTORE_TEST,
        'status' => VerificationRunStatus::PASSED,
        'rto_seconds' => 272,
        'started_at' => now()->subMinutes(10),
        'completed_at' => now()->subMinutes(5),
    ]);

    RecoveryScore::factory()->create([
        'server_id' => $f['server']->id,
        'verification_run_id' => $run->id,
        'backup_completed_score' => 0,
        'total' => 70,
    ]);

    $this->actingAs($f['user']);
    $component = Livewire::test('pages::servers.verification', ['server' => $f['server']])
        ->call('toggleScoreDetail', 'backup_completed_score');

    $component->assertSet('openScoreDetails', ['backup_completed_score']);
    expect($component->html())->toContain(' open ');
});

it('closes a score detail when toggled again', function (): void {
    $f = makeVerificationPageServer();

    $run = VerificationRun::factory()->create([
        'server_id' => $f['server']->id,
        'kind' => VerificationRunKind::RESTORE_TEST,
        'status' => VerificationRunStatus::PASSED,
        'rto_seconds' => 272,
        'started_at' => now()->subMinutes(10),
        'completed_at' => now()->subMinutes(5),
    ]);

    RecoveryScore::factory()->create([
        'server_id' => $f['server']->id,
        'verification_run_id' => $run->id,
        'backup_completed_score' => 0,
        'total' => 70,
    ]);

    $this->actingAs($f['user']);
    $component = Livewire::test('pages::servers.verification', ['server' => $f['server']])
        ->call('toggleScoreDetail', 'backup_completed_score')
        ->call('toggleScoreDetail', 'backup_completed_score');

    $component->assertSet('openScoreDetails', []);
    expect($component->html())->not->toContain(' open ');
});

it('keeps a score detail open after calling clearPendingIfStale', function (): void {
    $f = makeVerificationPageServer();

    $run = VerificationRun::factory()->create([
        'server_id' => $f['server']->id,
        'kind' => VerificationRunKind::RESTORE_TEST,
        'status' => VerificationRunStatus::PASSED,
        'rto_seconds' => 272,
        'started_at' => now()->subMinutes(10),
        'completed_at' => now()->subMinutes(5),
    ]);

    RecoveryScore::factory()->create([
        'server_id' => $f['server']->id,
        'verification_run_id' => $run->id,
        'backup_completed_score' => 0,
        'total' => 70,
    ]);

    $this->actingAs($f['user']);
    $component = Livewire::test('pages::servers.verification', ['server' => $f['server']])
        ->call('toggleScoreDetail', 'backup_completed_score')
        ->call('clearPendingIfStale');

    $component->assertSet('openScoreDetails', ['backup_completed_score']);
    expect($component->html())->toContain(' open ');
});
