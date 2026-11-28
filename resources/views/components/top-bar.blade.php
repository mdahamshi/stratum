<div data-test="top-bar" class="flex items-center gap-3 border-b border-zinc-200 bg-white px-4 py-2 dark:border-zinc-700 dark:bg-midnight-navy [grid-area:header] print:hidden">
    <flux:sidebar.toggle class="lg:hidden" icon="bars-2" inset="left" />

    @php
        $crumbs = \App\Support\Breadcrumbs::resolve(request()->route());
    @endphp

    <flux:breadcrumbs>
        @foreach ($crumbs as $crumb)
            @if ($crumb->url)
                <flux:breadcrumbs.item :href="$crumb->url" wire:navigate>{{ $crumb->label }}</flux:breadcrumbs.item>
            @else
                <flux:breadcrumbs.item aria-current="page">{{ $crumb->label }}</flux:breadcrumbs.item>
            @endif
        @endforeach
    </flux:breadcrumbs>

    <flux:spacer />

    <div class="ml-auto flex items-center gap-3">
        <livewire:alerts.bell-indicator />

        <flux:dropdown position="bottom" align="end">
            <flux:button square size="sm" variant="ghost" aria-label="Theme" data-test="theme-toggle">
                <flux:icon.sun x-show="!$flux.dark" variant="mini" class="size-5" />
                <flux:icon.moon x-show="$flux.dark" variant="mini" class="size-5" />
            </flux:button>

            <flux:menu>
                <flux:menu.radio.group x-model="$flux.appearance">
                    <flux:menu.radio value="system" icon="computer-desktop">{{ __('System') }}</flux:menu.radio>
                    <flux:menu.radio value="light" icon="sun">{{ __('Light') }}</flux:menu.radio>
                    <flux:menu.radio value="dark" icon="moon">{{ __('Dark') }}</flux:menu.radio>
                </flux:menu.radio.group>
            </flux:menu>
        </flux:dropdown>

        <x-desktop-user-menu />
    </div>
</div>
