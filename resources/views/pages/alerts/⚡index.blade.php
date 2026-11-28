<?php

use App\Models\Alert;
use App\Models\Server;
use App\Support\ByteSize;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Title('Alerts')] class extends Component {
    public function mount(): void
    {
        $user = Auth::user();

        if ($user !== null) {
            $user->alerts_seen_at = now();
            $user->save();
        }
    }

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
                    $query->where('created_at', '>=', $windowStart)->latest('created_at');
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
        return $this->servers->contains(fn(Server $server): bool => $server->alerts->isNotEmpty());
    }

    /**
     * Get the badge color for an alert type.
     */
    public function alertBadgeColor(Alert $alert): string
    {
        return $alert->alert_type->badgeColor();
    }

    /**
     * Build the compact structured detail strings rendered under an alert's
     * message from its persisted context payload (named causes, usage and
     * thresholds).
     *
     * Legacy alerts created before context was populated — or alerts whose
     * context carries no displayable detail — return an empty list so the
     * view omits the secondary line entirely.
     *
     * @return list<string>
     */
    public function alertContextDetails(Alert $alert): array
    {
        $context = $alert->context;

        if (!is_array($context)) {
            return [];
        }

        $details = [];

        if (($context['used_pct'] ?? null) !== null) {
            $details[] = $this->formatPercent((float) $context['used_pct']) . ' ' . __('used');
        }

        if (($context['threshold_pct'] ?? null) !== null) {
            $details[] = __('threshold') . ' ' . $this->formatPercent((float) $context['threshold_pct']);
        }

        if (($context['threshold_bytes'] ?? null) !== null) {
            $details[] = __('threshold') . ' ' . ByteSize::from((int) $context['threshold_bytes'])->toNullableHuman();
        }

        $contributions = $context['contributions'] ?? [];

        if (is_array($contributions) && $contributions !== []) {
            $causes = array_map(function (array $contribution): string {
                $label = (string) ($contribution['label'] ?? 'unknown');
                $growth = $contribution['growth_bytes'] ?? null;

                return $growth === null ? $label : $label . ' +' . ByteSize::from((int) $growth)->toNullableHuman();
            }, $contributions);

            $details[] = __('Named causes:') . ' ' . implode(', ', $causes);
        }

        return $details;
    }

    /**
     * Format a percentage for display, stripping a trailing ".0".
     */
    protected function formatPercent(float $value): string
    {
        $formatted = rtrim(rtrim(number_format($value, 1, '.', ''), '0'), '.');

        return $formatted . '%';
    }
};

?>

@php
    // Badge color map — maps enum badgeColor() returns to brand token classes
    // recovery-teal (verified/settled), access-blue (interactive) — Storvanta brand tokens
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
                            <flux:link :href="route('servers.show', $server)" wire:navigate>{{ $server->name }}
                            </flux:link>
                        </flux:heading>
                        <flux:text class="text-zinc-400">{{ $server->hostname }}</flux:text>
                    </div>

                    <x-table-scroll :label="__('Alerts')">
                        <flux:table class="min-w-[48rem] lg:min-w-full">
                            <flux:table.columns>
                                <flux:table.column>{{ __('Type') }}</flux:table.column>
                                <flux:table.column>{{ __('Message') }}</flux:table.column>
                                <flux:table.column align="end">{{ __('Time') }}</flux:table.column>
                            </flux:table.columns>

                            <flux:table.rows>
                                @foreach ($serverAlerts as $alert)
                                    <flux:table.row :key="$alert->id">
                                        <flux:table.cell>
                                            <flux:badge class="inline-flex items-center gap-1 rounded-full px-2 py-0.5 text-xs font-medium {{ $badgeColorMap[$this->alertBadgeColor($alert)] ?? 'text-zinc-600 dark:text-zinc-400' }} bg-transparent">
                                                {{ $alert->alert_type->label() }}
                                            </flux:badge>
                                        </flux:table.cell>
                                        <flux:table.cell class="font-mono text-sm">
                                            <div>{{ $alert->message }}</div>
                                            @php
                                                $contextDetails = $this->alertContextDetails($alert);
                                            @endphp
                                            @if ($contextDetails !== [])
                                                <div class="mt-1 text-xs text-zinc-500 dark:text-zinc-400">
                                                    {{ implode(' · ', $contextDetails) }}
                                                </div>
                                            @endif
                                        </flux:table.cell>
                                        <flux:table.cell align="end" class="whitespace-nowrap">
                                            {{ $alert->created_at->diffForHumans() }}
                                        </flux:table.cell>
                                    </flux:table.row>
                                @endforeach
                            </flux:table.rows>
                        </flux:table>
                    </x-table-scroll>
                </div>
            @endif
        @endforeach
    @else
        <div class="mt-8 flex flex-col items-center justify-center rounded-xl border border-dashed border-zinc-300 px-6 py-16 text-center dark:border-zinc-700">
            <flux:icon name="bell-slash" class="size-10 text-zinc-300 dark:text-zinc-600" />
            <flux:heading level="3" class="mt-4">{{ __('No alerts') }}</flux:heading>
            <flux:text class="mt-2 max-w-sm">
                {{ __('You have no alerts from the last 7 days.') }}
            </flux:text>
        </div>
    @endif
</section>
