<?php

use App\Models\Alert;
use App\Support\ByteSize;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Component;
use Livewire\WithPagination;

new #[Title('Alerts')] class extends Component {
    use WithPagination;

    public function mount(): void
    {
        $user = Auth::user();

        if ($user !== null) {
            $user->alerts_seen_at = now();
            $user->save();
        }
    }

    /**
     * The paginated, full-history alert feed for the authenticated user's
     * servers, newest first. Scoped to the owning user — never a global query.
     *
     * @return \Illuminate\Contracts\Pagination\LengthAwarePaginator<int, Alert>
     */
    #[Computed]
    public function alerts(): \Illuminate\Contracts\Pagination\LengthAwarePaginator
    {
        $serverIds = Auth::user()?->servers()->pluck('id') ?? collect();

        return Alert::query()
            ->whereIn('server_id', $serverIds)
            ->with('server')
            ->orderBy('created_at', 'desc')
            ->orderBy('id', 'desc')
            ->paginate(25);
    }

    /**
     * Whether the user has any alerts across all servers.
     */
    #[Computed]
    public function hasAlerts(): bool
    {
        return $this->alerts->total() > 0;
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

<section class="w-full">
    <div class="flex items-center justify-between">
        <div>
            <flux:heading level="1" class="mb-2">{{ __('Alerts') }}</flux:heading>
            <flux:subheading>{{ __('Named-cause alerts across your servers, newest first') }}</flux:subheading>
        </div>
    </div>

    @if ($this->hasAlerts)
        <x-table-scroll :label="__('Alerts')">
            <flux:table class="min-w-[48rem] lg:min-w-full">
                <flux:table.columns>
                    <flux:table.column>{{ __('Type') }}</flux:table.column>
                    <flux:table.column>{{ __('Server') }}</flux:table.column>
                    <flux:table.column>{{ __('Message') }}</flux:table.column>
                    <flux:table.column align="end">{{ __('Time') }}</flux:table.column>
                </flux:table.columns>

                <flux:table.rows>
                    @forelse ($this->alerts as $alert)
                        <flux:table.row :key="$alert->id">
                            <flux:table.cell>
                                <flux:badge class="inline-flex items-center gap-1 rounded-full px-2 py-0.5 text-xs font-medium {{ \App\Support\BadgeColors::classFor($this->alertBadgeColor($alert)) }} bg-transparent">
                                    {{ $alert->alert_type->label() }}
                                </flux:badge>
                            </flux:table.cell>
                            <flux:table.cell>
                                <flux:link :href="route('servers.show', $alert->server)" wire:navigate>
                                    {{ $alert->server->name }}
                                </flux:link>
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
                    @empty
                        <flux:table.row>
                            <flux:table.cell colspan="4">{{ __('No alerts to show') }}</flux:table.cell>
                        </flux:table.row>
                    @endforelse
                </flux:table.rows>
            </flux:table>
        </x-table-scroll>

        @if ($this->alerts->hasPages())
            <div class="mt-4">
                {{ $this->alerts->links() }}
            </div>
        @endif
    @else
        <div class="mt-8 flex flex-col items-center justify-center rounded-xl border border-dashed border-zinc-300 px-6 py-16 text-center dark:border-zinc-700">
            <flux:icon name="bell-slash" class="size-10 text-zinc-300 dark:text-zinc-600" />
            <flux:heading level="3" class="mt-4">{{ __('No alerts') }}</flux:heading>
            <flux:text class="mt-2 max-w-sm">
                {{ __('You have no alerts yet.') }}
            </flux:text>
        </div>
    @endif
</section>
