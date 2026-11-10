<?php

use App\Services\Shared\RootTree;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

it('resolves RootTree from the container', function (): void {
    expect(app(RootTree::class))->toBeInstanceOf(RootTree::class);
});
