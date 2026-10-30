<?php

use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

it('renders the in-flight component with card variant and no badge', function (): void {
    $view = $this->blade(
        '<x-ops.in-flight variant="card" :label="$label" :badgeLabel="$badgeLabel" :badgeColor="$badgeColor">Slot content here</x-ops.in-flight>',
        [
            'label' => 'Test Operation',
            'badgeLabel' => null,
            'badgeColor' => null,
        ]
    );

    $view->assertSee('Test Operation');
    $view->assertSee('Slot content here');
    $view->assertSeeHtml('data-flux-icon');
    $view->assertSeeHtml('animate-spin text-zinc-400');
    $view->assertSeeHtml('data-flux-card');
    $view->assertDontSeeHtml('data-flux-badge');
});

it('renders the in-flight component with card variant and badge', function (): void {
    $view = $this->blade(
        '<x-ops.in-flight variant="card" :label="$label" :badgeLabel="$badgeLabel" :badgeColor="$badgeColor">A restore test is currently running.</x-ops.in-flight>',
        [
            'label' => 'Verification Run',
            'badgeLabel' => 'Running',
            'badgeColor' => 'amber',
        ]
    );

    $view->assertSee('Verification Run');
    $view->assertSee('A restore test is currently running.');
    $view->assertSeeHtml('data-flux-icon');
    $view->assertSeeHtml('animate-spin text-zinc-400');
    $view->assertSeeHtml('data-flux-card');
    $view->assertSeeHtml('data-flux-badge');
    $view->assertSeeHtml('bg-amber-400/25');
    $view->assertSee('Running');
});

it('renders the in-flight component with row variant and no badge', function (): void {
    $view = $this->blade(
        '<x-ops.in-flight variant="row" :label="$label" :badgeLabel="$badgeLabel" :badgeColor="$badgeColor">Row slot content</x-ops.in-flight>',
        [
            'label' => 'Row Operation',
            'badgeLabel' => null,
            'badgeColor' => null,
        ]
    );

    $view->assertSee('Row Operation');
    $view->assertSee('Row slot content');
    $view->assertSeeHtml('data-flux-icon');
    $view->assertSeeHtml('animate-spin text-zinc-400');
    $view->assertDontSeeHtml('data-flux-card');
    $view->assertDontSeeHtml('data-flux-badge');
});

it('renders the in-flight component with row variant and badge', function (): void {
    $view = $this->blade(
        '<x-ops.in-flight variant="row" :label="$label" :badgeLabel="$badgeLabel" :badgeColor="$badgeColor">Waiting...</x-ops.in-flight>',
        [
            'label' => 'Row With Badge',
            'badgeLabel' => 'Queued',
            'badgeColor' => 'zinc',
        ]
    );

    $view->assertSee('Row With Badge');
    $view->assertSee('Waiting...');
    $view->assertSeeHtml('data-flux-icon');
    $view->assertSeeHtml('animate-spin text-zinc-400');
    $view->assertDontSeeHtml('data-flux-card');
    $view->assertSeeHtml('data-flux-badge');
    $view->assertSeeHtml('bg-zinc-400/15');
    $view->assertSee('Queued');
});

it('renders the spin icon exactly once', function (): void {
    $view = $this->blade(
        '<x-ops.in-flight variant="card" :label="$label" :badgeLabel="$badgeLabel" :badgeColor="$badgeColor">Content</x-ops.in-flight>',
        [
            'label' => 'Test',
            'badgeLabel' => null,
            'badgeColor' => null,
        ]
    );

    $html = $view->__toString();
    $count = substr_count($html, 'data-flux-icon');
    expect($count)->toBe(1);
});

it('renders a progress bar when percent is non-null', function (): void {
    $view = $this->blade(
        '<x-ops.in-flight variant="card" :label="$label" :badgeLabel="$badgeLabel" :badgeColor="$badgeColor" :percent="$percent" :bytes-done="$bytesDone" :bytes-total="$bytesTotal">Slot content here</x-ops.in-flight>',
        [
            'label' => 'Test Operation',
            'badgeLabel' => null,
            'badgeColor' => null,
            'percent' => 50,
            'bytesDone' => 1024,
            'bytesTotal' => 2048,
        ]
    );

    $view->assertSeeHtml('data-flux-progress');
    $view->assertSeeHtml('data-test="ops-progress"');
    $view->assertSeeHtml('--flux-progress-percentage: 50%');
    $view->assertSeeHtml('role="progressbar"');
    $view->assertSeeHtml('aria-valuemin="0"');
    $view->assertSeeHtml('aria-valuemax="100"');
    $view->assertSeeHtml('aria-valuenow="50"');
    $view->assertSee('50%');
    $view->assertSee('1 KB');
    $view->assertSee('2 KB');
});

it('renders no progress bar when percent is null', function (): void {
    $view = $this->blade(
        '<x-ops.in-flight variant="card" :label="$label" :badgeLabel="$badgeLabel" :badgeColor="$badgeColor" :percent="$percent" :bytes-done="$bytesDone" :bytes-total="$bytesTotal">Slot content here</x-ops.in-flight>',
        [
            'label' => 'Test Operation',
            'badgeLabel' => null,
            'badgeColor' => null,
            'percent' => null,
            'bytesDone' => null,
            'bytesTotal' => null,
        ]
    );

    $view->assertDontSeeHtml('data-flux-progress');
    $view->assertDontSeeHtml('data-test="ops-progress"');
});
