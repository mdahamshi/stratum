<?php

use App\Enums\BackupStatus;
use App\Models\Application;
use App\Models\Backup;
use App\Models\BackupDestination;
use App\Models\Server;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;

uses(RefreshDatabase::class);

/**
 * The Run History table's expandable details row on pages::backups.destinations.
 *
 * The row's visibility is a client-side `wire:show` expression, so the only way
 * to cover it is to assert on the markup the page actually emits — a PHP-side
 * assertion on expandedBackupId can never see the directive.
 */
it('emits a client-side wire:show expression for the expandable details row', function (): void {
    $user = User::factory()->create();
    $this->actingAs($user);

    $destination = BackupDestination::factory()->create(['user_id' => $user->id]);

    $backup = Backup::factory()->create([
        'repository_id' => backup_repository_for(Server::factory()->create(['user_id' => $user->id]), $destination)->id,
        'status' => BackupStatus::COMPLETED,
    ]);

    Livewire::test('pages::backups.destinations')
        ->call('setActiveTab', 'history')
        // The reactive property has to be read off $wire: Livewire 4 evaluates
        // wire:show's expression in the Alpine scope, where a bare
        // $expandedBackupId is undefined and the row never reveals itself.
        ->assertSeeHtml('wire:show="$wire.expandedBackupId === '.$backup->id.'"')
        ->assertDontSeeHtml('wire:show="$expandedBackupId');
});

it('renders an explicit details button that cannot double-toggle the row', function (): void {
    $user = User::factory()->create();
    $this->actingAs($user);

    $destination = BackupDestination::factory()->create(['user_id' => $user->id]);

    $backup = Backup::factory()->create([
        'repository_id' => backup_repository_for(Server::factory()->create(['user_id' => $user->id]), $destination)->id,
        'status' => BackupStatus::COMPLETED,
    ]);

    Livewire::test('pages::backups.destinations')
        ->call('setActiveTab', 'history')
        ->assertSeeHtml('data-test="toggle-details-'.$backup->id.'"')
        // `.stop` is the whole guard: the row-level wire:click is still there,
        // so without it one button click would fire toggleDetails twice (open
        // then immediately close) instead of toggling exactly once.
        ->assertSeeHtml('wire:click.stop="toggleDetails('.$backup->id.')"')
        ->assertSeeHtml('wire:click="toggleDetails('.$backup->id.')"');
});

it('reuses the existing toggleDetails action to expand a row', function (): void {
    $user = User::factory()->create();
    $this->actingAs($user);

    $destination = BackupDestination::factory()->create(['user_id' => $user->id]);

    $backup = Backup::factory()->create([
        'repository_id' => backup_repository_for(Server::factory()->create(['user_id' => $user->id]), $destination)->id,
        'status' => BackupStatus::COMPLETED,
    ]);

    Livewire::test('pages::backups.destinations')
        ->call('setActiveTab', 'history')
        ->assertSet('expandedBackupId', null)
        ->call('toggleDetails', $backup->id)
        ->assertSet('expandedBackupId', $backup->id)
        ->call('toggleDetails', $backup->id)
        ->assertSet('expandedBackupId', null);
});

it('tells the user nothing was recorded when a queued run has no manifest details', function (): void {
    $user = User::factory()->create();
    $this->actingAs($user);

    $destination = BackupDestination::factory()->create(['user_id' => $user->id]);

    // The row the dispatch site writes: QUEUED, no worker has run yet, so the
    // manifest carries neither a 'snapshot' block nor 'db_dumps'.
    Backup::factory()->create([
        'repository_id' => backup_repository_for(Server::factory()->create(['user_id' => $user->id]), $destination)->id,
        'status' => BackupStatus::QUEUED,
        'started_at' => null,
        'completed_at' => null,
        'manifest' => ['included' => 2, 'excluded' => 1],
    ]);

    Livewire::test('pages::backups.destinations')
        ->call('setActiveTab', 'history')
        ->assertSee('No details recorded for this run');
});

