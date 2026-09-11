<div class="space-y-4">
    <flux:field>
        <flux:label>{{ __('Name') }}</flux:label>
        <flux:input wire:model="name" required placeholder="e.g. Production S3" />
        <flux:error name="name" />
    </flux:field>

    <flux:field>
        <flux:label>{{ __('Driver') }}</flux:label>
        <flux:select wire:model="driver" searchable>
            @foreach ($drivers as $driver)
                <flux:select.option :value="$driver->value">{{ $driver->label() }}</flux:select.option>
            @endforeach
        </flux:select>
        <flux:error name="driver" />
    </flux:field>

    @php
        $driverValue = $driver instanceof \App\Enums\BackupDriver ? $driver->value : $driver;
        $driverEnum = \App\Enums\BackupDriver::tryFrom($driverValue);
        $requiresEndpoint = $driverEnum ? $driverEnum->requiresEndpoint() : true;
        $isS3 = $driverEnum === \App\Enums\BackupDriver::S3;
    @endphp

    @if ($requiresEndpoint)
        <flux:field>
            <flux:label>{{ __('Endpoint') }}</flux:label>
            <flux:input wire:model="endpoint" placeholder="https://s3.example.com" />
            <flux:error name="endpoint" />
        </flux:field>
    @endif

    @if ($isS3)
        <flux:field>
            <flux:label>{{ __('Region') }}</flux:label>
            <flux:input wire:model="region" placeholder="us-east-1" />
            <flux:error name="region" />
        </flux:field>

        <flux:field>
            <flux:label>{{ __('Bucket') }}</flux:label>
            <flux:input wire:model="bucket" placeholder="my-backup-bucket" />
            <flux:error name="bucket" />
        </flux:field>
    @elseif ($requiresEndpoint)
        <flux:field>
            <flux:label>{{ __('Bucket') }}</flux:label>
            <flux:input wire:model="bucket" placeholder="my-backup-bucket" />
            <flux:error name="bucket" />
        </flux:field>
    @endif

    <flux:field>
        <flux:label>{{ __('Repository') }}</flux:label>
        <flux:input wire:model="repository" placeholder="rest:https://s3.example.com/bucket/path" />
        <flux:error name="repository" />
    </flux:field>

    <hr class="border-zinc-200 dark:border-zinc-700" />

    <flux:heading level="4" class="mb-2">{{ __('Credentials') }}</flux:heading>

    @if ($editingDestination)
        <flux:field>
            <flux:label>
                {{ __('Keep existing credentials') }}
                <flux:tooltip>Leave unchecked to update credentials. Checked = keep current values unchanged.</flux:tooltip>
            </flux:label>
            <flux:checkbox wire:model="keepSecrets" />
        </flux:field>
    @endif

    @if (! $editingDestination || ! $keepSecrets)
        <flux:field>
            <flux:label>{{ __('Access Key') }}</flux:label>
            <flux:input
                wire:model="accessKey"
                type="password"
                autocomplete="new-password"
                placeholder="{{ $editingDestination && $keepSecrets ? '•••••••• (unchanged)' : 'Enter access key' }}"
                {{ $editingDestination && $keepSecrets ? 'readonly' : '' }}
            />
            <flux:error name="accessKey" />
        </flux:field>

        <flux:field>
            <flux:label>{{ __('Secret Key') }}</flux:label>
            <flux:input
                wire:model="secretKey"
                type="password"
                autocomplete="new-password"
                placeholder="{{ $editingDestination && $keepSecrets ? '•••••••• (unchanged)' : 'Enter secret key' }}"
                {{ $editingDestination && $keepSecrets ? 'readonly' : '' }}
            />
            <flux:error name="secretKey" />
        </flux:field>

        <flux:field>
            <flux:label>{{ __('Repository Password') }}</flux:label>
            <flux:input
                wire:model="repositoryPassword"
                type="password"
                autocomplete="new-password"
                placeholder="{{ $editingDestination && $keepSecrets ? '•••••••• (unchanged)' : 'Enter repository password' }}"
                {{ $editingDestination && $keepSecrets ? 'readonly' : '' }}
            />
            <flux:error name="repositoryPassword" />
        </flux:field>
    @endif

    <hr class="border-zinc-200 dark:border-zinc-700" />

    <flux:heading level="4" class="mb-2">{{ __('Retention Policy') }}</flux:heading>

    <div class="grid grid-cols-1 sm:grid-cols-3 gap-4">
        <flux:field>
            <flux:label>{{ __('Keep daily') }}</flux:label>
            <flux:input
                wire:model="keep_daily"
                type="number"
                min="0"
                max="366"
                placeholder="7"
            />
            <flux:text class="text-xs text-zinc-500 dark:text-zinc-400 mt-1">{{ __('Number of daily snapshots to keep') }}</flux:text>
            <flux:error name="keep_daily" />
        </flux:field>

        <flux:field>
            <flux:label>{{ __('Keep weekly') }}</flux:label>
            <flux:input
                wire:model="keep_weekly"
                type="number"
                min="0"
                max="52"
                placeholder="4"
            />
            <flux:text class="text-xs text-zinc-500 dark:text-zinc-400 mt-1">{{ __('Number of weekly snapshots to keep') }}</flux:text>
            <flux:error name="keep_weekly" />
        </flux:field>

        <flux:field>
            <flux:label>{{ __('Keep monthly') }}</flux:label>
            <flux:input
                wire:model="keep_monthly"
                type="number"
                min="0"
                max="12"
                placeholder="12"
            />
            <flux:text class="text-xs text-zinc-500 dark:text-zinc-400 mt-1">{{ __('Number of monthly snapshots to keep') }}</flux:text>
            <flux:error name="keep_monthly" />
        </flux:field>
    </div>
</div>