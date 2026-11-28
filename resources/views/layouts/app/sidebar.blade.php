<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}" class="dark">

<head>
    @include('partials.head')
</head>

<body class="min-h-screen bg-white dark:bg-midnight-navy">
    <div class="flex min-h-screen">
    <flux:sidebar sticky collapsible="mobile" class="border-e border-mist bg-cloud-gray dark:bg-midnight-navy print:hidden">
        <flux:sidebar.header>
            <x-app-logo :sidebar="true" href="{{ route('dashboard') }}" wire:navigate />
            <flux:sidebar.collapse class="lg:hidden" />
        </flux:sidebar.header>

        <flux:sidebar.nav>
            <flux:sidebar.group :heading="__('Platform')" class="grid">
                <flux:sidebar.item icon="home" :href="route('dashboard')" :current="request()->routeIs('dashboard')" wire:navigate>
                    {{ __('Dashboard') }}
                </flux:sidebar.item>

                <flux:sidebar.item icon="clock" :href="route('activity.index')" :current="request()->routeIs('activity.index')" wire:navigate>
                    {{ __('Activity') }}
                </flux:sidebar.item>
            </flux:sidebar.group>

            <flux:sidebar.group :heading="__('Manage')" class="grid">
                <flux:sidebar.item icon="server-stack" :href="route('servers.index')" :current="request()->routeIs('servers.index')" wire:navigate>
                    {{ __('Servers') }}
                </flux:sidebar.item>

                <flux:sidebar.item icon="magnifying-glass" :href="route('classifications.index')" :current="request()->routeIs('classifications.index')" wire:navigate>
                    {{ __('Classifications') }}
                </flux:sidebar.item>

                <flux:sidebar.item icon="chart-bar" :href="route('metrics.index')" :current="request()->routeIs('metrics.index')" wire:navigate>
                    {{ __('Metrics') }}
                </flux:sidebar.item>

                <flux:sidebar.item icon="bell" :href="route('alerts.index')" :current="request()->routeIs('alerts.index')" wire:navigate>
                    {{ __('Alerts') }}
                </flux:sidebar.item>

                <flux:sidebar.item icon="archive-box" :href="route('plans.index')" :current="request()->routeIs('plans.index')" wire:navigate>
                    {{ __('Backup Plans') }}
                </flux:sidebar.item>

                <flux:sidebar.item icon="archive-box" :href="route('backups.destinations')" :current="request()->routeIs('backups.destinations')" wire:navigate>
                    {{ __('Backup Destinations') }}
                </flux:sidebar.item>

                <flux:sidebar.item icon="arrow-down-tray" :href="route('restores.create')" :current="request()->routeIs('restores.create')" wire:navigate>
                    {{ __('Restore') }}
                </flux:sidebar.item>

                <flux:sidebar.item icon="cog-6-tooth" :href="route('profile.edit')" :current="request()->routeIs('profile.edit')" wire:navigate>
                    {{ __('Settings') }}
                </flux:sidebar.item>

                <flux:sidebar.item icon="key" :href="route('ssh-keys.index')" :current="request()->routeIs('ssh-keys.index')" wire:navigate>
                    {{ __('SSH Keys') }}
                </flux:sidebar.item>
            </flux:sidebar.group>
        </flux:sidebar.nav>

        <flux:spacer />

        <div data-test="app-version" class="px-2 pb-2 text-xs text-zinc-400 dark:text-zinc-500">
            {{ __('Version:') }} <span class="font-mono">{{ \App\Support\Version::display(config('app.version')) }}</span>
        </div>
    </flux:sidebar>

        <div class="flex min-h-0 flex-1 flex-col bg-white dark:bg-midnight-navy">
            <x-top-bar />

            {{ $slot }}
        </div>
    </div>

    @persist('toast')
        <flux:toast.group>
            <flux:toast />
        </flux:toast.group>
    @endpersist

    @fluxScripts
</body>

</html>