it('renders the empty state only when there is genuinely nothing to show', function (): void {
    $user = User::factory()->create();
    $this->actingAs($user);

    $destination = BackupDestination::factory()->create(['user_id' => $user->id]);

    // A real run: the snapshot block is present, so the placeholder must not appear.
    Backup::factory()->create([
        'repository_id' => backup_repository_for(Server::factory()->create(['user_id' => $user->id]), $destination)->id,
        'status' => BackupStatus::COMPLETED,
        'manifest' => [
            'snapshot' => [
                'snapshot_id' => 'abc123def456',
                'files_new' => 12,
                'bytes_added' => 2048,
                'total_files' => 40,
                'total_bytes' => 40960,
            ],
        ],
    ]);

    // No 'snapshot' key, but db_dumps did record something — still not empty.
    Backup::factory()->create([
        'repository_id' => backup_repository_for(Server::factory()->create(['user_id' => $user->id]), $destination)->id,
        'status' => BackupStatus::COMPLETED,
        'manifest' => [
            'db_dumps' => [
                ['container' => 'app-db', 'engine' => 'pg_dump', 'status' => 'ok'],
            ],
        ],
    ]);

    Livewire::test('pages::backups.destinations')
        ->call('setActiveTab', 'history')
        ->assertDontSee('No details recorded for this run')
        ->assertSee('abc123def456')
        ->assertSee('Database Dumps');
});

it('shows the failure section for a FAILED run whose error tail was persisted but has no snapshot block', function (): void {
    $user = User::factory()->create();
    $this->actingAs($user);

    $destination = BackupDestination::factory()->create(['user_id' => $user->id]);

    // The regression: restic emits no snapshot summary when the run fails
    // mid-upload (e.g. a provider storage cap rejecting the PutObject), but
    // RunBackupPlanJob still persists the stderr tail under manifest['error'].
    // The details row used to gate the error behind the snapshot block, so the
    // FAILED row expanded to "No details recorded for this run".
    Backup::factory()->create([
        'repository_id' => backup_repository_for(Server::factory()->create(['user_id' => $user->id]), $destination)->id,
        'status' => BackupStatus::FAILED,
        'manifest' => [
            'error' => 'unable to create lock in backend: client.PutObject: Cannot upload files, storage cap exceeded.',
        ],
    ]);

    Livewire::test('pages::backups.destinations')
        ->call('setActiveTab', 'history')
        ->assertDontSee('No details recorded for this run')
        ->assertSee('storage cap exceeded');
});

it('tells the user no error output was captured when a FAILED run has an empty error tail', function (): void {
    $user = User::factory()->create();
    $this->actingAs($user);

    $destination = BackupDestination::factory()->create(['user_id' => $user->id]);

    Backup::factory()->create([
        'repository_id' => backup_repository_for(Server::factory()->create(['user_id' => $user->id]), $destination)->id,
        'status' => BackupStatus::FAILED,
        'manifest' => ['error' => '   '],
    ]);

    Livewire::test('pages::backups.destinations')
        ->call('setActiveTab', 'history')
        ->assertDontSee('No details recorded for this run')
        ->assertSee('Run failed — no error output was captured.');
});

it('keeps the failure section visible for a FAILED run that also has no manifest at all', function (): void {
    $user = User::factory()->create();
    $this->actingAs($user);

    $destination = BackupDestination::factory()->create(['user_id' => $user->id]);

    Backup::factory()->create([
        'repository_id' => backup_repository_for(Server::factory()->create(['user_id' => $user->id]), $destination)->id,
        'status' => BackupStatus::FAILED,
        'manifest' => null,
    ]);

    Livewire::test('pages::backups.destinations')
        ->call('setActiveTab', 'history')
        ->assertSee('Run failed — no error output was captured.');
});

