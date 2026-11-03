<?php

it('renders the default table scroll wrapper', function (): void {
    $view = $this->blade(
        '<x-table-scroll :label="__(\'Plans\')"><table class="min-w-[64rem]"></table></x-table-scroll>'
    );

    $html = $view->__toString();

    expect($html)->toContain('overflow-x-auto');
    expect($html)->toContain('rounded-xl');
    expect($html)->toContain('focus-visible:ring-2');
    expect($html)->toContain('tabindex="0"');
    expect($html)->toContain('role="region"');
    expect($html)->toContain('aria-label="Plans"');
    expect($html)->toContain('min-w-[64rem]');
});

it('renders the nested and poll variants', function (): void {
    $view = $this->blade(
        '<x-table-scroll :label="__(\'Plans\')" variant="nested" :poll="true"><table></table></x-table-scroll>'
    );

    $html = $view->__toString();

    expect($html)->toContain('rounded-lg');
    expect($html)->toContain('ring-zinc-200');
    expect($html)->toContain('wire:poll.3s');
});
