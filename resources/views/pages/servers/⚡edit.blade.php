<?php

use App\Enums\AuditAction;
use App\Enums\AuditResult;
use App\Http\Requests\UpdateServerRequest;
use App\Models\BackupDestination;
use App\Models\Server;
use App\Models\User;
use App\Models\UserSshKey;
use App\Services\AuditLogger;
use App\Services\HostConnectionTester;
use Flux\Flux;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Title('Edit Server')] class extends Component {
    public Server $server;

    public string $name = '';
    public string $hostname = '';
    public int $ssh_port = 22;
    public string $ssh_user = '';
    public string $ssh_key_id = '';
    public string $preferred_backup_destination_id = '';

    public ?int $viewingKeyId = null;

    public bool $showViewModal = false;

    public function mount(Server $server): void
    {
        $this->authorize('update', $server);

        $this->server = $server;
        $this->name = $server->name;
        $this->hostname = $server->hostname;
        $this->ssh_port = $server->ssh_port;
        $this->ssh_user = $server->ssh_user;
        $this->ssh_key_id = $server->ssh_key_id !== null
            ? (string) $server->ssh_key_id
            : '';
        $this->preferred_backup_destination_id = $server->preferred_backup_destination_id !== null
            ? (string) $server->preferred_backup_destination_id
            : '';
    }

    /**
     * The currently authenticated user's active keypairs, newest first.
     *
     * @return Collection<int, UserSshKey>
     */
    #[Computed]
    public function activeKeys(): Collection
    {
        /** @var User $user */
        $user = Auth::user();

        return $user->sshKeys()
            ->where('is_active', true)
            ->orderByDesc('id')
            ->get();
    }

    /**
     * The currently authenticated user's backup destinations.
     *
     * @return Collection<int, BackupDestination>
     */
    #[Computed]
    public function userDestinations(): Collection
    {
        /** @var User $user */
        $user = Auth::user();

        return $user->backupDestinations()->orderBy('name')->get();
    }

    /**
     * Open the public-key viewer for the currently selected key.
     */
    public function viewPublic(): void
    {
        $key = $this->activeKeys->firstWhere('id', (int) $this->ssh_key_id);

        if ($key === null) {
            return;
        }

        $this->authorize('view', $key);

        $this->viewingKeyId = $key->id;
        $this->showViewModal = true;
    }

    /**
     * Reset the public-key viewer state when the modal closes.
     */
    public function closeViewModal(): void
    {
        $this->showViewModal = false;
        $this->viewingKeyId = null;
    }

    public function update(HostConnectionTester $tester, AuditLogger $audit): void
    {
        $this->authorize('update', $this->server);

        $validated = $this->validate(
            (new UpdateServerRequest())->rules(),
            (new UpdateServerRequest())->messages(),
        );

        // Convert empty string to null for nullable FK
        if (empty($validated['preferred_backup_destination_id'])) {
            $validated['preferred_backup_destination_id'] = null;
        }

        // Re-run the connectivity check only when a connection-affecting field
        // changed. A rename alone must not require the host to be reachable,
        // and an unchanged key must not trigger a redundant SSH round trip.
        // When credentials/endpoint do change, the same "no save unless
        // reachable" rule from create applies, so a typo doesn't silently break
        // the next scheduled probe. The key is compared by ssh_key_id, so
        // switching to a different key (rotation) re-checks.
        $credentialsChanged = $this->server->hostname !== $this->hostname
            || $this->server->ssh_port !== $this->ssh_port
            || $this->server->ssh_user !== $this->ssh_user
            || $this->server->ssh_key_id !== (int) $this->ssh_key_id;

        if ($credentialsChanged) {
            $check = $tester->test(new Server($validated));

            if (! $check->ok) {
                Flux::toast(variant: 'danger', text: $check->failedWithMessage());

                return;
            }
        }

        $this->server->fill($validated);
        $this->server->save();

        $audit->record(
            AuditAction::SERVER_UPDATE,
            AuditResult::SUCCESS,
            Server::class,
            $this->server->id,
            $this->server->name
        );

        Flux::toast(variant: 'success', text: __('Server updated.'));

        $this->redirectRoute('servers.show', ['server' => $this->server], navigate: true);
    }
};
?>

