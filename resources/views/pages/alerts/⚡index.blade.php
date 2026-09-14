<?php

use App\Enums\AlertType;
use App\Models\Alert;
use App\Models\Server;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Title('Alerts')] class extends Component {
    /**
     * The authenticated user's servers with their alerts from the last 7 days.
     * Scoped to the owning user — never a global query.
     *
     * @return Collection<int, Server>
     */
    #[Computed]
    public function servers(): Collection
    {
        $windowStart = now()->subDays(7);

        return Server::query()
            ->where('user_id', Auth::id())
            ->with([
                'alerts' => function ($query) use ($windowStart): void {
                    $query->where('created_at', '>=', $windowStart)
                        ->latest('created_at');
                },
            ])
            ->orderBy('name')
            ->get()
            ->each(function (Server $server): void {
                $this->authorize('view', $server);
            });
    }

    /**
     * Whether the user has any alerts in the 7-day window across all servers.
     */
    #[Computed]
    public function hasAlerts(): bool
    {
        return $this->servers->contains(fn (Server $server): bool => $server->alerts->isNotEmpty());
    }

    /**
     * Get the badge color for an alert type.
     */
    public function alertBadgeColor(Alert $alert): string
    {
        return $alert->alert_type->badgeColor();
    }
};

?>

<section class="w-full">
    <div class="flex items-center justify-between">
        <div>
            <flux:heading level="1" class="mb-2">{{ __('Alerts') }}</flux:heading>
            <flux:subheading>{{ __('Named-cause alerts across your servers from the last 7 days') }}</flux:subheading>
        </div>
    </div>

    @if ($this->hasAlerts)
        @foreach ($this->servers as $server)
            @php
                $serverAlerts = $server->alerts;
            @endphp

            @if ($serverAlerts->isNotEmpty())
                <div class="mt-8">
                    <div class="flex items-center gap-3 mb-3">
                        <flux:heading level="2" class="flex-1">
                            <flux:link :href="route('servers.show', $server)" wire:navigate>{{ $server->name }}</flux:link>
                        </flux:heading>
                        <flux:text class="text-zinc-400">{{ $server->hostname }}</flux:text>
                    </div>

                    <div class="overflow-hidden rounded-xl px-4 ring-1 ring-zinc-800/10 dark:ring-white/20">
                        <flux:table>
                            <flux:table.columns>
                                <flux:table.column>{{ __('Type') }}</flux:table.column>
                                <flux:table.column>{{ __('Message') }}</flux:table.column>
                                <flux:table.column align="end">{{ __('Time') }}</flux:table.column>
                            </flux:table.columns>

                            <flux:table.rows>
                                @foreach ($serverAlerts as $alert)
                                    <flux:table.row :key="$alert->id">
                                        <flux:table.cell>
                                            <flux:badge :color="$this->alertBadgeColor($alert)">
                                                {{ $alert->alert_type->label() }}
                                            </flux:badge>
                                        </flux:table.cell>
                                        <flux:table.cell class="font-mono text-sm">
                                            {{ $alert->message }}
                                        </flux:table.cell>
                                        <flux:table.cell align="end" class="whitespace-nowrap">
                                            {{ $alert->created_at->diffForHumans() }}
                                        </flux:table.cell>
                                    </flux:table.row>
                                @endforeach
                            </flux:table.rows>
                        </flux:table>
                    </div>
                </div>
            @endif
        @endforeach
    @else
        <div class="mt-8">
            <flux:card class="max-w-2xl mx-auto text-center py-12">
                <flux:icon name="bell-slash" class="size-12 text-zinc-300 dark:text-zinc-600 mx-auto mb-4" />
                <flux:heading level="3" class="mb-2">{{ __('No alerts') }}</flux:heading>
                <flux:text class="text-zinc-500 dark:text-zinc-400">
                    {{ __('You have no alerts from the last 7 days.') }}
                </flux:text>
            </flux:card>
        </div>
    @endif
</section>