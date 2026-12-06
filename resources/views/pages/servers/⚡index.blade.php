<?php

use App\Enums\ProxmoxGuestType;
use App\Models\Server;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Component;
use Illuminate\Support\Collection;

new #[Title('Servers')] class extends Component {
    /**
     * The authenticated user's servers, each with its latest probe facts.
     *
     * The query is scoped to the owning user (so another user's servers are
     * never even fetched) and each row is individually authorized below — both
     * defences are applied, per docs/ui-foundations.md §Authorization.
     *
     * @return Collection<int, Server>
     */
    #[Computed]
    public function servers(): Collection
    {
        return Server::query()
            ->where('user_id', Auth::id())
            ->with(['hostFacts' => fn($q) => $q->latest('probed_at')])
            ->orderBy('name')
            ->get()
            ->each(function (Server $server): void {
                $this->authorize('view', $server);
            });
    }
};
?>

<section class="w-full">
    <div class="flex flex-col gap-3 items-start sm:flex-row sm:items-center sm:justify-between">
        <div>
            <flux:heading level="1" class="mb-2">{{ __('Servers') }}</flux:heading>
            <flux:subheading>{{ __('Guard the hosts you back up and recover') }}</flux:subheading>
        </div>

        <flux:button :href="route('servers.create')" variant="primary" wire:navigate data-test="add-server">
            <flux:icon.plus variant="mini" />
            {{ __('Add Server') }}
        </flux:button>
    </div>

    @if ($this->servers->isEmpty())
        <div class="mt-8 flex flex-col items-center justify-center rounded-xl border border-dashed border-zinc-300 px-6 py-16 text-center dark:border-zinc-700">
            <flux:icon.server-stack variant="solid" class="size-10 text-zinc-400 dark:text-zinc-500" />

            <flux:heading level="2" class="mt-4">{{ __('No servers yet') }}</flux:heading>

            <flux:text class="mt-2 max-w-sm">
                {{ __('Add your first server to start classifying its storage, planning backups, and verifying recovery.') }}
            </flux:text>

            <flux:button :href="route('servers.create')" variant="primary" class="mt-6" wire:navigate data-test="add-first-server">
                <flux:icon.plus variant="mini" />
                {{ __('Add your first server') }}
            </flux:button>
        </div>
    @else
        <x-table-scroll class="mt-8" :label="__('Servers')">
            <flux:table class="min-w-[48rem] lg:min-w-full">
                <flux:table.columns>
                    <flux:table.column>{{ __('Name') }}</flux:table.column>
                    <flux:table.column>{{ __('Hostname') }}</flux:table.column>
                    <flux:table.column>{{ __('Environment') }}</flux:table.column>
                    <flux:table.column>{{ __('Last probed') }}</flux:table.column>
                    <flux:table.column align="end" sticky class="bg-white dark:bg-midnight-navy">{{ __('Actions') }}</flux:table.column>
                </flux:table.columns>

                <flux:table.rows>
                    @foreach ($this->servers as $server)
                        <flux:table.row :key="$server->id">
                            <flux:table.cell variant="strong">
                                <flux:link :href="route('servers.show', $server)" wire:navigate>{{ $server->name }}
                                </flux:link>
                            </flux:table.cell>

                            <flux:table.cell>{{ $server->hostname }}</flux:table.cell>

                            <flux:table.cell>
                                @php
                                    $fact = $server->hostFacts->first();
                                @endphp
                                @if ($fact?->is_proxmox_guest && $fact->proxmox_guest_type === ProxmoxGuestType::VM)
                                    <flux:badge color="indigo">{{ __('Proxmox VM') }}</flux:badge>
                                @elseif ($fact?->is_proxmox_guest && $fact->proxmox_guest_type === ProxmoxGuestType::LXC)
                                    <flux:badge color="indigo">{{ __('Proxmox LXC') }}</flux:badge>
                                @else
                                    <flux:badge color="zinc">{{ __('Bare metal') }}</flux:badge>
                                @endif
                            </flux:table.cell>

                            <flux:table.cell>
                                @if ($fact?->probed_at)
                                    {{ $fact->probed_at->diffForHumans() }}
                                @else
                                    <flux:badge color="amber">{{ __('Not probed') }}</flux:badge>
                                @endif
                            </flux:table.cell>

                            <flux:table.cell align="end" sticky class="bg-white dark:bg-midnight-navy">
                                <div class="flex items-center justify-end gap-2">
                                    <x-row-action icon="eye" :href="route('servers.show', $server)" wire:navigate data-test="view-server-{{ $server->id }}">
                                        {{ __('View') }}
                                    </x-row-action>
                                </div>
                            </flux:table.cell>
                        </flux:table.row>
                    @endforeach
                </flux:table.rows>
            </flux:table>
        </x-table-scroll>
    @endif
</section>