it('truncates snapshot_id to 12 chars with copy affordance in manifest summary', function (): void {
    $user = User::factory()->create();
    $this->actingAs($user);

    $destination = BackupDestination::factory()->create(['user_id' => $user->id]);

    $fullId = 'abcdef1234567890abcdef1234567890abcdef1234567890abcdef1234567890';

    Backup::factory()->create([
        'repository_id' => backup_repository_for(Server::factory()->create(['user_id' => $user->id]), $destination)->id,
        'status' => BackupStatus::COMPLETED,
        'manifest' => [
            'snapshot' => [
                'snapshot_id' => $fullId,
                'files_new' => 5,
                'bytes_added' => 1024,
                'total_files' => 20,
                'total_bytes' => 20480,
            ],
        ],
    ]);

    $shortId = substr($fullId, 0, 12).'...';

    Livewire::test('pages::backups.destinations')
        ->call('setActiveTab', 'history')
        ->assertSee($shortId)
        ->assertDontSeeHtml('>'.$fullId.'<')
        ->assertSeeHtml('data-full-id="'.$fullId.'"')
        ->assertSeeHtml('title="Click to copy"')
        ->assertSeeHtml('x-data="{ copied: false }"')
        ->assertSeeHtml('data-test="copy-snapshot-id-');
});

it('renders the details container with dark-mode text color for readability', function (): void {
    $user = User::factory()->create();
    $this->actingAs($user);

    $destination = BackupDestination::factory()->create(['user_id' => $user->id]);

    $backup = Backup::factory()->create([
        'repository_id' => backup_repository_for(Server::factory()->create(['user_id' => $user->id]), $destination)->id,
        'status' => BackupStatus::COMPLETED,
        'manifest' => [
            'snapshot' => [
                'snapshot_id' => 'abc123def456',
                'files_new' => 12,
                'bytes_added' => 2048,
                'total_files' => 40,
                'total_bytes' => 40960,
            ],
        ],
    ]);

    Livewire::test('pages::backups.destinations')
        ->call('setActiveTab', 'history')
        ->assertSeeHtml('class="space-y-4 dark:text-zinc-300"');
});

it('renders the history tab with the expanded marker for a deep-linked backup run', function (): void {
    $user = User::factory()->create();
    $this->actingAs($user);

    $destination = BackupDestination::factory()->create(['user_id' => $user->id]);

    $backup = Backup::factory()->create([
        'repository_id' => backup_repository_for(Server::factory()->create(['user_id' => $user->id]), $destination)->id,
        'status' => BackupStatus::COMPLETED,
    ]);

    $this->get(route('backups.destinations', ['tab' => 'history', 'backup' => $backup->id]))
        ->assertOk()
        ->assertDontSee('Add Destination')
        ->assertSeeHtml('data-test="backup-expanded-'.$backup->id.'"');
});

it('makes a page-2 backup visible when deep-linking', function (): void {
    $user = User::factory()->create();
    $this->actingAs($user);

    $destination = BackupDestination::factory()->create(['user_id' => $user->id]);

    // 16 runs: the first created (lowest id) lands on page 2 under
    // `started_at desc nulls last, id desc` with historyPerPage = 15.
    $target = null;
    for ($i = 0; $i < 16; $i++) {
        $backup = Backup::factory()->create([
            'repository_id' => backup_repository_for(Server::factory()->create(['user_id' => $user->id]), $destination)->id,
            'status' => BackupStatus::COMPLETED,
            'started_at' => now()->subHour(),
        ]);
        if ($i === 0) {
            $target = $backup;
        }
    }

    $this->get(route('backups.destinations', ['tab' => 'history', 'backup' => $target->id]))
        ->assertOk()
        ->assertSeeHtml('data-test="backup-expanded-'.$target->id.'"');
});

it('leaves the default destinations tab for a foreign or unknown backup id', function (): void {
    $user = User::factory()->create();
    $this->actingAs($user);

    $otherUser = User::factory()->create();
    $foreignServer = Server::factory()->create(['user_id' => $otherUser->id]);
    $foreignDestination = BackupDestination::factory()->create(['user_id' => $otherUser->id]);
    $foreignBackup = Backup::factory()->create([
        'server_id' => $foreignServer->id,
        'repository_id' => backup_repository_for($foreignServer, $foreignDestination)->id,
        'status' => BackupStatus::COMPLETED,
    ]);

    foreach ([$foreignBackup->id, 999999] as $id) {
        $this->get(route('backups.destinations', ['tab' => 'history', 'backup' => $id]))
            ->assertOk()
            ->assertSee('Add Destination')
            ->assertDontSeeHtml('data-test="backup-expanded-'.$id.'"');
    }
});

