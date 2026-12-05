<?php

namespace App\Livewire\Alerts;

use App\Models\Alert;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Computed;
use Livewire\Component;

/**
 * Top-bar bell indicator: unseen badge + recent-alerts dropdown.
 *
 * Contract note (supersedes task-1207, 2026-11-28 user UX decision):
 * the menu body is rendered UNCONDITIONALLY, so a closed 60s poll
 * queries recentAlerts once per poll. This is accepted deliberately:
 * opening the panel must show real content instantly instead of an
 * empty body that fills only after the wire:model roundtrip. The
 * wire:model="open" binding + updatedOpen keep mark-seen on open (and
 * only then); the badge stays outside the menu.
 */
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

        // Dismissed coverage-gap alerts stay visible on the alerts page but must
        // not re-badge the bell (a dismissed key means "acknowledged this episode").
        $query->whereNotExists(function ($sub): void {
            $sub->selectRaw('1')
                ->from('alert_dismissals')
                ->whereColumn('alert_dismissals.server_id', 'alerts.server_id')
                ->whereColumn('alert_dismissals.dedup_key', 'alerts.dedup_key');
        });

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
     * Mark alerts seen whenever the bound open state flips to true, covering
     * the client-driven toggle path (wire:model) where no action is called.
     */
    public function updatedOpen(mixed $value): void
    {
        if ((bool) $value) {
            $this->markSeen();
        }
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
            <flux:dropdown wire:model="open" position="bottom" align="end">
                <flux:button square size="sm" variant="ghost" icon="bell" aria-label="Alerts" data-test="alerts-bell" />

                @if ($this->unseenCount > 0)
                    <span role="status" class="absolute -top-1 -right-1 inline-flex min-w-[1.1rem] items-center justify-center rounded-full px-1 text-xs font-medium text-amber-600 dark:text-amber-400">{{ $this->unseenCount > 9 ? '9+' : $this->unseenCount }}</span>
                @endif

                <flux:menu>
                        @forelse ($this->recentAlerts as $alert)
                            <flux:menu.item :href="route('servers.show', $alert->server)" wire:navigate>
                                <div class="flex w-full flex-col gap-1">
                                    <div class="flex items-center gap-2">
                                        <flux:badge class="inline-flex items-center gap-1 rounded-full px-2 py-0.5 text-xs font-medium {{ \App\Support\BadgeColors::classFor($alert->alert_type->badgeColor()) }} bg-transparent">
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

                        <flux:menu.item :href="route('alerts.index')" wire:navigate>
                            {{ __('View all alerts') }}
                        </flux:menu.item>
                </flux:menu>
            </flux:dropdown>
        </div>
        HTML;
    }
}
