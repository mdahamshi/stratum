<?php

use App\Enums\BackupDriver;
use App\Models\BackupDestination;
use App\Models\BackupRepository;
use App\Models\User;
use App\Services\Backup\ResticRepository;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

function pinnedRepository(BackupDestination $destination, string $path, ?string $password = 'password123'): BackupRepository
{
    $repository = new BackupRepository([
        'driver' => $destination->driver,
        'endpoint' => $destination->endpoint,
        'bucket' => $destination->bucket,
        'region' => $destination->region,
        'path' => $path,
        'repository_password' => $password,
    ]);
    $repository->setRelation('destination', $destination);

    return $repository;
}

uses(TestCase::class);
uses(RefreshDatabase::class);

/**
 * Unit tests for ResticRepository — driver → URL + env table-driven.
 *
 * Covers S3, B2, R2, Wasabi, MinIO, Hetzner per D3/D7 decisions.
 */
beforeEach(function (): void {
    $this->repository = new ResticRepository;
    // Create a user for the factory to reference (avoids Hash facade in make())
    $this->user = User::factory()->create();
});

// --- Repository URL tests ---

it('builds s3 URL for AWS S3 without path', function (): void {
    $destination = BackupDestination::factory()->make([
        'user_id' => $this->user->id,
        'driver' => BackupDriver::S3->value,
        'endpoint' => null,
        'path_prefix' => '',
        'bucket' => 'my-bucket',
    ]);
    $result = $this->repository->build(pinnedRepository($destination, $destination->path_prefix));
    expect($result['repository'])->toBe('s3:my-bucket');
});

it('builds s3 URL for AWS S3 with path', function (): void {
    $destination = BackupDestination::factory()->make([
        'user_id' => $this->user->id,
        'driver' => BackupDriver::S3->value,
        'endpoint' => null,
        'path_prefix' => 'my/prefix',
        'bucket' => 'my-bucket',
    ]);
    $result = $this->repository->build(pinnedRepository($destination, $destination->path_prefix));
    expect($result['repository'])->toBe('s3:my-bucket/my/prefix');
});

it('builds s3 URL for R2 without path', function (): void {
    $destination = BackupDestination::factory()->make([
        'user_id' => $this->user->id,
        'driver' => BackupDriver::R2->value,
        'endpoint' => 'https://accountid.r2.cloudflarestorage.com',
        'path_prefix' => '',
        'bucket' => 'my-bucket',
    ]);
    $result = $this->repository->build(pinnedRepository($destination, $destination->path_prefix));
    expect($result['repository'])->toBe('s3:https://accountid.r2.cloudflarestorage.com/my-bucket');
});

it('builds s3 URL for R2 with path', function (): void {
    $destination = BackupDestination::factory()->make([
        'user_id' => $this->user->id,
        'driver' => BackupDriver::R2->value,
        'endpoint' => 'https://accountid.r2.cloudflarestorage.com',
        'path_prefix' => 'backups/server1',
        'bucket' => 'my-bucket',
    ]);
    $result = $this->repository->build(pinnedRepository($destination, $destination->path_prefix));
    expect($result['repository'])->toBe('s3:https://accountid.r2.cloudflarestorage.com/my-bucket/backups/server1');
});

it('builds s3 URL for Wasabi', function (): void {
    $destination = BackupDestination::factory()->make([
        'user_id' => $this->user->id,
        'driver' => BackupDriver::WASABI->value,
        'endpoint' => 'https://s3.wasabisys.com',
        'path_prefix' => 'backups',
        'bucket' => 'my-bucket',
    ]);
    $result = $this->repository->build(pinnedRepository($destination, $destination->path_prefix));
    expect($result['repository'])->toBe('s3:https://s3.wasabisys.com/my-bucket/backups');
});

it('builds s3 URL for MinIO', function (): void {
    $destination = BackupDestination::factory()->make([
        'user_id' => $this->user->id,
        'driver' => BackupDriver::MINIO->value,
        'endpoint' => 'https://minio.example.com',
        'path_prefix' => '',
        'bucket' => 'my-bucket',
    ]);
    $result = $this->repository->build(pinnedRepository($destination, $destination->path_prefix));
    expect($result['repository'])->toBe('s3:https://minio.example.com/my-bucket');
});

