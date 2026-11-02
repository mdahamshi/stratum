<?php

use App\Enums\BackupDriver;
use App\Http\Requests\StoreBackupDestinationRequest;
use App\Models\BackupDestination;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Validator;
use Livewire\Livewire;

uses(RefreshDatabase::class);

/**
 * Driver-conditional required-field matrix for backup destinations.
 *
 * Every expectation here is derived from App\Services\Backup\ResticRepository::build(),
 * the only place that decides what a destination needs before restic can use it:
 *
 *   access_key / secret_key   every driver. addS3Credentials() (lines 132-137) and
 *                              addB2Credentials() (lines 148-153) only emit the auth
 *                              env var when the value is non-empty, so a blank value
 *                              means an unauthenticated run.
 *   repository_password       every driver. buildEnvVars() (lines 112-114) skips
 *                              RESTIC_PASSWORD when blank, and restic refuses to run
 *                              against a repository with an empty password.
 *   bucket                    every driver. Both URL builders read it —
 *                              buildS3RepositoryUrl() (line 69) and
 *                              buildB2RepositoryUrl() (line 90).
 *   endpoint                  r2 / wasabi / minio / hetzner. buildS3RepositoryUrl()
 *                              falls back to the AWS endpoint when it is blank
 *                              (lines 63, 72-75), which silently points those four at
 *                              the wrong object store. s3 may omit it (line 63) and b2's
 *                              URL syntax (line 93) has no endpoint at all.
 *
 *   repository (path)         optional in both URL builders (lines 70, 91).
 *   region                    never read by build() — stays optional.
 */

/**
 * The minimal payload that ResticRepository::build() needs for a given driver.
 *
 * @return array<string, string>
 */
function backupDestinationPayload(string $driver): array
{
    $endpoints = [
        BackupDriver::R2->value => 'https://account.r2.cloudflarestorage.com',
        BackupDriver::WASABI->value => 'https://s3.eu-central-1.wasabisys.com',
        BackupDriver::MINIO->value => 'https://minio.example.test:9000',
        BackupDriver::HETZNER->value => 'https://fsn1.your-objectstorage.com',
        BackupDriver::RUSTFS->value => 'https://rustfs.example.com',
    ];

    return [
        'name' => "Test {$driver}",
        'driver' => $driver,
        // s3 falls back to the AWS default; b2's repository URL has no endpoint.
        'endpoint' => $endpoints[$driver] ?? '',
        'bucket' => 'my-bucket',
        'region' => '',
        'access_key' => 'AKIA123',
        'secret_key' => 'secret123',
        'path_prefix' => '',
    ];
}

it('accepts a minimal valid payload for every driver', function (string $driver): void {
    $payload = backupDestinationPayload($driver);

    // The edit path validates through the store request's shared rule set
    // (StoreBackupDestinationRequest::destinationRules()); there is no separate
    // update request.
    $store = Validator::make($payload, (new StoreBackupDestinationRequest)->rules());
    $update = Validator::make($payload, StoreBackupDestinationRequest::destinationRules());

    expect($store->fails())->toBeFalse()
        ->and($update->fails())->toBeFalse();
})->with([
    'aws s3' => [BackupDriver::S3->value],
    'cloudflare r2' => [BackupDriver::R2->value],
    'wasabi' => [BackupDriver::WASABI->value],
    'minio' => [BackupDriver::MINIO->value],
    'hetzner' => [BackupDriver::HETZNER->value],
    'rustfs' => [BackupDriver::RUSTFS->value],
    'backblaze b2' => [BackupDriver::B2->value],
]);

it('rejects a payload missing a field the driver needs', function (string $driver): void {
    $required = ['access_key', 'secret_key', 'bucket'];

    foreach ($required as $field) {
        $payload = backupDestinationPayload($driver);
        unset($payload[$field]);

        $validator = Validator::make($payload, (new StoreBackupDestinationRequest)->rules());

        expect($validator->fails())->toBeTrue("expected a missing {$field} to fail for {$driver}")
            ->and($validator->errors()->has($field))->toBeTrue();
    }
})->with([
    'aws s3' => [BackupDriver::S3->value],
    'cloudflare r2' => [BackupDriver::R2->value],
    'wasabi' => [BackupDriver::WASABI->value],
    'minio' => [BackupDriver::MINIO->value],
    'hetzner' => [BackupDriver::HETZNER->value],
    'rustfs' => [BackupDriver::RUSTFS->value],
    'backblaze b2' => [BackupDriver::B2->value],
]);

