<?php

namespace App\Livewire\Alerts;

use App\Models\Alert;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Computed;
use Livewire\Component;

class BellIndicator extends Component
{
    public bool $open = false;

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

    /**
     * The 5 most recent alerts on the current user's servers (any type, no
     * time window), newest first.
     *
     * @return Collection<int, Alert>
     */
    #[Computed]
    public function recentAlerts(): Collection
    {
        $user = Auth::user();

        if ($user === null) {
            return collect();
        }

        $serverIds = $user->servers()->pluck('id');

        return Alert::query()
            ->whereIn('server_id', $serverIds)
            ->with('server')
            ->latest('created_at')
            ->latest('id')
            ->limit(5)
            ->get();
    }

    /**
     * Fetch-on-open: opening the panel loads recent alerts and marks every
     * alert on the user's servers as seen (alerts_seen_at = now()).
     */
    public function open(): void
    {
        $this->open = true;
        $this->markSeen();
    }

    public function markSeen(): void
    {
        $user = Auth::user();

        if ($user === null) {
            return;
        }

        $user->alerts_seen_at = Carbon::now();
        $user->save();
    }

    public function render(): string
    {
        return <<<'HTML'
        <div wire:poll.60s class="relative inline-flex items-center">
            <flux:dropdown position="bottom" align="end">
                <flux:button square size="sm" variant="ghost" icon="bell" aria-label="Alerts" data-test="alerts-bell" wire:click="open" />

                @if ($this->unseenCount > 0)
                    <span role="status" class="absolute -top-1 -right-1 inline-flex min-w-[1.1rem] items-center justify-center rounded-full px-1 text-xs font-medium text-amber-600 dark:text-amber-400">{{ $this->unseenCount > 9 ? '9+' : $this->unseenCount }}</span>
                @endif

                <flux:menu>
                    @php
                        $badgeColorMap = [
                            'teal' => 'text-recovery-teal',
                            'blue' => 'text-access-blue',
                            'red' => 'text-red-600 dark:text-red-400',
                            'amber' => 'text-amber-600 dark:text-amber-400',
                            'zinc' => 'text-zinc-600 dark:text-zinc-400',
                            'slate' => 'text-slate-600 dark:text-slate-400',
                            'gray' => 'text-gray-600 dark:text-gray-400',
                        ];
                    @endphp

                    @if (! $this->open && $this->recentAlerts->isEmpty())
                        <div class="flex flex-col items-center justify-center px-6 py-8 text-center">
                            <flux:icon name="bell-slash" class="size-10 text-zinc-300 dark:text-zinc-600" />
                            <span class="mt-2 text-sm text-zinc-500 dark:text-zinc-400">{{ __('No new alerts') }}</span>
                        </div>
                    @endif

                    @if ($this->open)
                        @forelse ($this->recentAlerts as $alert)
                            <flux:menu.item :href="route('servers.show', $alert->server)" wire:navigate>
                                <div class="flex w-full flex-col gap-1">
                                    <div class="flex items-center gap-2">
                                        <flux:badge class="inline-flex items-center gap-1 rounded-full px-2 py-0.5 text-xs font-medium {{ $badgeColorMap[$alert->alert_type->badgeColor()] ?? 'text-zinc-600 dark:text-zinc-400' }} bg-transparent">
                                            {{ $alert->alert_type->label() }}
                                        </flux:badge>
                                        <span class="truncate">{{ \Illuminate\Support\Str::limit($alert->message, 80) }}</span>
                                    </div>
                                    <div class="flex items-center justify-between text-xs text-zinc-500 dark:text-zinc-400">
                                        <span>{{ $alert->server->name }}</span>
                                        <span>{{ $alert->created_at->diffForHumans() }}</span>
                                    </div>
                                </div>
                            </flux:menu.item>
                        @empty
                            <div class="flex flex-col items-center justify-center px-6 py-8 text-center">
                                <flux:icon name="bell-slash" class="size-10 text-zinc-300 dark:text-zinc-600" />
                                <span class="mt-2 text-sm text-zinc-500 dark:text-zinc-400">{{ __('No new alerts') }}</span>
                            </div>
                        @endforelse

                        @if ($this->recentAlerts->isNotEmpty())
                            <flux:menu.separator />
                        @endif
                    @endif

                    <flux:menu.item :href="route('alerts.index')" wire:navigate>
                        {{ __('View all alerts') }}
                    </flux:menu.item>
                </flux:menu>
            </flux:dropdown>
        </div>
        HTML;
    }
}
