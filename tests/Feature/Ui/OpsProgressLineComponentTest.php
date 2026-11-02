<?php

it('renders the progress line fill at the given percent', function (): void {
    $view = $this->blade(
        '<x-ops.progress-line :percent="$percent" :bytes-done="$bytesDone" :bytes-total="$bytesTotal" />',
        [
            'percent' => 80,
            'bytesDone' => 3489660928, // 3.25 GB-ish
            'bytesTotal' => 4325376000,
        ]
    );

    $html = $view->__toString();

    expect($html)->toContain('data-test="ops-progress"');
    expect($html)->toContain('role="progressbar"');
    expect($html)->toContain('aria-valuenow="80"');
    expect($html)->toContain('width: 80%');
    expect($html)->toContain('80%');
    // fill must not carry the element default 0 width
    expect($html)->not->toContain('width: 0%');
});

it('renders no progress bar when percent is null', function (): void {
    $view = $this->blade(
        '<x-ops.progress-line :percent="$percent" :bytes-done="$bytesDone" :bytes-total="$bytesTotal" />',
        [
            'percent' => null,
            'bytesDone' => null,
            'bytesTotal' => null,
        ]
    );

    $view->assertDontSeeHtml('data-test="ops-progress"');
});