it('builds s3 URL for Hetzner', function (): void {
    $destination = BackupDestination::factory()->make([
        'user_id' => $this->user->id,
        'driver' => BackupDriver::HETZNER->value,
        'endpoint' => 'https://fsn1.your-objectstorage.com',
        'path_prefix' => '',
        'bucket' => 'my-bucket',
    ]);
    $result = $this->repository->build(pinnedRepository($destination, $destination->path_prefix));
    expect($result['repository'])->toBe('s3:https://fsn1.your-objectstorage.com/my-bucket');
});

it('builds s3 URL for S3 with http endpoint (scheme preserved)', function (): void {
    $destination = BackupDestination::factory()->make([
        'user_id' => $this->user->id,
        'driver' => BackupDriver::S3->value,
        'endpoint' => 'http://mmd.l:9000',
        'path_prefix' => '',
        'bucket' => 'stratum',
    ]);
    $result = $this->repository->build(pinnedRepository($destination, $destination->path_prefix));
    expect($result['repository'])->toBe('s3:http://mmd.l:9000/stratum');
});

it('builds s3 URL for MinIO with http endpoint (scheme preserved)', function (): void {
    $destination = BackupDestination::factory()->make([
        'user_id' => $this->user->id,
        'driver' => BackupDriver::MINIO->value,
        'endpoint' => 'http://minio.example.com:9000',
        'path_prefix' => '',
        'bucket' => 'my-bucket',
    ]);
    $result = $this->repository->build(pinnedRepository($destination, $destination->path_prefix));
    expect($result['repository'])->toBe('s3:http://minio.example.com:9000/my-bucket');
});

it('builds s3 URL for https endpoint (scheme preserved)', function (): void {
    $destination = BackupDestination::factory()->make([
        'user_id' => $this->user->id,
        'driver' => BackupDriver::S3->value,
        'endpoint' => 'https://s3.example.com',
        'path_prefix' => '',
        'bucket' => 'b',
    ]);
    $result = $this->repository->build(pinnedRepository($destination, $destination->path_prefix));
    expect($result['repository'])->toBe('s3:https://s3.example.com/b');
});

it('builds s3 URL for schemeless endpoint (legacy form)', function (): void {
    $destination = BackupDestination::factory()->make([
        'user_id' => $this->user->id,
        'driver' => BackupDriver::S3->value,
        'endpoint' => 's3.example.com',
        'path_prefix' => '',
        'bucket' => 'b',
    ]);
    $result = $this->repository->build(pinnedRepository($destination, $destination->path_prefix));
    expect($result['repository'])->toBe('s3:s3.example.com/b');
});

it('builds b2 URL without path', function (): void {
    $destination = BackupDestination::factory()->make([
        'user_id' => $this->user->id,
        'driver' => BackupDriver::B2->value,
        'bucket' => 'my-b2-bucket',
        'path_prefix' => '',
    ]);
    $result = $this->repository->build(pinnedRepository($destination, $destination->path_prefix));
    expect($result['repository'])->toBe('b2:my-b2-bucket:');
});

it('builds b2 URL with path', function (): void {
    $destination = BackupDestination::factory()->make([
        'user_id' => $this->user->id,
        'driver' => BackupDriver::B2->value,
        'bucket' => 'my-b2-bucket',
        'path_prefix' => 'backups/server1',
    ]);
    $result = $this->repository->build(pinnedRepository($destination, $destination->path_prefix));
    expect($result['repository'])->toBe('b2:my-b2-bucket:backups/server1');
});

// --- Environment variable tests ---

it('builds S3 env vars with access key and secret', function (): void {
    $destination = BackupDestination::factory()->make([
        'user_id' => $this->user->id,
        'driver' => BackupDriver::S3->value,
        'repository_password' => 'password123',
    ]);
    $result = $this->repository->build(pinnedRepository($destination, $destination->path_prefix));
    expect($result['env'])->toHaveKey('AWS_ACCESS_KEY_ID')
        ->and($result['env'])->toHaveKey('AWS_SECRET_ACCESS_KEY')
        ->and($result['env'])->toHaveKey('RESTIC_PASSWORD', 'password123')
        ->and($result['env'])->toHaveKey('RESTIC_REPOSITORY');
});

