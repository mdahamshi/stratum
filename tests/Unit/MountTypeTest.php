<?php

use App\Enums\MountType;

it('exposes the three docker mount types as lowercase backed string cases', function (): void {
    expect(MountType::BIND->value)->toBe('bind')
        ->and(MountType::VOLUME->value)->toBe('volume')
        ->and(MountType::TMPFS->value)->toBe('tmpfs');
});

it('maps ContainerMountParser lowercase type strings losslessly and nulls unknowns', function (): void {
    expect(MountType::tryFrom('bind'))->toBe(MountType::BIND)
        ->and(MountType::tryFrom('volume'))->toBe(MountType::VOLUME)
        ->and(MountType::tryFrom('tmpfs'))->toBe(MountType::TMPFS)
        ->and(MountType::tryFrom('nfs'))->toBeNull();
});

it('exposes human labels for each mount type', function (): void {
    expect(MountType::BIND->label())->toBe('Bind')
        ->and(MountType::VOLUME->label())->toBe('Volume')
        ->and(MountType::TMPFS->label())->toBe('Tmpfs');
});
