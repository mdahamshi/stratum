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
        $this->stampOnboarding();

        $this->showTour = false;
    }

    /**
     * Finish the tour, stamping onboarded_at only when it is still null.
     */
    public function finishTour(): void
    {
        $this->stampOnboarding();

        $this->showTour = false;
    }

    /**
     * Stamp onboarded_at for the authenticated user when it is still null.
     */
    private function stampOnboarding(): void
    {
        $user = Auth::user();

        if ($user !== null && $user->onboarded_at === null) {
            $user->onboarded_at = now();
            $user->save();
        }
    }
}; ?>

<flux:modal name="welcome-tour" wire:model="showTour" class="max-w-md">
    <div x-data="{ step: 1 }" class="space-y-6">
        <div x-show="step === 1" class="space-y-2">
            <flux:heading size="lg">{{ __('Welcome to Storvanta') }}</flux:heading>
            <flux:text>{{ __('Storvanta classifies your data before it backs it up, so disposable files never waste backup space. The next slides show you around.') }}</flux:text>
            <a href="https://docs.storvanta.app/start/what-is-storvanta" target="_blank" rel="noopener noreferrer" class="text-sm font-medium text-blue-600 hover:text-blue-700 dark:text-blue-400 dark:hover:text-blue-300">{{ __('Learn more') }}</a>
        </div>

        <div x-show="step === 2" class="space-y-2">
            <flux:heading size="lg">{{ __('Connect & discover') }}</flux:heading>
            <flux:text>{{ __('Add a server over SSH; discovery inspects every Docker volume and disk, classifying each path\'s data nature with a confidence tier before anything is backed up. Storvanta connects as a non-root user and runs the probe in the background.') }}</flux:text>
            <a href="https://docs.storvanta.app/using/servers-and-discovery" target="_blank" rel="noopener noreferrer" class="text-sm font-medium text-blue-600 hover:text-blue-700 dark:text-blue-400 dark:hover:text-blue-300">{{ __('Learn more') }}</a>
        </div>

        <div x-show="step === 3" class="space-y-2">
            <flux:heading size="lg">{{ __('Backup plans & repositories') }}</flux:heading>
            <flux:text>{{ __('Every classified path gets a backup policy from its data nature and tier. UNKNOWN paths block plan finalization, and a storage repository is attached as the destination.') }}</flux:text>
            <a href="https://docs.storvanta.app/using/plans-and-finalization" target="_blank" rel="noopener noreferrer" class="text-sm font-medium text-blue-600 hover:text-blue-700 dark:text-blue-400 dark:hover:text-blue-300">{{ __('Learn more') }}</a>
        </div>

        <div x-show="step === 4" class="space-y-2">
            <flux:heading size="lg">{{ __('Restore & verification') }}</flux:heading>
            <flux:text>{{ __('Restores always land in a fresh location next to the original, never in place. A verification run scores how well the restore worked: the Recovery Score.') }}</flux:text>
            <a href="https://docs.storvanta.app/using/restore" target="_blank" rel="noopener noreferrer" class="text-sm font-medium text-blue-600 hover:text-blue-700 dark:text-blue-400 dark:hover:text-blue-300">{{ __('Learn more') }}</a>
        </div>

        <div x-show="step === 5" class="space-y-2">
            <flux:heading size="lg">{{ __("You're ready") }}</flux:heading>
            <flux:text>{{ __("You're ready to run your first backup. The full documentation covers schedules, retention, alerts and the migration helper.") }}</flux:text>
            <a href="https://docs.storvanta.app/start/quick-start" target="_blank" rel="noopener noreferrer" class="text-sm font-medium text-blue-600 hover:text-blue-700 dark:text-blue-400 dark:hover:text-blue-300">{{ __('Learn more') }}</a>
        </div>

        <div class="flex justify-center space-x-2">
            <template x-for="i in 5" :key="i">
                <span class="h-2 w-2 rounded-full" :class="step === i ? 'bg-zinc-900 dark:bg-zinc-100' : 'bg-zinc-300 dark:bg-zinc-600'"></span>
            </template>
        </div>

        <div class="flex items-center justify-between space-x-3">
            <flux:button variant="outline" wire:click="skipTour">
                {{ __('Skip') }}
            </flux:button>

            <div class="flex items-center space-x-3">
                <flux:button variant="outline" x-show="step > 1" @click="step--">
                    {{ __('Previous') }}
                </flux:button>

                <flux:button variant="primary" x-show="step < 5" @click="step++">
                    {{ __('Next') }}
                </flux:button>

                <flux:button variant="primary" x-show="step === 5" wire:click="finishTour">
                    {{ __('Finish') }}
                </flux:button>
            </div>
        </div>
    </div>
</flux:modal>