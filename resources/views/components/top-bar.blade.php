<div data-test="top-bar" class="flex items-center gap-3 border-b border-zinc-200 bg-white px-4 py-2 dark:border-zinc-700 dark:bg-midnight-navy">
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

    <x-desktop-user-menu />
</div>
