<?php

use App\Enums\ProxmoxGuestType;
use App\Models\HostFact;
use App\Models\Server;
use App\Models\StorageItem;
use App\Services\ConnectionProbe;
use App\Services\StorageDiscoveryService;
use Flux\Flux;
use Illuminate\Support\Collection;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Title('Server')] class extends Component {
    public Server $server;

    public function mount(Server $server): void
    {
        $this->authorize('view', $server);

        $this->server = $server;
    }

    /**
     * The server's most recent probe facts, if any.
     */
    #[Computed]
    public function hostFact(): ?HostFact
    {
        return $this->server->hostFacts()->latest('probed_at')->first();
    }

    /**
     * The server's discovered storage items, with the mounting application.
     *
     * Raw discovery facts only — no classification surface in this phase.
     *
     * @return Collection<int, StorageItem>
     */
    #[Computed]
    public function storageItems(): Collection
    {
        return $this->server->storageItems()
            ->with('application')
            ->orderBy('mount_path')
            ->get();
    }

    /**
     * Re-run connection probe + storage discovery on demand (item 5).
     *
     * Mutates the server's HostFact and StorageItem rows, so it authorizes
     * `update` rather than `view. Both services disconnect their own session
     * at the end of the batch.
     */
    public function reScan(
        ConnectionProbe $probe,
        StorageDiscoveryService $discovery,
    ): void {
        $this->authorize('update', $this->server);

        try {
            $probe->probe($this->server);
            $discovery->discover($this->server);

            Flux::toast(variant: 'success', text: __('Server re-scanned.'));
        } catch (\App\Exceptions\ConnectionException) {
            Flux::toast(variant: 'danger', text: __('Could not connect to the host during re-scan.'));
        } catch (\App\Exceptions\AuthenticationException) {
            Flux::toast(variant: 'danger', text: __('SSH authentication failed during re-scan.'));
        } catch (\App\Exceptions\TimeoutException) {
            Flux::toast(variant: 'danger', text: __('Connecting to the host timed out during re-scan.'));
        }

        unset($this->hostFact, $this->storageItems);
    }

    /**
     * Delete the server, cascading through everything it owns (item 6).
     *
     * The destructive action is defended by the confirmation modal in the view
     * plus this explicit authorize gate.
     */
    public function deleteServer(): void
    {
        $this->authorize('delete', $this->server);

        $this->server->delete();

        Flux::toast(variant: 'success', text: __('Server deleted.'));

        $this->redirectRoute('servers.index', navigate: true);
    }
};
?>

