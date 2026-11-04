<?php

it('renders a labelled default row action', function (): void {
    $view = $this->blade(
        '<x-row-action icon="eye" data-test="sample">View</x-row-action>'
    );

    $html = $view->__toString();

    assertElementHasClass($html, 'sample', 'row-action');
    expect($html)->toContain('h-8');
    expect($html)->toContain('border-zinc-200');
    expect($html)->toContain('View');
});

it('renders a danger row action plus caller class', function (): void {
    $view = $this->blade(
        '<x-row-action danger class="shrink-0" data-test="sample">Delete</x-row-action>'
    );

    $html = $view->__toString();

    assertElementHasClass($html, 'sample', 'row-action-danger');
    assertElementHasClass($html, 'sample', 'shrink-0');
});

it('renders an icon-only row action', function (): void {
    $view = $this->blade(
        '<x-row-action danger square icon="trash" icon:variant="outline" data-test="sample" aria-label="Delete passkey" title="Delete passkey" />'
    );

    $html = $view->__toString();

    assertElementHasClass($html, 'sample', 'row-action-danger');
    assertElementHasClass($html, 'sample', 'w-8');
    expect($html)->toContain('aria-label="Delete passkey"');
    expect($html)->toContain('title="Delete passkey"');
});

it('passes through attributes', function (): void {
    $view = $this->blade(
        '<x-row-action href="/target" wire:click="doThing" data-test="sample">Go</x-row-action>'
    );

    $html = $view->__toString();

    expect($html)->toContain('<a');
    expect($html)->toContain('href="/target"');
    expect($html)->toContain('wire:click="doThing"');
});