it('builds R2 env vars with access key and secret', function (): void {
    $destination = BackupDestination::factory()->make([
        'user_id' => $this->user->id,
        'driver' => BackupDriver::R2->value,
    ]);
    $result = $this->repository->build(pinnedRepository($destination, $destination->path_prefix));
    expect($result['env'])->toHaveKey('AWS_ACCESS_KEY_ID')
        ->and($result['env'])->toHaveKey('AWS_SECRET_ACCESS_KEY');
});

it('builds Wasabi env vars with access key and secret', function (): void {
    $destination = BackupDestination::factory()->make([
        'user_id' => $this->user->id,
        'driver' => BackupDriver::WASABI->value,
    ]);
    $result = $this->repository->build(pinnedRepository($destination, $destination->path_prefix));
    expect($result['env'])->toHaveKey('AWS_ACCESS_KEY_ID')
        ->and($result['env'])->toHaveKey('AWS_SECRET_ACCESS_KEY');
});

it('builds MinIO env vars with access key and secret', function (): void {
    $destination = BackupDestination::factory()->make([
        'user_id' => $this->user->id,
        'driver' => BackupDriver::MINIO->value,
    ]);
    $result = $this->repository->build(pinnedRepository($destination, $destination->path_prefix));
    expect($result['env'])->toHaveKey('AWS_ACCESS_KEY_ID')
        ->and($result['env'])->toHaveKey('AWS_SECRET_ACCESS_KEY');
});

it('builds Hetzner env vars with access key and secret', function (): void {
    $destination = BackupDestination::factory()->make([
        'user_id' => $this->user->id,
        'driver' => BackupDriver::HETZNER->value,
    ]);
    $result = $this->repository->build(pinnedRepository($destination, $destination->path_prefix));
    expect($result['env'])->toHaveKey('AWS_ACCESS_KEY_ID')
        ->and($result['env'])->toHaveKey('AWS_SECRET_ACCESS_KEY');
});

it('builds B2 env vars with account ID and key', function (): void {
    $destination = BackupDestination::factory()->make([
        'user_id' => $this->user->id,
        'driver' => BackupDriver::B2->value,
    ]);
    $result = $this->repository->build(pinnedRepository($destination, $destination->path_prefix));
    expect($result['env'])->toHaveKey('B2_ACCOUNT_ID')
        ->and($result['env'])->toHaveKey('B2_ACCOUNT_KEY');
});

it('throws on unknown driver', function (): void {
    $destination = BackupDestination::factory()->make([
        'user_id' => $this->user->id,
        'driver' => 'unknown',
    ]);

    $this->repository->build(pinnedRepository($destination, $destination->path_prefix));
})->throws(InvalidArgumentException::class, 'Unknown backup driver: unknown');

it('excludes RESTIC_PASSWORD when not set', function (): void {
    $destination = BackupDestination::factory()->make([
        'user_id' => $this->user->id,
        'driver' => BackupDriver::S3->value,
    ]);
    $result = $this->repository->build(pinnedRepository($destination, $destination->path_prefix, null));
    expect($result['env'])->not->toHaveKey('RESTIC_PASSWORD');
});

// --- AWS_DEFAULT_REGION env tests (task-374) ---

it('S3 with region eu-central-1 includes AWS_DEFAULT_REGION=eu-central-1', function (): void {
    $destination = BackupDestination::factory()->make([
        'user_id' => $this->user->id,
        'driver' => BackupDriver::S3->value,
        'region' => 'eu-central-1',
    ]);
    $result = $this->repository->build(pinnedRepository($destination, $destination->path_prefix));
    expect($result['env'])->toHaveKey('AWS_DEFAULT_REGION', 'eu-central-1');
});

it('S3 with blank region includes AWS_DEFAULT_REGION=us-east-1', function (): void {
    $destination = BackupDestination::factory()->make([
        'user_id' => $this->user->id,
        'driver' => BackupDriver::S3->value,
        'region' => '',
    ]);
    $result = $this->repository->build(pinnedRepository($destination, $destination->path_prefix));
    expect($result['env'])->toHaveKey('AWS_DEFAULT_REGION', 'us-east-1');
});

