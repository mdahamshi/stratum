<?php

use App\Models\DiskLayoutAdvisory;
use Illuminate\Support\Facades\Schema;

test('disk_layout_advisories no longer has the write-only script_path column', function (): void {
    expect(Schema::hasColumn('disk_layout_advisories', 'script_path'))->toBeFalse();
});

test('script_path is no longer mass-assignable on DiskLayoutAdvisory', function (): void {
    expect((new DiskLayoutAdvisory)->getFillable())->not->toContain('script_path');
});

test('the DiskLayoutAdvisory factory no longer emits a script_path attribute', function (): void {
    $advisory = DiskLayoutAdvisory::factory()->create();

    expect($advisory->getAttributes())->not->toHaveKey('script_path');
});
