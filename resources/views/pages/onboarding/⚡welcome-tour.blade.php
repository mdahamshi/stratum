<?php

use Illuminate\Support\Facades\Auth;
use Livewire\Component;

new class extends Component {
    public bool $showTour = false;

    /**
     * Mount the component, opening the tour for first-time users or replay requests.
     */
    public function mount(): void
    {
        $user = Auth::user();

        $this->showTour = $user !== null && ($user->onboarded_at === null || request()->query('tour') === '1');
    }

    /**
     * Skip the tour, stamping onboarded_at only when it is still null.
     */
    public function skipTour(): void
    {
        $user = Auth::user();

        if ($user !== null && $user->onboarded_at === null) {
            $user->onboarded_at = now();
            $user->save();
        }

        $this->showTour = false;
    }

    /**
     * Finish the tour, stamping onboarded_at only when it is still null.
     */
    public function finishTour(): void
    {
        $user = Auth::user();

        if ($user !== null && $user->onboarded_at === null) {
            $user->onboarded_at = now();
            $user->save();
        }

        $this->showTour = false;
    }
}; ?>

<flux:modal name="welcome-tour" wire:model="showTour" class="max-w-md">
    <div class="space-y-6">
        <div class="space-y-2">
            <flux:heading size="lg">{{ __('Welcome to Storvanta') }}</flux:heading>
            <flux:text>{{ __('Storvanta classifies your data before it backs it up, so disposable files never waste backup space. The next slides show you around.') }}</flux:text>
        </div>

        <div class="flex items-center justify-end space-x-3">
            <flux:button variant="outline" wire:click="skipTour">
                {{ __('Skip') }}
            </flux:button>

            <flux:button variant="primary" wire:click="finishTour">
                {{ __('Finish') }}
            </flux:button>
        </div>
    </div>
</flux:modal>
