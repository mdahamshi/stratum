<?php

use App\Support\ByteSize;

test('null toHuman returns null, toNullableHuman returns dash', function (): void {
    $null = ByteSize::from(null);

    expect($null->toHuman())->toBeNull()
        ->and($null->toNullableHuman())->toBe('—');
});

test('non-null toNullableHuman returns same as toHuman', function (): void {
    expect(ByteSize::from(4096)->toNullableHuman())->toBe('4 KB')
        ->and(ByteSize::from(0)->toNullableHuman())->toBe('0 B');
});

test('null isNull returns true', function (): void {
    expect(ByteSize::from(null)->isNull())->toBeTrue();
});

test('zero renders as 0 B, distinct from null', function (): void {
    $zero = ByteSize::from(0);
    $null = ByteSize::from(null);

    expect($zero->toHuman())->toBe('0 B')
        ->and($zero->isNull())->toBeFalse()
        ->and($null->toHuman())->not->toBe($zero->toHuman())
        ->and($null->toNullableHuman())->not->toBe($zero->toNullableHuman());
});

test('bytes below 1 KB render in bytes', function (int $bytes, string $expected): void {
    expect(ByteSize::from($bytes)->toHuman())->toBe($expected);
})->with([
    [1, '1 B'],
    [42, '42 B'],
    [512, '512 B'],
    [1023, '1023 B'],
]);

test('exactly 1024 renders as 1 KB', function (): void {
    expect(ByteSize::from(1024)->toHuman())->toBe('1 KB');
});

test('KB range values', function (int $bytes, string $expected): void {
    expect(ByteSize::from($bytes)->toHuman())->toBe($expected);
})->with([
    [1025, '1 KB'],
    [1536, '1.5 KB'],
    [10_240, '10 KB'],
    [1_048_575, '1024 KB'],
]);

test('exactly 1 MB renders as 1 MB', function (): void {
    expect(ByteSize::from(1024 * 1024)->toHuman())->toBe('1 MB');
});

test('MB range values', function (int $bytes, string $expected): void {
    expect(ByteSize::from($bytes)->toHuman())->toBe($expected);
})->with([
    [1_048_576, '1 MB'],
    [1_572_864, '1.5 MB'],
    [50_000_000, '47.68 MB'],
]);

test('exactly 1 GB renders as 1 GB', function (): void {
    expect(ByteSize::from(1024 * 1024 * 1024)->toHuman())->toBe('1 GB');
});

test('GB range values', function (int $bytes, string $expected): void {
    expect(ByteSize::from($bytes)->toHuman())->toBe($expected);
})->with([
    [1_073_741_824, '1 GB'],
    [1_610_612_736, '1.5 GB'],
    [100_000_000_000, '93.13 GB'],
]);

test('exactly 1 TB renders as 1 TB', function (): void {
    expect(ByteSize::from(1024 ** 4)->toHuman())->toBe('1 TB');
});

test('TB range values', function (int $bytes, string $expected): void {
    expect(ByteSize::from($bytes)->toHuman())->toBe($expected);
})->with([
    [1_099_511_627_776, '1 TB'],
    [2_199_023_255_552, '2 TB'],
]);

test('tiny real value renders in KB, not 0.00 GB', function (): void {
    expect(ByteSize::from(4096)->toHuman())->toBe('4 KB')
        ->and(ByteSize::from(4096)->toHuman())->not->toBe('0.00 GB');
});

test('negative byte count is clamped to zero', function (): void {
    expect(ByteSize::from(-100)->toHuman())->toBe('0 B');
});

test('raw returns the underlying byte count', function (): void {
    expect(ByteSize::from(4096)->raw())->toBe(4096)
        ->and(ByteSize::from(null)->raw())->toBeNull();
});

test('from factory method returns ByteSize instance', function (): void {
    expect(ByteSize::from(1024))->toBeInstanceOf(ByteSize::class);
});
