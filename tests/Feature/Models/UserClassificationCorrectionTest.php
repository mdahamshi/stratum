<?php

use App\Enums\MountType;
use App\Models\UserClassificationCorrection;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;

uses(RefreshDatabase::class);

test('migration adds audit context columns to user_classification_corrections table', function (): void {
    expect(Schema::hasColumn('user_classification_corrections', 'size_bytes'))->toBeTrue()
        ->and(Schema::hasColumn('user_classification_corrections', 'mount_type'))->toBeTrue()
        ->and(Schema::hasColumn('user_classification_corrections', 'host_os'))->toBeTrue()
        ->and(Schema::hasColumn('user_classification_corrections', 'host_application'))->toBeTrue();
});

test('factory creates correction with all four new nullable fields populated', function (): void {
    $correction = UserClassificationCorrection::factory()->create();

    expect($correction->size_bytes)->not->toBeNull()
        ->and($correction->size_bytes)->toBeInt()
        ->and($correction->mount_type)->not->toBeNull()
        ->and($correction->mount_type)->toBeInstanceOf(MountType::class)
        ->and($correction->host_os)->not->toBeNull()
        ->and($correction->host_os)->toBeString()
        ->and($correction->host_application)->not->toBeNull()
        ->and($correction->host_application)->toBeString();
});

test('mount_type cast round-trips a known MountType value', function (): void {
    $correction = UserClassificationCorrection::factory()->create(['mount_type' => MountType::VOLUME]);

    expect($correction->mount_type)->toBe(MountType::VOLUME)
        ->and($correction->mount_type->value)->toBe('volume');
});

test('mount_type cast round-trips null correctly', function (): void {
    $correction = UserClassificationCorrection::factory()->create(['mount_type' => null]);

    expect($correction->mount_type)->toBeNull();
});
