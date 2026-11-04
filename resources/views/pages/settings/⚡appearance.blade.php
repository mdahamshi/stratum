<?php

use Carbon\CarbonImmutable;
use Flux\Flux;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Title('Appearance settings')] class extends Component {
    public ?string $timezone = null;

    public function mount(): void
    {
        $this->timezone = Auth::user()->timezone;
    }

    public function updateTimezone(): void
    {
        if ($this->timezone === '') {
            $this->timezone = null;
        }

        $validated = $this->validate([
            'timezone' => ['nullable', 'string', Rule::in(timezone_identifiers_list())],
        ]);

        Auth::user()->update(['timezone' => $validated['timezone'] ?? null]);

        Flux::toast(variant: 'success', text: __('Timezone updated.'));
    }

    #[Computed]
    public function currentTime(): string
    {
        return CarbonImmutable::now($this->timezone ?: config('app.timezone', 'UTC'))->format('Y-m-d H:i');
    }
}; ?>

<section class="w-full">
    @include('partials.settings-heading')

    <flux:heading level="2" class="sr-only">{{ __('Appearance settings') }}</flux:heading>

    <x-pages::settings.layout :heading="__('Appearance')" :subheading="__('Update the appearance settings for your account')">
        <flux:radio.group x-data variant="segmented" x-model="$flux.appearance">
            <flux:radio value="light" icon="sun">{{ __('Light') }}</flux:radio>
            <flux:radio value="dark" icon="moon">{{ __('Dark') }}</flux:radio>
            <flux:radio value="system" icon="computer-desktop">{{ __('System') }}</flux:radio>
        </flux:radio.group>

        <flux:separator class="my-6" />

        <flux:heading>{{ __('Timezone') }}</flux:heading>

        <flux:text class="mt-2">
            {{ __('Absolute times display in this zone while per-plan schedules keep their own timezone.') }}
        </flux:text>

        <div class="mt-4 space-y-4">
            <flux:select wire:model="timezone" :label="__('Timezone')">
                <flux:select.option value="">{{ __('Use app default (:tz)', ['tz' => config('app.timezone', 'UTC')]) }}</flux:select.option>
                @foreach (timezone_identifiers_list() as $identifier)
                    <flux:select.option value="{{ $identifier }}">{{ $identifier }}</flux:select.option>
                @endforeach
            </flux:select>

            <flux:text class="text-sm text-zinc-500">
                {{ __('Current time: :time', ['time' => $timezone === null || $timezone === '' || in_array($timezone, timezone_identifiers_list(), true) ? $this->currentTime : Carbon\CarbonImmutable::now(config('app.timezone', 'UTC'))->format('Y-m-d H:i')]) }}
            </flux:text>

            <flux:button data-test="timezone-save" wire:click="updateTimezone" variant="primary">
                {{ __('Save') }}
            </flux:button>

            <flux:error name="timezone" />
        </div>
    </x-pages::settings.layout>
</section>
