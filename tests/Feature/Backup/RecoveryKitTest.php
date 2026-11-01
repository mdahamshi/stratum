<?php

use App\Enums\AuditAction;
use App\Enums\AuditResult;
use App\Models\AuditLog;
use App\Models\BackupDestination;
use App\Models\BackupRepository;
use App\Models\Server;
use App\Models\User;

beforeEach(function (): void {
    $this->user = User::factory()->create();
    $this->otherUser = User::factory()->create();
    $this->server = Server::factory()->create(['user_id' => $this->user->id, 'name' => 'Web Host']);
    $this->destination = BackupDestination::factory()->create([
        'user_id' => $this->user->id,
        'name' => 'Primary Destination',
        'access_key' => 'access-key-value',
        'secret_key' => 'secret-key-value',
    ]);
    $this->repository = BackupRepository::factory()->create([
        'server_id' => $this->server->id,
        'backup_destination_id' => $this->destination->id,
        'path' => '/data/repo/path',
        'repository_password' => 'repo-password-value',
        'keep_daily' => 7,
        'keep_weekly' => 4,
        'keep_monthly' => 12,
    ]);
});

test('the server kit includes every repository\'s path, password, and account credentials', function (): void {
    $response = $this->actingAs($this->user)->get(route('recovery-kit.server', $this->server));

    $response->assertOk();

    $kit = json_decode($response->streamedContent(), true);

    expect($kit['scope'])->toBe(['type' => 'server', 'id' => $this->server->id, 'name' => $this->server->name]);
    expect($kit['repositories'])->toHaveCount(1);

    $entry = $kit['repositories'][0];

    expect($entry['path'])->toBe('/data/repo/path');
    expect($entry['repository_password'])->toBe('repo-password-value');
    expect($entry['access_key'])->toBe('access-key-value');
    expect($entry['secret_key'])->toBe('secret-key-value');
    expect($entry['name'])->toBe('Primary Destination');
    expect($entry['driver'])->toBe($this->destination->driver);
    expect($entry['endpoint'])->toBe($this->destination->endpoint);
    expect($entry['bucket'])->toBe($this->destination->bucket);
    expect($entry['region'])->toBe($this->destination->region);
    expect($entry['keep_daily'])->toBe(7);
    expect($entry['keep_weekly'])->toBe(4);
    expect($entry['keep_monthly'])->toBe(12);
    expect($entry['server_id'])->toBe($this->server->id);
    expect($entry['server_name'])->toBe($this->server->name);
});

test('the destination kit includes every repository for the account', function (): void {
    $otherServer = Server::factory()->create(['user_id' => $this->user->id, 'name' => 'Other Server']);
    $secondRepository = BackupRepository::factory()->create([
        'server_id' => $otherServer->id,
        'backup_destination_id' => $this->destination->id,
        'path' => '/data/second/path',
        'repository_password' => 'second-password',
    ]);

    $response = $this->actingAs($this->user)->get(route('recovery-kit.destination', $this->destination));

    $response->assertOk();

    $kit = json_decode($response->streamedContent(), true);

    expect($kit['scope'])->toBe(['type' => 'destination', 'id' => $this->destination->id, 'name' => $this->destination->name]);
    expect($kit['repositories'])->toHaveCount(2);

    $paths = collect($kit['repositories'])->pluck('path')->all();
    expect($paths)->toContain('/data/repo/path', '/data/second/path');
});

test('the kit response is not cacheable', function (): void {
    $response = $this->actingAs($this->user)->get(route('recovery-kit.server', $this->server));

    $response->assertOk();

    expect($response->headers->get('Cache-Control'))->toContain('no-store', 'no-cache', 'must-revalidate');
    expect($response->headers->get('Pragma'))->toBe('no-cache');
});

test('a non-owner is forbidden from downloading', function (): void {
    $this->actingAs($this->otherUser)
        ->get(route('recovery-kit.server', $this->server))
        ->assertForbidden();
});

test('a non-owner is forbidden from downloading the destination kit', function (): void {
    $this->actingAs($this->otherUser)
        ->get(route('recovery-kit.destination', $this->destination))
        ->assertForbidden();
});

test('the download records a recovery_kit.download audit event', function (): void {
    $this->actingAs($this->user)->get(route('recovery-kit.server', $this->server))->assertOk();

    $log = AuditLog::where('action', AuditAction::RECOVERY_KIT_DOWNLOAD)->first();

    expect($log)->not->toBeNull();
    expect($log->result)->toBe(AuditResult::SUCCESS);
    expect($log->resource_type)->toBe(Server::class);
    expect($log->resource_id)->toBe($this->server->id);
    expect($log->resource_label)->toBe($this->server->name);
    expect($log->context)->toBe(['repository_count' => 1]);
});

test('the response is a json attachment', function (): void {
    $response = $this->actingAs($this->user)->get(route('recovery-kit.server', $this->server));

    $response->assertOk();
    expect($response->headers->get('Content-Disposition'))->toContain('attachment');
    expect($response->headers->get('Content-Disposition'))->toContain('.json');
    expect($response->headers->get('Content-Type'))->toContain('application/json');
});