it('R2 with blank region includes AWS_DEFAULT_REGION=auto', function (): void {
    $destination = BackupDestination::factory()->make([
        'user_id' => $this->user->id,
        'driver' => BackupDriver::R2->value,
        'endpoint' => 'https://accountid.r2.cloudflarestorage.com',
        'region' => '',
    ]);
    $result = $this->repository->build(pinnedRepository($destination, $destination->path_prefix));
    expect($result['env'])->toHaveKey('AWS_DEFAULT_REGION', 'auto');
});

it('Wasabi with blank region omits AWS_DEFAULT_REGION', function (): void {
    $destination = BackupDestination::factory()->make([
        'user_id' => $this->user->id,
        'driver' => BackupDriver::WASABI->value,
        'endpoint' => 'https://s3.wasabisys.com',
        'region' => '',
    ]);
    $result = $this->repository->build(pinnedRepository($destination, $destination->path_prefix));
    expect($result['env'])->not->toHaveKey('AWS_DEFAULT_REGION');
});

it('Wasabi with region eu-central-1 includes AWS_DEFAULT_REGION', function (): void {
    $destination = BackupDestination::factory()->make([
        'user_id' => $this->user->id,
        'driver' => BackupDriver::WASABI->value,
        'endpoint' => 'https://s3.wasabisys.com',
        'region' => 'eu-central-1',
    ]);
    $result = $this->repository->build(pinnedRepository($destination, $destination->path_prefix));
    expect($result['env'])->toHaveKey('AWS_DEFAULT_REGION', 'eu-central-1');
});

it('B2 omits AWS_DEFAULT_REGION', function (): void {
    $destination = BackupDestination::factory()->make([
        'user_id' => $this->user->id,
        'driver' => BackupDriver::B2->value,
        'region' => '',
    ]);
    $result = $this->repository->build(pinnedRepository($destination, $destination->path_prefix));
    expect($result['env'])->not->toHaveKey('AWS_DEFAULT_REGION');
});

// --- RustFS (task-375) ---

it('builds s3 URL for RustFS with http endpoint', function (): void {
    $destination = BackupDestination::factory()->make([
        'user_id' => $this->user->id,
        'driver' => BackupDriver::RUSTFS->value,
        'endpoint' => 'http://mmd.l:9000',
        'path_prefix' => '',
        'bucket' => 'stratum',
    ]);
    $result = $this->repository->build(pinnedRepository($destination, $destination->path_prefix));
    expect($result['repository'])->toBe('s3:http://mmd.l:9000/stratum');
});

it('builds s3 URL for RustFS with https endpoint', function (): void {
    $destination = BackupDestination::factory()->make([
        'user_id' => $this->user->id,
        'driver' => BackupDriver::RUSTFS->value,
        'endpoint' => 'https://rustfs.example.com',
        'path_prefix' => '',
        'bucket' => 'stratum',
    ]);
    $result = $this->repository->build(pinnedRepository($destination, $destination->path_prefix));
    expect($result['repository'])->toBe('s3:https://rustfs.example.com/stratum');
});

it('builds s3 URL for RustFS appending repository path', function (): void {
    $destination = BackupDestination::factory()->make([
        'user_id' => $this->user->id,
        'driver' => BackupDriver::RUSTFS->value,
        'endpoint' => 'https://rustfs.example.com',
        'path_prefix' => 'backups/hosts',
        'bucket' => 'stratum',
    ]);
    $result = $this->repository->build(pinnedRepository($destination, $destination->path_prefix));
    expect($result['repository'])->toBe('s3:https://rustfs.example.com/stratum/backups/hosts');
});

it('builds RustFS env vars with access key and secret', function (): void {
    $destination = BackupDestination::factory()->make([
        'user_id' => $this->user->id,
        'driver' => BackupDriver::RUSTFS->value,
        'endpoint' => 'https://rustfs.example.com',
        'region' => '',
        'repository_password' => 'password123',
    ]);
    $result = $this->repository->build(pinnedRepository($destination, $destination->path_prefix));
    expect($result['env'])->toHaveKey('AWS_ACCESS_KEY_ID')
        ->and($result['env'])->toHaveKey('AWS_SECRET_ACCESS_KEY')
        ->and($result['env'])->toHaveKey('RESTIC_REPOSITORY')
        ->and($result['env'])->toHaveKey('RESTIC_PASSWORD', 'password123')
        ->and($result['env'])->toHaveKey('AWS_DEFAULT_REGION', 'us-east-1');
});