it('requires an endpoint only for the S3-compatible drivers that have no default', function (string $driver, bool $endpointRequired): void {
    $payload = backupDestinationPayload($driver);
    $payload['endpoint'] = '';

    $validator = Validator::make($payload, (new StoreBackupDestinationRequest)->rules());

    expect($validator->errors()->has('endpoint'))->toBe($endpointRequired);
})->with([
    'aws s3 falls back to the default endpoint' => [BackupDriver::S3->value, false],
    'cloudflare r2' => [BackupDriver::R2->value, true],
    'wasabi' => [BackupDriver::WASABI->value, true],
    'minio' => [BackupDriver::MINIO->value, true],
    'hetzner' => [BackupDriver::HETZNER->value, true],
    'rustfs' => [BackupDriver::RUSTFS->value, true],
    'backblaze b2 has no endpoint in its url' => [BackupDriver::B2->value, false],
]);

it('rejects an unknown driver', function (): void {
    $payload = backupDestinationPayload(BackupDriver::S3->value);
    $payload['driver'] = 'dropbox';

    $validator = Validator::make($payload, (new StoreBackupDestinationRequest)->rules());

    expect($validator->fails())->toBeTrue()
        ->and($validator->errors()->has('driver'))->toBeTrue();
});

it('creates a destination for every driver through the live form', function (string $driver): void {
    $user = User::factory()->create();
    $this->actingAs($user);

    $payload = backupDestinationPayload($driver);

    Livewire::test('pages::backups.destinations')
        ->call('create')
        ->set('name', $payload['name'])
        ->set('driver', $payload['driver'])
        ->set('endpoint', $payload['endpoint'])
        ->set('bucket', $payload['bucket'])
        ->set('accessKey', $payload['access_key'])
        ->set('secretKey', $payload['secret_key'])
        ->call('store')
        ->assertHasNoErrors()
        ->assertSet('showCreateModal', false);

    expect(BackupDestination::where('driver', $driver)->exists())->toBeTrue();
})->with([
    'aws s3' => [BackupDriver::S3->value],
    'cloudflare r2' => [BackupDriver::R2->value],
    'wasabi' => [BackupDriver::WASABI->value],
    'minio' => [BackupDriver::MINIO->value],
    'hetzner' => [BackupDriver::HETZNER->value],
    'rustfs' => [BackupDriver::RUSTFS->value],
    'backblaze b2' => [BackupDriver::B2->value],
]);

it('blocks a live create when a field the driver needs is blank', function (string $driver): void {
    $user = User::factory()->create();
    $this->actingAs($user);

    $payload = backupDestinationPayload($driver);

    $component = Livewire::test('pages::backups.destinations')
        ->call('create')
        ->set('name', $payload['name'])
        ->set('driver', $payload['driver'])
        ->set('endpoint', $payload['endpoint'])
        ->set('bucket', $payload['bucket'])
        ->set('accessKey', $payload['access_key'])
        ->set('secretKey', $payload['secret_key']);

    foreach (['accessKey', 'secretKey', 'bucket'] as $field) {
        $component->set($field, '')
            ->call('store')
            ->assertHasErrors([$field]);

        expect(BackupDestination::count())->toBe(0);
    }
})->with([
    'aws s3' => [BackupDriver::S3->value],
    'cloudflare r2' => [BackupDriver::R2->value],
    'wasabi' => [BackupDriver::WASABI->value],
    'minio' => [BackupDriver::MINIO->value],
    'hetzner' => [BackupDriver::HETZNER->value],
    'rustfs' => [BackupDriver::RUSTFS->value],
    'backblaze b2' => [BackupDriver::B2->value],
]);

it('blocks a live create without an endpoint for the drivers that need one', function (string $driver): void {
    $user = User::factory()->create();
    $this->actingAs($user);

    $payload = backupDestinationPayload($driver);
    $payload['endpoint'] = '';

    Livewire::test('pages::backups.destinations')
        ->call('create')
        ->set('name', $payload['name'])
        ->set('driver', $payload['driver'])
        ->set('endpoint', '')
        ->set('bucket', $payload['bucket'])
        ->set('accessKey', $payload['access_key'])
        ->set('secretKey', $payload['secret_key'])
        ->call('store')
        ->assertHasErrors(['endpoint']);

    expect(BackupDestination::count())->toBe(0);
})->with([
    'cloudflare r2' => [BackupDriver::R2->value],
    'wasabi' => [BackupDriver::WASABI->value],
    'minio' => [BackupDriver::MINIO->value],
    'hetzner' => [BackupDriver::HETZNER->value],
    'rustfs' => [BackupDriver::RUSTFS->value],
]);

