<?php

use App\Enums\AuditAction;
use App\Enums\AuditResult;
use App\Models\AuditLog;
use App\Models\BackupDestination;
use App\Models\BackupRepository;
use App\Models\Server;
use App\Models\User;
use Carbon\Carbon;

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
    expect($entry['driver'])->toBe($this->repository->driver);
    expect($entry['endpoint'])->toBe($this->repository->endpoint);
    expect($entry['bucket'])->toBe($this->repository->bucket);
    expect($entry['region'])->toBe($this->repository->region);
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
    expect($paths)->toEqualCanonicalizing(['/data/repo/path', '/data/second/path']);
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

test('the kit keeps the repository pinned location after the account location changes', function (): void {
    // Repository was created at location A (copied from destination at creation time)
    $locationA = [
        'driver' => $this->repository->driver,
        'endpoint' => $this->repository->endpoint,
        'bucket' => $this->repository->bucket,
        'region' => $this->repository->region,
    ];

    // Update the destination to location B
    $this->destination->update([
        'endpoint' => 'https://s3.new-location.example.com',
        'bucket' => 'new-bucket',
        'region' => 'us-west-2',
    ]);

    // Refresh the repository to ensure it still has the original pinned values
    $this->repository->refresh();

    // The repository should still have location A values (pinned at creation)
    expect($this->repository->driver)->toBe($locationA['driver']);
    expect($this->repository->endpoint)->toBe($locationA['endpoint']);
    expect($this->repository->bucket)->toBe($locationA['bucket']);
    expect($this->repository->region)->toBe($locationA['region']);

    // And the destination should now have location B values
    $this->destination->refresh();
    expect($this->destination->endpoint)->toBe('https://s3.new-location.example.com');
    expect($this->destination->bucket)->toBe('new-bucket');
    expect($this->destination->region)->toBe('us-west-2');

    // The two locations should differ
    expect($this->repository->endpoint)->not->toBe($this->destination->endpoint);
    expect($this->repository->bucket)->not->toBe($this->destination->bucket);
    expect($this->repository->region)->not->toBe($this->destination->region);

    // GET the recovery kit for the destination
    $response = $this->actingAs($this->user)->get(route('recovery-kit.destination', $this->destination));

    $response->assertOk();

    $kit = json_decode($response->streamedContent(), true);

    // Assert the kit entry reports location A (the pinned repository values), not location B
    $entry = $kit['repositories'][0];

    expect($entry['driver'])->toBe($locationA['driver']);
    expect($entry['endpoint'])->toBe($locationA['endpoint']);
    expect($entry['bucket'])->toBe($locationA['bucket']);
    expect($entry['region'])->toBe($locationA['region']);

    // And they should differ from the current destination values
    expect($entry['endpoint'])->not->toBe($this->destination->endpoint);
    expect($entry['bucket'])->not->toBe($this->destination->bucket);
    expect($entry['region'])->not->toBe($this->destination->region);

    // But access_key and secret_key should still come from the destination (account)
    expect($entry['access_key'])->toBe($this->destination->access_key);
    expect($entry['secret_key'])->toBe($this->destination->secret_key);
});

test('the download filename uses the user local date', function (): void {
    Carbon::setTestNow(Carbon::parse('2026-01-15 22:30:00', 'UTC'));

    $this->user->update(['timezone' => 'Asia/Jerusalem']);

    $response = $this->actingAs($this->user)->get(route('recovery-kit.server', $this->server));

    $response->assertOk();
    expect($response->headers->get('Content-Disposition'))->toContain('2026-01-16');
});
