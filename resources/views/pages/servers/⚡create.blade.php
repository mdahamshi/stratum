<?php

use App\Http\Requests\StoreServerRequest;
use App\Models\Server;
use App\Services\ConnectionProbe;
use App\Services\HostConnectionTester;
use App\Services\StorageDiscoveryService;
use Flux\Flux;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Title('Add Server')] class extends Component {
    public string $name = '';
    public string $hostname = '';
    public int $ssh_port = 22;
    public string $ssh_user = '';
    public string $ssh_key = '';

    public function save(
        HostConnectionTester $tester,
        ConnectionProbe $probe,
        StorageDiscoveryService $discovery,
    ): void {
        $this->authorize('create', Server::class);

        $validated = $this->validate((new StoreServerRequest())->rules());

        // Build a transient (unsaved) Server carrying the submitted credentials so
        // the connectivity check runs against exactly what the user typed. The row
        // is not persisted until connectivity is confirmed.
        $candidate = new Server($validated);

        $check = $tester->test($candidate);

        if (! $check->ok) {
            Flux::toast(variant: 'danger', text: $check->failedWithMessage());

            return;
        }

        $server = Server::create($validated + ['user_id' => Auth::id()]);

        // Synchronous for a first-time add: the user sees "connected", then the
        // facts land on the detail page immediately. Both services disconnect
        // their own session at the end of the batch (N+1-safe, no leak).
        $probe->probe($server);
        $discovery->discover($server);

        Flux::toast(variant: 'success', text: __('Server connected and scanned.'));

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

        <flux:textarea wire:model="ssh_key" :label="__('SSH Key')" rows="6" placeholder="-----BEGIN OPENSSH PRIVATE KEY-----" data-test="server-key" />

        <div class="flex items-center gap-4">
            <flux:button variant="primary" type="submit" loading="save" data-test="add-server-submit">
                {{ __('Connect & Save') }}
            </flux:button>

            <flux:link :href="route('servers.index')" wire:navigate>{{ __('Cancel') }}</flux:link>
        </div>
    </form>
</section>