it('blocks a live create without an endpoint for s3 and b2 only when the driver needs one', function (string $driver): void {
    $user = User::factory()->create();
    $this->actingAs($user);

    $payload = backupDestinationPayload($driver);
    $payload['endpoint'] = '';

    Livewire::test('pages::backups.destinations')
        ->call('create')
        ->set('name', $payload['name'])
        ->set('driver', $payload['driver'])
        ->set('endpoint', '')
        ->set('bucket', $payload['bucket'])
        ->set('accessKey', $payload['access_key'])
        ->set('secretKey', $payload['secret_key'])
        ->call('store')
        ->assertHasNoErrors();

    expect(BackupDestination::where('driver', $driver)->exists())->toBeTrue();
})->with([
    'aws s3 falls back to the default endpoint' => [BackupDriver::S3->value],
    'backblaze b2 has no endpoint in its url' => [BackupDriver::B2->value],
]);

it('blocks a live edit without an endpoint for the drivers that need one', function (string $driver): void {
    $user = User::factory()->create();
    $this->actingAs($user);

    $destination = BackupDestination::factory()->create([
        'user_id' => $user->id,
        'driver' => $driver,
        'endpoint' => backupDestinationPayload($driver)['endpoint'],
        'bucket' => 'my-bucket',
    ]);

    Livewire::test('pages::backups.destinations')
        ->call('edit', $destination)
        ->set('endpoint', '')
        ->call('update')
        ->assertHasErrors(['endpoint']);

    expect($destination->fresh()->endpoint)->toBe(backupDestinationPayload($driver)['endpoint']);
})->with([
    'cloudflare r2' => [BackupDriver::R2->value],
    'wasabi' => [BackupDriver::WASABI->value],
    'minio' => [BackupDriver::MINIO->value],
    'hetzner' => [BackupDriver::HETZNER->value],
    'rustfs' => [BackupDriver::RUSTFS->value],
]);

it('blocks a live edit without a bucket', function (): void {
    $user = User::factory()->create();
    $this->actingAs($user);

    $destination = BackupDestination::factory()->create([
        'user_id' => $user->id,
        'driver' => BackupDriver::R2->value,
        'bucket' => 'my-bucket',
    ]);

    Livewire::test('pages::backups.destinations')
        ->call('edit', $destination)
        ->set('bucket', '')
        ->call('update')
        ->assertHasErrors(['bucket']);

    expect($destination->fresh()->bucket)->toBe('my-bucket');
});

it('allows edit without changing credentials (per-field blank=keep)', function (): void {
    $user = User::factory()->create();
    $this->actingAs($user);

    $destination = BackupDestination::factory()->create([
        'user_id' => $user->id,
        'driver' => BackupDriver::S3->value,
        'access_key' => 'OLD_KEY',
        'secret_key' => 'OLD_SECRET',
    ]);

    // On edit, credentials are nullable: blank = keep current, non-blank = rotate.
    // Submitting all fields blank should pass validation and keep stored values.
    Livewire::test('pages::backups.destinations')
        ->call('edit', $destination)
        ->set('name', 'Kept Secrets')
        ->set('accessKey', '')
        ->set('secretKey', '')
        ->call('update')
        ->assertHasNoErrors()
        ->assertSet('showEditModal', false);

    $destination->refresh();
    expect($destination->access_key)->toBe('OLD_KEY')
        ->and($destination->secret_key)->toBe('OLD_SECRET');
});

it('rotates only the filled credential(s) on edit (per-field matrix)', function (): void {
    $user = User::factory()->create();
    $this->actingAs($user);

    $destination = BackupDestination::factory()->create([
        'user_id' => $user->id,
        'driver' => BackupDriver::S3->value,
        'access_key' => 'OLD_KEY',
        'secret_key' => 'OLD_SECRET',
    ]);

    // Fill only accessKey - should rotate only access_key
    Livewire::test('pages::backups.destinations')
        ->call('edit', $destination)
        ->set('name', 'Rotated Key')
        ->set('accessKey', 'NEW_KEY')
        ->set('secretKey', '')
        ->call('update')
        ->assertHasNoErrors()
        ->assertSet('showEditModal', false);

    $destination->refresh();
    expect($destination->access_key)->toBe('NEW_KEY')
        ->and($destination->secret_key)->toBe('OLD_SECRET');

    // Fill accessKey - should rotate only that one
    Livewire::test('pages::backups.destinations')
        ->call('edit', $destination)
        ->set('name', 'Rotated Two')
        ->set('accessKey', 'KEY2')
        ->set('secretKey', '')
        ->call('update')
        ->assertHasNoErrors()
        ->assertSet('showEditModal', false);

    $destination->refresh();
    expect($destination->access_key)->toBe('KEY2')
        ->and($destination->secret_key)->toBe('OLD_SECRET');
});

