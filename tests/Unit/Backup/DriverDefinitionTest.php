<?php

use App\Enums\BackupDriver;
use App\Models\BackupDestination;
use App\Models\BackupRepository;
use App\Models\User;
use App\Services\Backup\Drivers\DriverRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

uses(TestCase::class);
uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->user = User::factory()->create();
});

it('defines each backup driver consistently', function (
    string $driverValue,
    string $backend,
    bool $requiresEndpoint,
    bool $isS3Backend,
    ?string $defaultRegion,
    string $label,
    string $badgeColor,
    string $repositoryUrl,
    array $env,
): void {
    $driver = BackupDriver::from($driverValue);
    $definition = DriverRegistry::for($driver);

    $destination = BackupDestination::factory()->make([
        'user_id' => $this->user->id,
        'driver' => $driverValue,
        'endpoint' => match ($driverValue) {
            BackupDriver::S3->value => null,
            BackupDriver::B2->value => 'https://ignored.example.com',
            default => match ($driverValue) {
                BackupDriver::R2->value => 'https://accountid.r2.cloudflarestorage.com',
                BackupDriver::WASABI->value => 'https://s3.wasabisys.com',
                BackupDriver::MINIO->value => 'https://minio.example.com',
                BackupDriver::HETZNER->value => 'https://fsn1.your-objectstorage.com',
                BackupDriver::RUSTFS->value => 'https://rustfs.example.com',
            },
        },
        'bucket' => match ($driverValue) {
            BackupDriver::B2->value => 'my-b2-bucket',
            default => 'my-bucket',
        },
        'path_prefix' => match ($driverValue) {
            BackupDriver::WASABI->value => 'backups',
            default => '',
        },
        'access_key' => 'AKIA123',
        'secret_key' => 'secret123',
        'region' => null,
    ]);

    expect($definition->driver())->toBe($driver);
    expect($definition->backend())->toBe($backend);
    expect($definition->requiresEndpoint())->toBe($requiresEndpoint);
    expect($definition->isS3Backend())->toBe($isS3Backend);
    expect($definition->defaultRegion())->toBe($defaultRegion);
    expect($definition->label())->toBe($label);
    expect($definition->badgeColor())->toBe($badgeColor);
    expect((function () use ($destination, $definition) {
        $r = new BackupRepository(['driver' => $destination->driver, 'endpoint' => $destination->endpoint, 'bucket' => $destination->bucket, 'region' => $destination->region, 'path' => $destination->path_prefix]);
        $r->setRelation('destination', $destination);

        return $definition->repositoryUrl($r);
    })())->toBe($repositoryUrl);
    expect((function () use ($destination, $definition) {
        $r = new BackupRepository(['driver' => $destination->driver, 'endpoint' => $destination->endpoint, 'bucket' => $destination->bucket, 'region' => $destination->region, 'path' => $destination->path_prefix]);
        $r->setRelation('destination', $destination);

        return $definition->environment($r);
    })())->toBe($env);
})->with([
    's3' => [
        BackupDriver::S3->value, 's3', false, true, 'us-east-1', 'Amazon S3', 'orange',
        's3:my-bucket',
        [
            'AWS_ACCESS_KEY_ID' => 'AKIA123',
            'AWS_SECRET_ACCESS_KEY' => 'secret123',
            'AWS_DEFAULT_REGION' => 'us-east-1',
        ],
    ],
    'r2' => [
        BackupDriver::R2->value, 's3', true, true, 'auto', 'Cloudflare R2', 'blue',
        's3:https://accountid.r2.cloudflarestorage.com/my-bucket',
        [
            'AWS_ACCESS_KEY_ID' => 'AKIA123',
            'AWS_SECRET_ACCESS_KEY' => 'secret123',
            'AWS_DEFAULT_REGION' => 'auto',
        ],
    ],
    'wasabi' => [
        BackupDriver::WASABI->value, 's3', true, true, null, 'Wasabi', 'green',
        's3:https://s3.wasabisys.com/my-bucket/backups',
        [
            'AWS_ACCESS_KEY_ID' => 'AKIA123',
            'AWS_SECRET_ACCESS_KEY' => 'secret123',
        ],
    ],
    'minio' => [
        BackupDriver::MINIO->value, 's3', true, true, null, 'MinIO', 'purple',
        's3:https://minio.example.com/my-bucket',
        [
            'AWS_ACCESS_KEY_ID' => 'AKIA123',
            'AWS_SECRET_ACCESS_KEY' => 'secret123',
        ],
    ],
    'hetzner' => [
        BackupDriver::HETZNER->value, 's3', true, true, null, 'Hetzner', 'gray',
        's3:https://fsn1.your-objectstorage.com/my-bucket',
        [
            'AWS_ACCESS_KEY_ID' => 'AKIA123',
            'AWS_SECRET_ACCESS_KEY' => 'secret123',
        ],
    ],
    'rustfs' => [
        BackupDriver::RUSTFS->value, 's3', true, true, 'us-east-1', 'RustFS', 'teal',
        's3:https://rustfs.example.com/my-bucket',
        [
            'AWS_ACCESS_KEY_ID' => 'AKIA123',
            'AWS_SECRET_ACCESS_KEY' => 'secret123',
            'AWS_DEFAULT_REGION' => 'us-east-1',
        ],
    ],
    'b2' => [
        BackupDriver::B2->value, 'b2', false, false, null, 'Backblaze B2', 'red',
        'b2:my-b2-bucket:',
        [
            'B2_ACCOUNT_ID' => 'AKIA123',
            'B2_ACCOUNT_KEY' => 'secret123',
        ],
    ],
]);

it('ignores the endpoint for the B2 definition', function (): void {
    $user = User::factory()->create();
    $destination = BackupDestination::factory()->make([
        'user_id' => $user->id,
        'driver' => BackupDriver::B2->value,
        'endpoint' => 'https://ignored.example.com',
        'bucket' => 'my-b2-bucket',
        'path_prefix' => '',
    ]);

    $definition = DriverRegistry::for(BackupDriver::B2);

    expect($definition->requiresEndpoint())->toBeFalse();
    expect((function () use ($destination, $definition) {
        $r = new BackupRepository(['driver' => $destination->driver, 'endpoint' => $destination->endpoint, 'bucket' => $destination->bucket, 'region' => $destination->region, 'path' => $destination->path_prefix]);
        $r->setRelation('destination', $destination);

        return $definition->repositoryUrl($r);
    })())->toBe('b2:my-b2-bucket:');
});

it('omits credential env keys when access and secret keys are null or blank', function (): void {
    $user = User::factory()->create();

    $destination = BackupDestination::factory()->make([
        'user_id' => $user->id,
        'driver' => BackupDriver::S3->value,
        'endpoint' => null,
        'bucket' => 'my-bucket',
        'path_prefix' => '',
        'access_key' => null,
        'secret_key' => '',
        'region' => null,
    ]);

    $definition = DriverRegistry::for(BackupDriver::S3);

    $repository = new BackupRepository(['driver' => $destination->driver, 'endpoint' => $destination->endpoint, 'bucket' => $destination->bucket, 'region' => $destination->region, 'path' => $destination->path_prefix]);
    $repository->setRelation('destination', $destination);

    expect($definition->environment($repository))->toBe([
        'AWS_DEFAULT_REGION' => 'us-east-1',
    ]);
});