it('renders the expanded row nested tables as horizontally scrollable', function (): void {
    $user = User::factory()->create();
    $this->actingAs($user);

    $destination = BackupDestination::factory()->create(['user_id' => $user->id]);

    Backup::factory()->create([
        'repository_id' => backup_repository_for(Server::factory()->create(['user_id' => $user->id]), $destination)->id,
        'status' => BackupStatus::COMPLETED,
        'manifest' => [
            'db_dumps' => [
                ['container' => 'app-db', 'engine' => 'pg_dump', 'status' => 'ok'],
            ],
            'compose_files' => [
                ['project' => 'app', 'files' => 'docker-compose.yml', 'status' => 'ok'],
            ],
        ],
    ]);

    $html = Livewire::test('pages::backups.destinations')
        ->call('setActiveTab', 'history')
        ->html();

    assertScrollRegion($html, 'Database dumps', 'min-w-[40rem]');
    assertScrollRegion($html, 'Compose files', 'min-w-[40rem]');

    expect(substr_count($html, 'overflow-x-auto'))->toBeGreaterThanOrEqual(2)
        ->and(substr_count($html, 'min-w-[40rem]'))->toBe(2);
});

it('renders application name for db dumps', function (): void {
    $user = User::factory()->create();
    $this->actingAs($user);

    $destination = BackupDestination::factory()->create(['user_id' => $user->id]);
    $server = Server::factory()->create(['user_id' => $user->id]);

    Application::factory()->create([
        'server_id' => $server->id,
        'container_name' => 'termix-postgres',
        'name' => 'termix-sunshine-postgres',
    ]);

    $backup = Backup::factory()->create([
        'server_id' => $server->id,
        'repository_id' => backup_repository_for($server, $destination)->id,
        'status' => BackupStatus::COMPLETED,
        'manifest' => [
            'db_dumps' => [
                ['container' => 'termix-postgres', 'engine' => 'postgres', 'status' => 'ok', 'reason' => 'done'],
            ],
        ],
    ]);

    Livewire::test('pages::backups.destinations')
        ->call('setActiveTab', 'history')
        ->assertSee('termix-sunshine-postgres')
        ->assertDontSee('termix-postgres');
});

it('renders compose stack label', function (): void {
    $user = User::factory()->create();
    $this->actingAs($user);

    $destination = BackupDestination::factory()->create(['user_id' => $user->id]);
    $server = Server::factory()->create(['user_id' => $user->id]);

    Application::factory()->create([
        'server_id' => $server->id,
        'name' => 'old',
        'container_name' => 'termix-app-1',
        'slug' => 'termix',
        'image' => 'termix:latest',
        'compose_project' => 'z9q8w7e6',
        'compose_working_dir' => '/srv/termix',
        'metadata' => ['labels' => ['com.docker.compose.service' => 'app']],
    ]);
    Application::factory()->create([
        'server_id' => $server->id,
        'name' => 'old',
        'container_name' => 'termix-postgres-1',
        'slug' => 'postgres',
        'image' => 'postgres:16',
        'compose_project' => 'z9q8w7e6',
        'compose_working_dir' => '/srv/termix',
        'metadata' => ['labels' => ['com.docker.compose.service' => 'postgres']],
    ]);

    config(['application_naming.words' => ['sunshine']]);

    $backup = Backup::factory()->create([
        'server_id' => $server->id,
        'repository_id' => backup_repository_for($server, $destination)->id,
        'status' => BackupStatus::COMPLETED,
        'manifest' => [
            'compose_files' => [
                ['project' => 'z9q8w7e6', 'working_dir' => '/srv/termix', 'files' => ['docker-compose.yml'], 'status' => 'ok', 'reason' => 'done'],
            ],
        ],
    ]);

    Livewire::test('pages::backups.destinations')
        ->call('setActiveTab', 'history')
        ->assertSee('termix-sunshine')
        ->assertDontSee('z9q8w7e6');
});