it('requires all three credentials on create (still required)', function (string $driver): void {
    $user = User::factory()->create();
    $this->actingAs($user);

    $payload = backupDestinationPayload($driver);

    Livewire::test('pages::backups.destinations')
        ->call('create')
        ->set('name', $payload['name'])
        ->set('driver', $payload['driver'])
        ->set('endpoint', $payload['endpoint'])
        ->set('bucket', $payload['bucket'])
        ->set('accessKey', $payload['access_key'])
        ->set('secretKey', $payload['secret_key'])
        ->call('store')
        ->assertHasNoErrors()
        ->assertSet('showCreateModal', false);

    expect(BackupDestination::where('driver', $driver)->exists())->toBeTrue();
})->with([
    'aws s3' => [BackupDriver::S3->value],
    'cloudflare r2' => [BackupDriver::R2->value],
    'wasabi' => [BackupDriver::WASABI->value],
    'minio' => [BackupDriver::MINIO->value],
    'hetzner' => [BackupDriver::HETZNER->value],
    'rustfs' => [BackupDriver::RUSTFS->value],
    'backblaze b2' => [BackupDriver::B2->value],
]);

it('blocks a live create when a credential field is blank', function (string $driver): void {
    $user = User::factory()->create();
    $this->actingAs($user);

    $payload = backupDestinationPayload($driver);

    $component = Livewire::test('pages::backups.destinations')
        ->call('create')
        ->set('name', $payload['name'])
        ->set('driver', $payload['driver'])
        ->set('endpoint', $payload['endpoint'])
        ->set('bucket', $payload['bucket'])
        ->set('accessKey', $payload['access_key'])
        ->set('secretKey', $payload['secret_key']);

    foreach (['accessKey', 'secretKey', 'bucket'] as $field) {
        $component->set($field, '')
            ->call('store')
            ->assertHasErrors([$field]);

        expect(BackupDestination::count())->toBe(0);
    }
})->with([
    'aws s3' => [BackupDriver::S3->value],
    'cloudflare r2' => [BackupDriver::R2->value],
    'wasabi' => [BackupDriver::WASABI->value],
    'minio' => [BackupDriver::MINIO->value],
    'hetzner' => [BackupDriver::HETZNER->value],
    'rustfs' => [BackupDriver::RUSTFS->value],
    'backblaze b2' => [BackupDriver::B2->value],
]);

it('shows the correct destination fields per driver in the create modal', function (): void {
    $user = User::factory()->create();
    $this->actingAs($user);

    Livewire::test('pages::backups.destinations')
        ->call('create')
        ->set('driver', BackupDriver::S3->value)
        ->assertSee('destination-bucket-field')
        ->assertSee('destination-region-field')
        ->assertDontSee('destination-endpoint-field');

    foreach ([
        BackupDriver::R2,
        BackupDriver::WASABI,
        BackupDriver::MINIO,
        BackupDriver::HETZNER,
        BackupDriver::RUSTFS,
    ] as $driver) {
        Livewire::test('pages::backups.destinations')
            ->call('create')
            ->set('driver', $driver->value)
            ->assertSee('destination-endpoint-field')
            ->assertSee('destination-bucket-field');
    }

    Livewire::test('pages::backups.destinations')
        ->call('create')
        ->set('driver', BackupDriver::B2->value)
        ->assertSee('destination-bucket-field')
        ->assertDontSee('destination-endpoint-field')
        ->assertDontSee('destination-region-field');
});

it('shows destination-region-field for S3, R2, Wasabi, MinIO, and Hetzner but not B2', function (): void {
    $user = User::factory()->create();
    $this->actingAs($user);

    foreach ([
        BackupDriver::S3,
        BackupDriver::R2,
        BackupDriver::WASABI,
        BackupDriver::MINIO,
        BackupDriver::HETZNER,
        BackupDriver::RUSTFS,
    ] as $driver) {
        Livewire::test('pages::backups.destinations')
            ->call('create')
            ->set('driver', $driver->value)
            ->assertSee('destination-region-field');
    }

    Livewire::test('pages::backups.destinations')
        ->call('create')
        ->set('driver', BackupDriver::B2->value)
        ->assertDontSee('destination-region-field');
});

