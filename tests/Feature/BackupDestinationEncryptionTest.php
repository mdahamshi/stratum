<?php

use App\Models\BackupDestination;
use App\Models\BackupRepository;
use App\Models\User;
use App\Services\Backup\ResticRepository;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->user = User::factory()->create();
});

it('stores ciphertext at DB layer for all three credential columns', function (): void {
    $destination = BackupDestination::factory()->create([
        'user_id' => $this->user->id,
        'access_key' => 'AKIAIOSFODNN7EXAMPLE',
        'secret_key' => 'wJalrXUtnFEMI/K7MDENG/bPxRfiCYEXAMPLEKEY',
        'endpoint' => 'https://s3.example.com',
        'bucket' => 'my-bucket',
        'region' => 'us-east-1',
    ]);

    $raw = DB::table('backup_destinations')->where('id', $destination->id)->first();

    // Credential columns should be encrypted (ciphertext != plaintext)
    expect($raw->access_key)->not->toBe('AKIAIOSFODNN7EXAMPLE');
    expect(Crypt::decryptString($raw->access_key))->toBe('AKIAIOSFODNN7EXAMPLE');

    expect($raw->secret_key)->not->toBe('wJalrXUtnFEMI/K7MDENG/bPxRfiCYEXAMPLEKEY');
    expect(Crypt::decryptString($raw->secret_key))->toBe('wJalrXUtnFEMI/K7MDENG/bPxRfiCYEXAMPLEKEY');

    // Routing columns should remain plaintext
    expect($raw->endpoint)->toBe('https://s3.example.com');
    expect($raw->bucket)->toBe('my-bucket');
    expect($raw->region)->toBe('us-east-1');
});

it('factory-created destinations work with ResticRepository credential assembly', function (): void {
    $destination = BackupDestination::factory()->create([
        'user_id' => $this->user->id,
        'driver' => 's3',
        'access_key' => 'TEST-ACCESS-KEY',
        'secret_key' => 'TEST-SECRET-KEY',
    ]);

    $repository = new ResticRepository;
    $result = $repository->build(tap(new BackupRepository(['driver' => $destination->driver, 'endpoint' => $destination->endpoint, 'bucket' => $destination->bucket, 'region' => $destination->region, 'path' => 'test', 'repository_password' => 'test-restic-password']), fn ($r) => $r->setRelation('destination', $destination)));

    expect($result['env'])->toHaveKey('AWS_ACCESS_KEY_ID', 'TEST-ACCESS-KEY')
        ->and($result['env'])->toHaveKey('AWS_SECRET_ACCESS_KEY', 'TEST-SECRET-KEY')
        ->and($result['env'])->toHaveKey('RESTIC_PASSWORD', 'test-restic-password')
        ->and($result['env'])->toHaveKey('RESTIC_REPOSITORY');
});

it('factory-created B2 destinations work with ResticRepository credential assembly', function (): void {
    $destination = BackupDestination::factory()->create([
        'user_id' => $this->user->id,
        'driver' => 'b2',
        'access_key' => 'B2-ACCOUNT-ID',
        'secret_key' => 'B2-ACCOUNT-KEY',
    ]);

    $repository = new ResticRepository;
    $result = $repository->build(tap(new BackupRepository(['driver' => $destination->driver, 'endpoint' => $destination->endpoint, 'bucket' => $destination->bucket, 'region' => $destination->region, 'path' => 'test', 'repository_password' => 'b2-restic-password']), fn ($r) => $r->setRelation('destination', $destination)));

    expect($result['env'])->toHaveKey('B2_ACCOUNT_ID', 'B2-ACCOUNT-ID')
        ->and($result['env'])->toHaveKey('B2_ACCOUNT_KEY', 'B2-ACCOUNT-KEY')
        ->and($result['env'])->toHaveKey('RESTIC_PASSWORD', 'b2-restic-password')
        ->and($result['env'])->toHaveKey('RESTIC_REPOSITORY');
});

it('handles null credentials gracefully', function (): void {
    $destination = BackupDestination::factory()->create([
        'user_id' => $this->user->id,
        'driver' => 's3',
        'access_key' => null,
        'secret_key' => null,
    ]);

    $raw = DB::table('backup_destinations')->where('id', $destination->id)->first();

    expect($raw->access_key)->toBeNull();
    expect($raw->secret_key)->toBeNull();

    $repository = new ResticRepository;
    $result = $repository->build(tap(new BackupRepository(['driver' => $destination->driver, 'endpoint' => $destination->endpoint, 'bucket' => $destination->bucket, 'region' => $destination->region, 'path' => 'test', 'repository_password' => '']), fn ($r) => $r->setRelation('destination', $destination)));

    expect($result['env'])->not->toHaveKey('AWS_ACCESS_KEY_ID')
        ->and($result['env'])->not->toHaveKey('AWS_SECRET_ACCESS_KEY');
});
