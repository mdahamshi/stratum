{{--
    Connection test for the destination form.

    Deliberately NOT part of destination-form.blade.php: that partial is also
    rendered by the server create/edit modals, which have no connection test.
    This one belongs to the destinations page only.
--}}
@if ($editingDestination !== null)
    <hr class="border-zinc-200 dark:border-zinc-700" />

    <flux:heading level="4" class="mb-2">{{ __('Test Connection') }}</flux:heading>

    <flux:text class="text-xs text-zinc-500 dark:text-zinc-400 mb-3">
        {{ __('Tests the saved destination\'s repository for the selected server. Unsaved edits are not tested; save and assign the destination first.') }}
    </flux:text>

    <flux:field>
        <flux:label>{{ __('Run From Server') }}</flux:label>
        <flux:select wire:model.live="testServerId" searchable data-test="test-connection-server" :disabled="$this->connectedServers->isEmpty()">
            <flux:select.option value="">{{ __('Select a server') }}</flux:select.option>
            @foreach ($this->connectedServers as $testServer)
                <flux:select.option :value="$testServer->id">{{ $testServer->name }}</flux:select.option>
            @endforeach
        </flux:select>
    </flux:field>

    @if ($this->connectedServers->isEmpty())
        <flux:text class="text-xs text-amber-700 dark:text-amber-400 mt-1" data-test="test-connection-no-servers">
            {{ __('Add a server first — the test runs from one of your connected servers.') }}
            <flux:link :href="route('servers.create')" wire:navigate>{{ __('Add a server') }}</flux:link>
        </flux:text>
    @endif

    <div class="mt-3 flex items-center gap-3">
        <flux:button type="button" variant="outline" wire:click="testConnection" loading="testConnection" data-test="test-connection-button" :disabled="$this->connectedServers->isEmpty() || $testServerId === '' || $testServerId === null">
            {{ __('Test Connection') }}
        </flux:button>

        <span wire:loading wire:target="testConnection" class="text-xs text-zinc-500 dark:text-zinc-400" data-test="test-connection-loading">
            {{ __('Checking the destination…') }}
        </span>
    </div>

    {{-- Phase/elapsed diagnostics (GF-26) are folded into testResultMessage. --}}
    @if ($this->testResultMessage !== null)
        <flux:callout class="mt-3" data-test="test-connection-result" :variant="$this->testStatus === 'failed' ? 'danger' : 'success'" :icon="$this->testStatus === 'failed' ? 'exclamation-triangle' : 'check-circle'">
            {{ $this->testResultMessage }}
        </flux:callout>
    @endif
@endif
