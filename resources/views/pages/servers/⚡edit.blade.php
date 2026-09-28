<?php

use App\Enums\AuditAction;
use App\Enums\AuditResult;
use App\Enums\BackupDriver;
use App\Http\Requests\UpdateServerRequest;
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

new #[Title('Edit Server')] class extends Component {
    use InteractsWithPublicKeyModal;
    public Server $server;

    public string $name = '';
    public string $hostname = '';
    public int $ssh_port = 22;
    public string $ssh_user = '';
    public string $ssh_key_id = '';
    public string $preferred_backup_destination_id = '';
    public bool $showAddDestinationModal = false;

    // Add-new-destination modal state. The modal reuses
    // `pages.backups.partials.destination-form`, whose inputs bind to `name`,
    // `driver`, … — the same `name` this form uses for the server name.
    // `stashedServerName` holds the typed server name while the modal owns
    // `name`, and it is restored on store/close so the server form never
    // loses what the user typed.
    public string $stashedServerName = '';
    public string $driver = 's3';
    public string $endpoint = '';
    public string $bucket = '';
    public string $region = '';
    public string $accessKey = '';
    public string $secretKey = '';
    public string $repository = '';
    public string $repositoryPassword = '';
    public bool $keepSecrets = false;
    public int $keep_daily = 7;
    public int $keep_weekly = 4;
    public int $keep_monthly = 12;
    public $editingDestination = null;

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

    #[Computed]
    public function drivers(): array
    {
        return BackupDriver::cases();
    }

    public function openAddDestinationModal(): void
    {
        $this->authorize('update', $this->server);
        $this->authorize('create', BackupDestination::class);

        $this->stashedServerName = $this->name;
        $this->resetDestinationForm();
        $this->showAddDestinationModal = true;
    }

    public function closeAddDestinationModal(): void
    {
        $this->name = $this->stashedServerName;
        $this->showAddDestinationModal = false;
        $this->resetValidation();
    }

    public function store(AuditLogger $audit): void
    {
        $this->authorize('update', $this->server);
        $this->authorize('create', BackupDestination::class);

        try {
            $validated = $this->validate([
                'name' => 'required|string|max:255',
                'driver' => 'required|string|in:'.implode(',', array_column(BackupDriver::cases(), 'value')),
                'endpoint' => 'nullable|string|max:255',
                'bucket' => 'nullable|string|max:255',
                'region' => 'nullable|string|max:255',
                'accessKey' => 'nullable|string',
                'secretKey' => 'nullable|string',
                'repository' => 'nullable|string|max:255',
                'repositoryPassword' => 'nullable|string',
                'keep_daily' => 'nullable|integer|min:0|max:366',
                'keep_weekly' => 'nullable|integer|min:0|max:52',
                'keep_monthly' => 'nullable|integer|min:0|max:12',
            ]);

            $destination = BackupDestination::create([
                'user_id' => Auth::id(),
                'name' => $validated['name'],
                'driver' => $validated['driver'],
                'endpoint' => $validated['endpoint'] ?? null,
                'bucket' => $validated['bucket'] ?? null,
                'region' => $validated['region'] ?? null,
                'access_key' => $validated['accessKey'] ?? null,
                'secret_key' => $validated['secretKey'] ?? null,
                'repository' => $validated['repository'] ?? null,
                'repository_password' => $validated['repositoryPassword'] ?? null,
                'keep_daily' => $validated['keep_daily'] ?? 7,
                'keep_weekly' => $validated['keep_weekly'] ?? 4,
                'keep_monthly' => $validated['keep_monthly'] ?? 12,
            ]);

            $audit->record(
                AuditAction::DESTINATION_CREATE,
                AuditResult::SUCCESS,
                BackupDestination::class,
                $destination->id,
                $destination->name
            );

            // Auto-select what was just created — never make the user re-pick it.
            $this->preferred_backup_destination_id = (string) $destination->id;
            $this->name = $this->stashedServerName;
        } catch (\Illuminate\Validation\ValidationException $e) {
            $this->name = $this->stashedServerName;
            throw $e;
        }

        unset($this->userDestinations);

        $this->showAddDestinationModal = false;
        $this->resetValidation();

        Flux::toast(variant: 'success', text: __('Backup destination created.'));
    }

    private function resetDestinationForm(): void
    {
        $this->name = '';
        $this->driver = BackupDriver::S3->value;
        $this->endpoint = '';
        $this->bucket = '';
        $this->region = '';
        $this->accessKey = '';
        $this->secretKey = '';
        $this->repository = '';
        $this->repositoryPassword = '';
        $this->keepSecrets = false;
        $this->keep_daily = 7;
        $this->keep_weekly = 4;
        $this->keep_monthly = 12;
        $this->editingDestination = null;
        $this->resetValidation();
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

        @if ($this->userDestinations->isEmpty())
            <div>
                <flux:button variant="primary" type="button" wire:click="openAddDestinationModal" data-test="server-add-new-destination" icon="plus">
                    {{ __('Add new destination') }}
                </flux:button>
            </div>
        @endif

        <div class="flex items-center gap-4">
            <flux:button variant="primary" type="submit" loading="update" data-test="update-server-submit">
                {{ __('Save') }}
            </flux:button>

            <flux:link :href="route('servers.show', $server)" wire:navigate>{{ __('Cancel') }}</flux:link>
        </div>
    </form>

    @if ($this->userDestinations->isEmpty())
    <flux:modal name="server-add-destination" wire:model="showAddDestinationModal" @close="closeAddDestinationModal" class="max-w-2xl">
        <form wire:submit="store" class="space-y-6">
            <div>
                <flux:heading size="lg">{{ __('Add Backup Destination') }}</flux:heading>
                <flux:subheading>{{ __('Configure a new S3-compatible backup destination') }}</flux:subheading>
            </div>

            @include('pages.backups.partials.destination-form', ['drivers' => $this->drivers, 'editingDestination' => null, 'keepSecrets' => false])

            <div class="flex justify-end space-x-2 rtl:space-x-reverse">
                <flux:modal.close>
                    <flux:button variant="filled">{{ __('Cancel') }}</flux:button>
                </flux:modal.close>

                <flux:button variant="primary" type="submit" loading="store" data-test="server-confirm-create-destination">
                    {{ __('Create destination') }}
                </flux:button>
            </div>
        </form>
    </flux:modal>
    @endif

    <x-view-public-key-modal :viewingKeyId="$viewingKeyId" :showViewModal="$showViewModal" :keys="$this->activeKeys" />
</section>