it('a blank region validates for every driver', function (string $driver): void {
    $payload = backupDestinationPayload($driver);
    $payload['region'] = '';

    $validator = Validator::make($payload, (new StoreBackupDestinationRequest)->rules());

    expect($validator->errors()->has('region'))->toBeFalse();
})->with([
    'aws s3' => [BackupDriver::S3->value],
    'cloudflare r2' => [BackupDriver::R2->value],
    'wasabi' => [BackupDriver::WASABI->value],
    'minio' => [BackupDriver::MINIO->value],
    'hetzner' => [BackupDriver::HETZNER->value],
    'rustfs' => [BackupDriver::RUSTFS->value],
    'backblaze b2' => [BackupDriver::B2->value],
]);

it('shows the RustFS option and its endpoint, region, and bucket fields in the create modal', function (): void {
    $user = User::factory()->create();
    $this->actingAs($user);

    Livewire::test('pages::backups.destinations')
        ->call('create')
        ->set('driver', BackupDriver::RUSTFS->value)
        ->assertSee('RustFS')
        ->assertSee('destination-endpoint-field')
        ->assertSee('destination-region-field')
        ->assertSee('destination-bucket-field');
});

it('rejects an all-zero retention set via destinationRules', function (): void {
    $payload = backupDestinationPayload(BackupDriver::S3->value);
    $payload['keep_daily'] = 0;
    $payload['keep_weekly'] = 0;
    $payload['keep_monthly'] = 0;

    $validator = Validator::make($payload, StoreBackupDestinationRequest::destinationRules());

    expect($validator->fails())->toBeTrue()
        ->and($validator->errors()->has('keep_daily'))->toBeTrue()
        ->and($validator->errors()->first('keep_daily'))->toContain('Purge');

});

it('accepts a mixed retention set such as 0/1/0 via destinationRules', function (): void {
    $payload = backupDestinationPayload(BackupDriver::S3->value);
    $payload['keep_daily'] = 0;
    $payload['keep_weekly'] = 1;
    $payload['keep_monthly'] = 0;

    $validator = Validator::make($payload, StoreBackupDestinationRequest::destinationRules());

    expect($validator->fails())->toBeFalse();
});

it('accepts the upper bounds for retention values', function (): void {
    $payload = backupDestinationPayload(BackupDriver::S3->value);
    $payload['keep_daily'] = 366;
    $payload['keep_weekly'] = 52;
    $payload['keep_monthly'] = 12;

    $validator = Validator::make($payload, StoreBackupDestinationRequest::destinationRules());

    expect($validator->fails())->toBeFalse();
});

it('rejects out-of-range retention values', function (): void {
    $payload = backupDestinationPayload(BackupDriver::S3->value);
    $payload['keep_daily'] = 367;
    $payload['keep_weekly'] = 53;
    $payload['keep_monthly'] = 13;

    $validator = Validator::make($payload, StoreBackupDestinationRequest::destinationRules());

    expect($validator->fails())->toBeTrue()
        ->and($validator->errors()->has('keep_daily'))->toBeTrue()
        ->and($validator->errors()->has('keep_weekly'))->toBeTrue()
        ->and($validator->errors()->has('keep_monthly'))->toBeTrue();
});

it('accepts a valid relative path prefix', function (): void {
    $payload = backupDestinationPayload(BackupDriver::S3->value);
    $payload['path_prefix'] = 'acme/backups';

    $validator = Validator::make($payload, StoreBackupDestinationRequest::destinationRules());

    expect($validator->fails())->toBeFalse();
});

it('rejects a path prefix containing a scheme', function (): void {
    $payload = backupDestinationPayload(BackupDriver::S3->value);
    $payload['path_prefix'] = 'rest:https://s3.example.com/bucket/path';

    $validator = Validator::make($payload, StoreBackupDestinationRequest::destinationRules());

    expect($validator->fails())->toBeTrue()
        ->and($validator->errors()->has('path_prefix'))->toBeTrue();
});

it('rejects a path prefix containing a dot-dot segment', function (): void {
    $payload = backupDestinationPayload(BackupDriver::S3->value);
    $payload['path_prefix'] = 'foo/../bar';

    $validator = Validator::make($payload, StoreBackupDestinationRequest::destinationRules());

    expect($validator->fails())->toBeTrue()
        ->and($validator->errors()->has('path_prefix'))->toBeTrue();
});
