<?php

use App\Enums\AuditAction;
use App\Enums\AuditResult;
use App\Enums\ServerConnectionStatus;
use App\Http\Requests\StoreServerRequest;
use App\Jobs\ServerDiscoveryJob;
use App\Livewire\Concerns\InteractsWithPublicKeyModal;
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

new #[Title('Add Server')] class extends Component {
    use InteractsWithPublicKeyModal;
    public string $name = '';
    public string $hostname = '';
    public int $ssh_port = 22;
    public string $ssh_user = '';
    public string $ssh_key_id = '';
    public string $preferred_backup_destination_id = '';

    public function mount(): void
    {
        // Auto-select the only active key so a fresh user (who gets a `default`
        // keypair at registration) doesn't have to pick manually. Multiple keys
        // leave it blank and force an explicit choice.
        $this->ssh_key_id = $this->activeKeys->count() === 1
            ? (string) $this->activeKeys->first()->id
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

    public function save(HostConnectionTester $tester, AuditLogger $audit): void
    {
        $this->authorize('create', Server::class);

        $validated = $this->validate(
            (new StoreServerRequest())->rules(),
            (new StoreServerRequest())->messages(),
        );

        // Convert empty string to null for nullable FK
        if (empty($validated['preferred_backup_destination_id'])) {
            $validated['preferred_backup_destination_id'] = null;
        }

        // Build a transient (unsaved) Server carrying the submitted credentials so
        // the connectivity check runs against exactly what the user typed. The row
        // is not persisted until connectivity is confirmed.
        $candidate = new Server($validated);

        $check = $tester->test($candidate);

        if (! $check->ok) {
            Flux::toast(variant: 'danger', text: $check->failedWithMessage());

            return;
        }

        // Probe + storage discovery are moved off the request cycle onto a
        // Horizon worker (the probe alone is 8 SSH round trips, discovery 4N+).
        // The row is created already marked CONNECTING, and the show page the
        // user lands on polls for progress until the job flips it to CONNECTED
        // or FAILED (build-order.md §1.7 — resolved to a queued job + loading
        // state; see ui-foundations.md "Add Server").
        $server = Server::create($validated + [
            'user_id' => Auth::id(),
            'connection_status' => ServerConnectionStatus::CONNECTING,
        ]);

        ServerDiscoveryJob::dispatch($server);

        $audit->record(
            AuditAction::SERVER_CREATE,
            AuditResult::SUCCESS,
            Server::class,
            $server->id,
            $server->name
        );

        Flux::toast(variant: 'success', text: __('Server connection works. Scanning its storage in the background.'));

        $this->redirectRoute('servers.show', ['server' => $server], navigate: true);
    }
};
?>

<section class="w-full">
    <flux:breadcrumbs class="mb-4">
        <flux:breadcrumbs.item :href="route('servers.index')" wire:navigate>{{ __('Servers') }}</flux:breadcrumbs.item>
        <flux:breadcrumbs.item>{{ __('Add Server') }}</flux:breadcrumbs.item>
    </flux:breadcrumbs>

    <flux:heading level="1" class="mb-2">{{ __('Add Server') }}</flux:heading>
    <flux:subheading>{{ __('Connect to a host to discover its storage') }}</flux:subheading>

    <form wire:submit="save" class="mt-8 w-full max-w-2xl space-y-6">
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
            <flux:button variant="primary" type="submit" loading="save" data-test="add-server-submit">
                {{ __('Connect & Save') }}
            </flux:button>

            <flux:link :href="route('servers.index')" wire:navigate>{{ __('Cancel') }}</flux:link>
        </div>
    </form>

    <x-view-public-key-modal :viewingKeyId="$viewingKeyId" :showViewModal="$showViewModal" :keys="$this->activeKeys" />
</section>