it('renders unknown labels when no matching applications', function (): void {
    $user = User::factory()->create();
    $this->actingAs($user);

    $destination = BackupDestination::factory()->create(['user_id' => $user->id]);
    $server = Server::factory()->create(['user_id' => $user->id]);

    $backup = Backup::factory()->create([
        'server_id' => $server->id,
        'repository_id' => backup_repository_for($server, $destination)->id,
        'status' => BackupStatus::COMPLETED,
        'manifest' => [
            'db_dumps' => [
                ['container' => 'termix-postgres', 'engine' => 'postgres', 'status' => 'ok', 'reason' => 'done'],
            ],
            'compose_files' => [
                ['project' => 'termix', 'working_dir' => '/srv/termix', 'files' => ['docker-compose.yml'], 'status' => 'ok', 'reason' => 'done'],
            ],
        ],
    ]);

    Livewire::test('pages::backups.destinations')
        ->call('setActiveTab', 'history')
        ->assertSee('unknown-application')
        ->assertSee('unknown-compose-project');
});

it('resolves db dump application label from container_name manifest key', function (): void {
    $user = User::factory()->create();
    $this->actingAs($user);

    $destination = BackupDestination::factory()->create(['user_id' => $user->id]);
    $server = Server::factory()->create(['user_id' => $user->id]);

    Application::factory()->create([
        'server_id' => $server->id,
        'container_name' => 'termix-postgres-1',
        'name' => 'termix-sunshine-postgres',
    ]);

    $backup = Backup::factory()->create([
        'server_id' => $server->id,
        'repository_id' => backup_repository_for($server, $destination)->id,
        'status' => BackupStatus::COMPLETED,
        'manifest' => [
            'db_dumps' => [
                ['container_name' => 'termix-postgres-1', 'slug' => 'postgres', 'engine' => 'postgres', 'status' => 'ok', 'reason' => 'done'],
            ],
        ],
    ]);

    Livewire::test('pages::backups.destinations')
        ->call('setActiveTab', 'history')
        ->assertSee('termix-sunshine-postgres')
        ->assertDontSee('termix-postgres-1');
});

it('renders completed backup row actions with row-action and row-action-danger classes', function (): void {
    $user = User::factory()->create();
    $this->actingAs($user);

    $destination = BackupDestination::factory()->create(['user_id' => $user->id]);

    $backup = Backup::factory()->create([
        'repository_id' => backup_repository_for(Server::factory()->create(['user_id' => $user->id]), $destination)->id,
        'status' => BackupStatus::COMPLETED,
    ]);

    $component = Livewire::test('pages::backups.destinations')
        ->call('setActiveTab', 'history');
    $html = $component->html();

    assertElementHasClass($html, 'toggle-details-'.$backup->id, 'row-action');
    assertElementHasClass($html, 'delete-run-'.$backup->id, 'row-action-danger');
});

it('wraps a long failure error and exposes a copy button carrying the full error', function (): void {
    $user = User::factory()->create();
    $this->actingAs($user);

    $destination = BackupDestination::factory()->create(['user_id' => $user->id]);

    $error = 'unable to create lock in backend: '.str_repeat('storage cap exceeded ', 20);

    Backup::factory()->create([
        'repository_id' => backup_repository_for(Server::factory()->create(['user_id' => $user->id]), $destination)->id,
        'status' => BackupStatus::FAILED,
        'manifest' => ['error' => $error],
    ]);

    $html = Livewire::test('pages::backups.destinations')
        ->call('setActiveTab', 'history')
        ->html();

    assertElementHasClass($html, 'failure-note-text', 'whitespace-pre-wrap');
    assertElementHasClass($html, 'failure-note-text', 'text-red-600');
    assertElementLacksClass($html, 'failure-note-text', 'overflow-auto');
    expect($html)->toContain('data-test="copy-failure-note"');

    preg_match('/^.*data-test="copy-failure-note".*$/m', $html, $matches);
    expect($matches[0] ?? '')->toContain($error);
});