<section class="w-full">
    <flux:breadcrumbs class="mb-4">
        <flux:breadcrumbs.item :href="route('servers.index')" wire:navigate>{{ __('Servers') }}</flux:breadcrumbs.item>
        <flux:breadcrumbs.item :href="route('servers.show', $server)" wire:navigate>{{ $server->name }}</flux:breadcrumbs.item>
        <flux:breadcrumbs.item>{{ __('Edit') }}</flux:breadcrumbs.item>
    </flux:breadcrumbs>

    <flux:heading level="1" class="mb-2">{{ __('Edit Server') }}</flux:heading>
    <flux:subheading>{{ __('Update this host\'s connection details') }}</flux:subheading>

    <form wire:submit="update" class="mt-8 w-full max-w-2xl space-y-6">
        <flux:input wire:model="name" :label="__('Name')" type="text" required data-test="server-name" />

        <flux:input wire:model="hostname" :label="__('Hostname')" type="text" required autocomplete="off" data-test="server-hostname" />

        <div class="grid gap-6 sm:grid-cols-2">
            <flux:input wire:model="ssh_port" :label="__('SSH Port')" type="number" min="1" max="65535" required data-test="server-port" />
            <flux:input wire:model="ssh_user" :label="__('SSH User')" type="text" required autocomplete="off" data-test="server-user" />
        </div>

        <flux:select wire:model="ssh_key_id" :label="__('SSH Key')" required data-test="server-key">
            @forelse ($this->activeKeys as $key)
                <flux:select.option value="{{ $key->id }}" data-test="server-key-option">
                    {{ $key->label }} ({{ $key->key_fingerprint }})
                </flux:select.option>
            @empty
                <flux:select.option value="">No keys available</flux:select.option>
            @endforelse
        </flux:select>

        @php
            $selectedKey = $this->activeKeys->firstWhere('id', (int) $this->ssh_key_id);
        @endphp
        @if ($selectedKey !== null)
            <flux:button
                variant="ghost"
                size="sm"
                type="button"
                wire:click="viewPublic"
                data-test="view-public-key"
                class="mt-2"
            >
                {{ __('View public key') }}
            </flux:button>
        @endif

        <flux:text>
            {{ __('Your public key will be used to authenticate. Ensure it is added to the target server\'s authorized_keys.') }}
        </flux:text>

        <flux:select wire:model="preferred_backup_destination_id" :label="__('Preferred Backup Destination')" data-test="server-preferred-destination">
            <flux:select.option value="">{{ __('— none —') }}</flux:select.option>
            @forelse ($this->userDestinations as $destination)
                <flux:select.option value="{{ $destination->id }}" data-test="server-destination-option">
                    {{ $destination->name }} ({{ $destination->driver }})
                </flux:select.option>
            @empty
                <flux:select.option value="">{{ __('No destinations configured') }}</flux:select.option>
            @endforelse
        </flux:select>

        <flux:text>
            {{ __('Used by the daily scheduled backup. Only your own destinations are shown.') }}
        </flux:text>

        <div class="flex items-center gap-4">
            <flux:button variant="primary" type="submit" loading="update" data-test="update-server-submit">
                {{ __('Save') }}
            </flux:button>

            <flux:link :href="route('servers.show', $server)" wire:navigate>{{ __('Cancel') }}</flux:link>
        </div>
    </form>

    <flux:modal name="view-public-key" class="max-w-2xl" wire:model="showViewModal" @close="closeViewModal">
        @if ($viewingKeyId !== null && ($viewingKey = $this->activeKeys->firstWhere('id', $viewingKeyId)))
            <div class="space-y-4">
                <div>
                    <flux:heading size="lg">{{ __('Public key') }} — {{ $viewingKey->label }}</flux:heading>
                    <flux:subheading>{{ __('Add this to ~/.ssh/authorized_keys on each target server.') }}</flux:subheading>
                </div>

                <div class="flex items-start gap-2">
                    <flux:text class="w-full flex-1 select-all break-all rounded-lg bg-zinc-50 p-3 font-mono text-sm ring-1 ring-zinc-200 dark:bg-zinc-900 dark:ring-zinc-800" data-test="viewed-public-key">
                        {{ $viewingKey->public_key }}
                    </flux:text>

                    <flux:button
                        variant="outline"
                        size="sm"
                        x-data="{ copied: false }"
                        x-on:click="navigator.clipboard?.writeText(@js($viewingKey->public_key)); copied = true"
                        data-test="copy-viewed-key"
                    >
                        <flux:icon.clipboard-document variant="mini" x-show="!copied" class="size-4" />
                        <flux:icon.clipboard-document-check variant="mini" x-show="copied" class="size-4 text-green-600" />
                        <span x-text="copied ? @js(__('Copied')) : @js(__('Copy'))">{{ __('Copy') }}</span>
                    </flux:button>
                </div>

                <div class="flex justify-end">
                    <flux:modal.close>
                        <flux:button variant="filled">{{ __('Close') }}</flux:button>
                    </flux:modal.close>
                </div>
            </div>
        @endif
    </flux:modal>
</section>