it('RustFS with blank region includes AWS_DEFAULT_REGION=us-east-1', function (): void {
    $destination = BackupDestination::factory()->make([
        'user_id' => $this->user->id,
        'driver' => BackupDriver::RUSTFS->value,
        'endpoint' => 'https://rustfs.example.com',
        'region' => '',
    ]);
    $result = $this->repository->build(pinnedRepository($destination, $destination->path_prefix));
    expect($result['env'])->toHaveKey('AWS_DEFAULT_REGION', 'us-east-1');
});

it('RustFS with region eu-central-1 includes AWS_DEFAULT_REGION=eu-central-1', function (): void {
    $destination = BackupDestination::factory()->make([
        'user_id' => $this->user->id,
        'driver' => BackupDriver::RUSTFS->value,
        'endpoint' => 'https://rustfs.example.com',
        'region' => 'eu-central-1',
    ]);
    $result = $this->repository->build(pinnedRepository($destination, $destination->path_prefix));
    expect($result['env'])->toHaveKey('AWS_DEFAULT_REGION', 'eu-central-1');
});

it('builds the s3 url from the pinned repository location after the account changes', function (): void {
    // Create destination at location A
    $destination = BackupDestination::factory()->make([
        'user_id' => $this->user->id,
        'driver' => BackupDriver::S3->value,
        'endpoint' => 'https://a.example.com',
        'bucket' => 'location-a-bucket',
        'region' => 'us-east-1',
        'path_prefix' => 'server-1',
    ]);
    $repository = pinnedRepository($destination, 'server-1');

    // Mutate the destination to location B
    $destination->endpoint = 'https://b.example.com';
    $destination->bucket = 'location-b-bucket';

    // Assert the URL keeps location A
    $result = $this->repository->build($repository);
    expect($result['repository'])->toBe('s3:https://a.example.com/location-a-bucket/server-1')
        ->and($result['env']['RESTIC_REPOSITORY'])->toBe('s3:https://a.example.com/location-a-bucket/server-1');
});

it('builds the b2 url from the pinned repository location', function (): void {
    // Create destination at location A
    $destination = BackupDestination::factory()->make([
        'user_id' => $this->user->id,
        'driver' => BackupDriver::B2->value,
        'bucket' => 'location-a-bucket',
        'path_prefix' => 'server-1',
    ]);
    $repository = pinnedRepository($destination, 'server-1');

    // Mutate the destination to location B
    $destination->bucket = 'location-b-bucket';

    // Assert the URL keeps location A
    $result = $this->repository->build($repository);
    expect($result['repository'])->toBe('b2:location-a-bucket:server-1')
        ->and($result['env']['RESTIC_REPOSITORY'])->toBe('b2:location-a-bucket:server-1');
});

it('uses the pinned s3 region after the account region changes', function (): void {
    // Create destination at region A
    $destination = BackupDestination::factory()->make([
        'user_id' => $this->user->id,
        'driver' => BackupDriver::S3->value,
        'region' => 'us-east-1',
    ]);
    $repository = pinnedRepository($destination, $destination->path_prefix);

    // Mutate the destination to region B
    $destination->region = 'eu-west-1';

    // Assert the pinned region (us-east-1) is used, not the mutated one
    $result = $this->repository->build($repository);
    expect($result['env'])->toHaveKey('AWS_DEFAULT_REGION', 'us-east-1');
});

it('falls back to the driver default region when the pin is empty', function (): void {
    // Create destination with a non-default account region so a wrong
    // fallback to the account region cannot masquerade as the driver default.
    $destination = BackupDestination::factory()->make([
        'user_id' => $this->user->id,
        'driver' => BackupDriver::S3->value,
        'region' => 'eu-west-1',
    ]);

    // Create repository with empty pinned region (simulating a pin that was cleared)
    $repository = new BackupRepository([
        'driver' => $destination->driver,
        'endpoint' => $destination->endpoint,
        'bucket' => $destination->bucket,
        'region' => '', // pinned region is empty
        'path' => $destination->path_prefix,
        'repository_password' => 'password123',
    ]);
    $repository->setRelation('destination', $destination);

    // Assert fallback to driver default region (us-east-1 for S3)
    $result = $this->repository->build($repository);
    expect($result['env'])->toHaveKey('AWS_DEFAULT_REGION', 'us-east-1');
});