it('renders the placeholder and no copy button for a failed run without an error', function (): void {
    $user = User::factory()->create();
    $this->actingAs($user);

    $destination = BackupDestination::factory()->create(['user_id' => $user->id]);

    Backup::factory()->create([
        'repository_id' => backup_repository_for(Server::factory()->create(['user_id' => $user->id]), $destination)->id,
        'status' => BackupStatus::FAILED,
        'manifest' => ['error' => '   '],
    ]);

    $html = Livewire::test('pages::backups.destinations')
        ->call('setActiveTab', 'history')
        ->html();

    expect($html)->toContain('Run failed — no error output was captured.')
        ->and($html)->not->toContain('data-test="copy-failure-note"');
});

it('keeps the expanded backup-details row as the immediate next tr sibling of its backup row', function (): void {
    $user = User::factory()->create();
    $this->actingAs($user);

    $destination = BackupDestination::factory()->create(['user_id' => $user->id]);

    $olderBackup = Backup::factory()->create([
        'repository_id' => backup_repository_for(Server::factory()->create(['user_id' => $user->id]), $destination)->id,
        'status' => BackupStatus::COMPLETED,
        'started_at' => now()->subHour(),
        'created_at' => now()->subHour(),
    ]);

    $latestBackup = Backup::factory()->create([
        'repository_id' => backup_repository_for(Server::factory()->create(['user_id' => $user->id]), $destination)->id,
        'status' => BackupStatus::COMPLETED,
        'started_at' => now(),
        'created_at' => now(),
    ]);

    $component = Livewire::test('pages::backups.destinations')
        ->call('setActiveTab', 'history')
        ->call('toggleDetails', $latestBackup->id);

    $html = $component->html();

    $dom = new DOMDocument;
    libxml_use_internal_errors(true);
    $dom->loadHTML('<?xml encoding="utf-8" ?>'.$html);
    libxml_clear_errors();
    $xpath = new DOMXPath($dom);

    $backupRow = null;
    foreach ($xpath->query('//tr') as $candidate) {
        if ($candidate->getAttribute('wire:key') === 'table-'.$latestBackup->id) {
            $backupRow = $candidate;
            break;
        }
    }
    expect($backupRow)->not->toBeNull();

    // The backup row and its details row share the same keyed tbody (flux:table.rows).
    $backupTbody = $backupRow->parentNode;
    while ($backupTbody && $backupTbody->nodeType !== XML_ELEMENT_NODE) {
        $backupTbody = $backupTbody->parentNode;
    }
    expect($backupTbody)->not->toBeNull();
    expect($backupTbody->nodeName)->toBe('tbody');
    expect($backupTbody->getAttribute('wire:key'))->toBe('backup-'.$latestBackup->id);

    $detailsRow = $backupRow->nextSibling;
    while ($detailsRow && $detailsRow->nodeType !== XML_ELEMENT_NODE) {
        $detailsRow = $detailsRow->nextSibling;
    }

    expect($detailsRow)->not->toBeNull();
    expect($detailsRow->nodeName)->toBe('tr');
    expect($detailsRow->getAttribute('wire:key'))->toBe('backup-expanded-'.$latestBackup->id);
    expect($detailsRow->parentNode)->toBe($backupTbody);

    // The first/latest group is not the last group: a following keyed tbody exists.
    $followingTbody = $backupTbody->nextSibling;
    while ($followingTbody && $followingTbody->nodeType !== XML_ELEMENT_NODE) {
        $followingTbody = $followingTbody->nextSibling;
    }
    expect($followingTbody)->not->toBeNull();
    expect($followingTbody->nodeName)->toBe('tbody');
    expect($followingTbody->getAttribute('wire:key'))->not->toBe('');
});
