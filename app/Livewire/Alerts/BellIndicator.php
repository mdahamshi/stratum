<?php

namespace App\Livewire\Alerts;

use App\Models\Alert;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Computed;
use Livewire\Component;

class BellIndicator extends Component
{
    /**
     * Number of alerts on the current user's servers created after their
     * alerts_seen_at marker (every alert type, no time window).
     */
    #[Computed]
    public function unseenCount(): int
    {
        $user = Auth::user();

        if ($user === null) {
            return 0;
        }

        $serverIds = $user->servers()->pluck('id');

        $query = Alert::query()->whereIn('server_id', $serverIds);

        if ($user->alerts_seen_at !== null) {
            $query->where('created_at', '>', $user->alerts_seen_at);
        }

        return (int) $query->count();
    }

    public function render(): string
    {
        return <<<'HTML'
        <div wire:poll.60s class="relative inline-flex items-center">
            <flux:button square size="sm" variant="ghost" icon="bell" aria-label="Alerts" data-test="alerts-bell" href="{{ route('alerts.index') }}" wire:navigate />
            @if ($this->unseenCount > 0)
                <span role="status" class="absolute -top-1 -right-1 inline-flex min-w-[1.1rem] items-center justify-center rounded-full px-1 text-xs font-medium text-amber-600 dark:text-amber-400">{{ $this->unseenCount > 9 ? '9+' : $this->unseenCount }}</span>
            @endif
        </div>
        HTML;
    }
}