<section class="w-full">
    <flux:breadcrumbs class="mb-4">
        <flux:breadcrumbs.item :href="route('servers.index')" wire:navigate>{{ __('Servers') }}</flux:breadcrumbs.item>
        <flux:breadcrumbs.item>{{ $server->name }}</flux:breadcrumbs.item>
    </flux:breadcrumbs>

    <div class="flex items-start justify-between gap-4">
        <div>
            <div class="flex items-center gap-3">
                <flux:heading level="1">{{ $server->name }}</flux:heading>
                @if ($this->hostFact?->is_proxmox_guest && $this->hostFact->proxmox_guest_type === ProxmoxGuestType::VM)
                    <flux:badge color="indigo">{{ __('Proxmox VM') }}</flux:badge>
                @elseif ($this->hostFact?->is_proxmox_guest && $this->hostFact->proxmox_guest_type === ProxmoxGuestType::LXC)
                    <flux:badge color="indigo">{{ __('Proxmox LXC') }}</flux:badge>
                @endif
            </div>
            <flux:subheading>{{ $server->hostname }}:{{ $server->ssh_port }} ({{ $server->ssh_user }})</flux:subheading>
        </div>

        <div class="flex items-center gap-2">
            <flux:button wire:click="reScan" variant="primary" loading="reScan" data-test="re-scan">
                <flux:icon.arrow-path variant="mini" />
                {{ __('Re-scan') }}
            </flux:button>

            <flux:button :href="route('servers.edit', $server)" variant="outline" wire:navigate data-test="edit-server">
                {{ __('Edit') }}
            </flux:button>

            <flux:modal.trigger name="confirm-server-delete">
                <flux:button variant="danger" data-test="delete-server-trigger">
                    <flux:icon.trash variant="mini" />
                    {{ __('Delete') }}
                </flux:button>
            </flux:modal.trigger>
        </div>
    </div>

    @if ($this->hostFact)
        <div class="mt-8">
            <flux:heading level="2" class="mb-3">{{ __('Host facts') }}</flux:heading>

            <div class="grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
                <flux:card class="p-4">
                    <flux:text class="text-xs uppercase tracking-wide text-zinc-400">{{ __('OS') }}</flux:text>
                    <flux:heading level="3" class="mt-1">{{ $this->hostFact->os ?? __('Unknown') }}</flux:heading>
                </flux:card>
                <flux:card class="p-4">
                    <flux:text class="text-xs uppercase tracking-wide text-zinc-400">{{ __('Kernel') }}</flux:text>
                    <flux:heading level="3" class="mt-1 truncate">{{ $this->hostFact->kernel ?? __('Unknown') }}</flux:heading>
                </flux:card>
                <flux:card class="p-4">
                    <flux:text class="text-xs uppercase tracking-wide text-zinc-400">{{ __('Docker version') }}</flux:text>
                    <flux:heading level="3" class="mt-1">{{ $this->hostFact->docker_version ?? __('Unknown') }}</flux:heading>
                </flux:card>
                <flux:card class="p-4">
                    <flux:text class="text-xs uppercase tracking-wide text-zinc-400">{{ __('Last probed') }}</flux:text>
                    <flux:heading level="3" class="mt-1">{{ $this->hostFact->probed_at?->diffForHumans() ?? __('Never') }}</flux:heading>
                </flux:card>
            </div>

            <div class="mt-6 overflow-hidden rounded-xl px-4 ring-1 ring-zinc-800/10 dark:ring-white/20">
                <flux:table>
                    <flux:table.columns>
                        <flux:table.column>{{ __('Disk layout') }}</flux:table.column>
                        <flux:table.column>{{ __('Mount') }}</flux:table.column>
                        <flux:table.column align="end">{{ __('Size') }}</flux:table.column>
                        <flux:table.column align="end">{{ __('Used') }}</flux:table.column>
                        <flux:table.column align="end">{{ __('Avail') }}</flux:table.column>
                        <flux:table.column align="end">{{ __('Use %') }}</flux:table.column>
                    </flux:table.columns>

                    <flux:table.rows>
                        @forelse (($this->hostFact->disk_layout['df'] ?? []) as $row)
                            <flux:table.row>
                                <flux:table.cell>{{ $row['filesystem'] ?? '' }}</flux:table.cell>
                                <flux:table.cell>{{ $row['mounted_on'] ?? '' }}</flux:table.cell>
                                <flux:table.cell align="end">{{ $row['size'] ?? '' }}</flux:table.cell>
                                <flux:table.cell align="end">{{ $row['used'] ?? '' }}</flux:table.cell>
                                <flux:table.cell align="end">{{ $row['avail'] ?? '' }}</flux:table.cell>
                                <flux:table.cell align="end">{{ $row['use_percent'] ?? '' }}</flux:table.cell>
                            </flux:table.row>
                        @empty
                            <flux:table.row>
                                <flux:table.cell colspan="6">{{ __('No disk layout facts recorded.') }}</flux:table.cell>
                            </flux:table.row>
                        @endforelse
                    </flux:table.rows>
                </flux:table>
            </div>
        </div>
    @else
        <flux:callout variant="info" icon="information-circle" class="mt-8">
            {{ __('This server has not been probed yet. Run a scan to discover its host facts and storage.') }}
        </flux:callout>
    @endif

    <div class="mt-10">
        <flux:heading level="2" class="mb-3">{{ __('Storage') }}</flux:heading>

        <div class="overflow-hidden rounded-xl px-4 ring-1 ring-zinc-800/10 dark:ring-white/20">
            <flux:table>
                <flux:table.columns>
                    <flux:table.column>{{ __('Application') }}</flux:table.column>
                    <flux:table.column>{{ __('Mount path') }}</flux:table.column>
                    <flux:table.column>{{ __('Name') }}</flux:table.column>
                    <flux:table.column align="end">{{ __('Size') }}</flux:table.column>
                    <flux:table.column>{{ __('Type') }}</flux:table.column>
                </flux:table.columns>

                <flux:table.rows>
                    @forelse ($this->storageItems as $item)
                        <flux:table.row :key="$item->id">
                            <flux:table.cell>{{ $item->application?->name ?? '—' }}</flux:table.cell>
                            <flux:table.cell>{{ $item->mount_path }}</flux:table.cell>
                            <flux:table.cell>{{ $item->name }}</flux:table.cell>
                            <flux:table.cell align="end">
                                @if ($item->size_bytes !== null)
                                    {{ \App\Support\ByteSize::from($item->size_bytes)->toNullableHuman() }}
                                @elseif ($item->size_unresolved_reason !== null)
                                    <span class="inline-flex items-center gap-1.5">
                                        <span class="text-zinc-400">—</span>
                                        <flux:badge :color="$item->size_unresolved_reason->badgeColor()" size="sm">
                                            {{ $item->size_unresolved_reason->label() }}
                                        </flux:badge>
                                    </span>
                                @else
                                    <span class="text-zinc-400">—</span>
                                @endif
                            </flux:table.cell>
                            <flux:table.cell>
                                @if ($item->is_stale)
                                    <flux:badge color="amber">{{ __('Stale') }}</flux:badge>
                                @elseif ($item->is_tmpfs)
                                    <flux:badge color="zinc">{{ __('tmpfs') }}</flux:badge>
                                @else
                                    <flux:badge color="blue">{{ __('Volume') }}</flux:badge>
                                @endif
                            </flux:table.cell>
                        </flux:table.row>
                    @empty
                        <flux:table.row>
                            <flux:table.cell colspan="5">{{ __('No storage items discovered yet.') }}</flux:table.cell>
                        </flux:table.row>
                    @endforelse
                </flux:table.rows>
            </flux:table>
        </div>
    </div>

    <flux:modal name="confirm-server-delete" class="max-w-lg">
        <form wire:submit="deleteServer" class="space-y-6">
            <div>
                <flux:heading size="lg">{{ __('Delete this server?') }}</flux:heading>

                <flux:subheading>
                    {{ __('This permanently deletes the server and everything it owns — host facts, applications, storage items, classifications, plans, backups, restores, verification runs, recovery scores, and advisories. This cannot be undone.') }}
                </flux:subheading>
            </div>

            <div class="flex justify-end space-x-2 rtl:space-x-reverse">
                <flux:modal.close>
                    <flux:button variant="filled">{{ __('Cancel') }}</flux:button>
                </flux:modal.close>

                <flux:button variant="danger" type="submit" data-test="confirm-delete-server">
                    {{ __('Delete server') }}
                </flux:button>
            </div>
        </form>
    </flux:modal>
</section>
