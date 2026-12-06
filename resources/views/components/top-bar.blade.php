<div data-test="top-bar" class="flex items-center gap-3 border-b border-zinc-200 bg-white px-4 py-2 dark:border-zinc-700 dark:bg-midnight-navy [grid-area:header] print:hidden">
    <flux:sidebar.toggle class="lg:hidden" icon="bars-2" inset="left" />

    @php
        $crumbs = \App\Support\Breadcrumbs::resolve(request()->route());
    @endphp

    <flux:breadcrumbs class="min-w-0 [&>*]:min-w-0 [&>*>a]:min-w-0 [&>*>a]:truncate [&>*>div]:min-w-0 [&>*>div]:truncate">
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
                <flux:icon.sun variant="mini" class="size-5 dark:hidden" />
                <flux:icon.moon variant="mini" class="size-5 hidden dark:block" />
            </flux:button>

            <flux:menu>
                <flux:menu.item as="button" icon="computer-desktop" class="w-full cursor-pointer" onclick="window.Flux.appearance = 'system'">
                    {{ __('System') }}
                    <flux:icon.check variant="mini" class="theme-check-system ms-auto" />
                </flux:menu.item>
                <flux:menu.item as="button" icon="sun" class="w-full cursor-pointer" onclick="window.Flux.appearance = 'light'">
                    {{ __('Light') }}
                    <flux:icon.check variant="mini" class="theme-check-light ms-auto" />
                </flux:menu.item>
                <flux:menu.item as="button" icon="moon" class="w-full cursor-pointer" onclick="window.Flux.appearance = 'dark'">
                    {{ __('Dark') }}
                    <flux:icon.check variant="mini" class="theme-check-dark ms-auto" />
                </flux:menu.item>
            </flux:menu>
        </flux:dropdown>

        <x-desktop-user-menu />
    </div>
</div>
