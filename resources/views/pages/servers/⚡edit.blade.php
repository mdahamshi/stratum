<?php

use App\Http\Requests\UpdateServerRequest;
use App\Models\Server;
use App\Services\HostConnectionTester;
use Flux\Flux;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Title('Edit Server')] class extends Component {
    public Server $server;

    public string $name = '';
    public string $hostname = '';
    public int $ssh_port = 22;
    public string $ssh_user = '';
    public string $ssh_key = '';

    public function mount(Server $server): void
    {
        $this->authorize('update', $server);

        $this->server = $server;
        $this->name = $server->name;
        $this->hostname = $server->hostname;
        $this->ssh_port = $server->ssh_port;
        $this->ssh_user = $server->ssh_user;
        $this->ssh_key = $server->ssh_key ?? '';
    }

    public function update(HostConnectionTester $tester): void
    {
        $this->authorize('update', $this->server);

        $validated = $this->validate((new UpdateServerRequest())->rules());

        // Re-run the connectivity check only when a connection-affecting field
        // changed. A rename alone must not require the host to be reachable,
        // and an unchanged key must not trigger a redundant SSH round trip.
        // When credentials/endpoint do change, the same "no save unless
        // reachable" rule from create applies, so a typo doesn't silently break
        // the next scheduled probe.
        $credentialsChanged = $this->server->hostname !== $this->hostname
            || $this->server->ssh_port !== $this->ssh_port
            || $this->server->ssh_user !== $this->ssh_user
            || ($this->server->ssh_key ?? '') !== $this->ssh_key;

        if ($credentialsChanged) {
            $check = $tester->test(new Server($validated));

            if (! $check->ok) {
                Flux::toast(variant: 'danger', text: $check->failedWithMessage());

                return;
            }
        }

        $this->server->fill($validated);

        // ssh_key is #[Hidden]; fill it explicitly so an emptied key clears the
        // stored credential rather than being dropped by the fillable whitelist.
        $this->server->ssh_key = $this->ssh_key;

        $this->server->save();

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

        <flux:textarea wire:model="ssh_key" :label="__('SSH Key')" rows="6" placeholder="-----BEGIN OPENSSH PRIVATE KEY-----" data-test="server-key" />

        <div class="flex items-center gap-4">
            <flux:button variant="primary" type="submit" loading="update" data-test="update-server-submit">
                {{ __('Save') }}
            </flux:button>

            <flux:link :href="route('servers.show', $server)" wire:navigate>{{ __('Cancel') }}</flux:link>
        </div>
    </form>
</section>
