<?php

use App\Enums\RunState;
use App\Enums\RunType;
use App\Models\User;
use App\Services\Activity\RunFeed;
use App\Support\ByteSize;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

new #[Title('Activity')] class extends Component {
    use WithPagination;

    #[Url]
    public ?string $type = null;

    #[Url]
    public ?string $state = null;

    /**
     * The paginated activity feed for the authenticated user.
     *
     * @return \Illuminate\Contracts\Pagination\LengthAwarePaginator<int, \App\Data\Activity\RunFeedItem>
     */
    #[Computed]
    public function runs(): \Illuminate\Contracts\Pagination\LengthAwarePaginator
    {
        return app(RunFeed::class)->page(Auth::user(), RunType::tryFrom($this->type ?? ''), RunState::tryFrom($this->state ?? ''), 25);
    }

    /**
     * The number of runs currently in flight for the authenticated user.
     */
    #[Computed]
    public function inFlightCount(): int
    {
        return app(RunFeed::class)->inFlightCount(Auth::user());
    }

    /**
     * Reset pagination when the type filter changes.
     */
    public function updatedType(): void
    {
        $this->resetPage();
    }

    /**
     * Reset pagination when the state filter changes.
     */
    public function updatedState(): void
    {
        $this->resetPage();
    }

    /**
     * Clear both filters and reset pagination.
     */
    public function resetFilters(): void
    {
        $this->type = null;
        $this->state = null;
        $this->resetPage();
    }
};

?>

<section class="w-full">
    <div class="flex items-center justify-between">
        <div>
            <flux:heading level="1" class="mb-2">{{ __('Activity') }}</flux:heading>
            <flux:subheading>{{ __('Backup, restore, verification and deployment runs.') }}</flux:subheading>
        </div>
    </div>

    <div class="mt-4 flex flex-wrap items-center gap-4">
        <flux:select wire:model.live="type" data-test="activity-type-filter">
            <flux:select.option value="">{{ __('All') }}</flux:select.option>
            <flux:select.option value="backup">{{ __('Backups') }}</flux:select.option>
            <flux:select.option value="restore">{{ __('Restores') }}</flux:select.option>
            <flux:select.option value="verification">{{ __('Verifications') }}</flux:select.option>
            <flux:select.option value="deployment">{{ __('Deployments') }}</flux:select.option>
        </flux:select>

        <flux:select wire:model.live="state" data-test="activity-state-filter">
            <flux:select.option value="">{{ __('All') }}</flux:select.option>
            <flux:select.option value="in_flight">{{ __('In flight') }}</flux:select.option>
            <flux:select.option value="succeeded">{{ __('Succeeded') }}</flux:select.option>
            <flux:select.option value="failed">{{ __('Failed') }}</flux:select.option>
            <flux:select.option value="canceled">{{ __('Canceled') }}</flux:select.option>
        </flux:select>
    </div>

    @if ($this->inFlightCount > 0)
        <div wire:poll.3s class="contents mt-4">
            <x-ops.in-flight variant="card" :label="__(':count runs in flight', ['count' => $this->inFlightCount])" data-test="activity-in-flight-bar" />
        </div>
    @endif

    @if ($this->runs->isEmpty() && $this->type === null && $this->state === null)
        <div class="mt-8 flex flex-col items-center justify-center rounded-xl border border-dashed border-zinc-300 px-6 py-16 text-center dark:border-zinc-700" data-test="activity-empty-state">
            <flux:icon.clock variant="solid" class="size-10 text-zinc-400 dark:text-zinc-500" />
            <flux:heading level="2" class="mt-4">{{ __('No runs yet') }}</flux:heading>
            <flux:text class="mt-2 max-w-sm">
                {{ __('Runs will appear here once you start a backup, restore, verification, or deployment.') }}
            </flux:text>
        </div>
    @else
        <div @if ($this->inFlightCount > 0) wire:poll.3s @endif class="mt-6 overflow-hidden rounded-xl px-4 ring-1 ring-zinc-800/10 dark:ring-white/20" data-test="activity-table-wrapper">
            <flux:table>
                <flux:table.columns>
                    <flux:table.column>{{ __('Type') }}</flux:table.column>
                    <flux:table.column>{{ __('Run') }}</flux:table.column>
                    <flux:table.column>{{ __('Server') }}</flux:table.column>
                    <flux:table.column>{{ __('Status') }}</flux:table.column>
                    <flux:table.column>{{ __('Progress') }}</flux:table.column>
                    <flux:table.column>{{ __('Started') }}</flux:table.column>
                    <flux:table.column>{{ __('Duration') }}</flux:table.column>
                </flux:table.columns>

                <flux:table.rows>
                    @forelse ($this->runs as $item)
                        <flux:table.row :key="$item->type->value . '-' . $item->id">
                            <flux:table.cell>
                                <flux:badge color="zinc">{{ $item->type->label() }}</flux:badge>
                            </flux:table.cell>
                            <flux:table.cell>
                                <flux:link :href="$item->url" wire:navigate>
                                    {{ $item->title }}
                                    @if ($item->context !== '')
                                        <span class="text-zinc-500">· {{ $item->context }}</span>
                                    @endif
                                </flux:link>
                            </flux:table.cell>
                            <flux:table.cell>{{ $item->serverName }}</flux:table.cell>
                            <flux:table.cell>
                                <flux:badge :color="$item->badgeColor">{{ $item->statusLabel }}</flux:badge>
                            </flux:table.cell>
                            <flux:table.cell>
                                @if (in_array($item->type, [RunType::BACKUP, RunType::RESTORE]) && $item->progressPercent !== null)
                                    <flux:progress style="--flux-progress-percentage: {{ max(0, min(100, $item->progressPercent)) }}%" role="progressbar" aria-valuemin="0" aria-valuemax="100" aria-valuenow="{{ round($item->progressPercent) }}" />
                                    <div class="text-zinc-500 dark:text-zinc-400 text-sm">
                                        {{ round($item->progressPercent) }}% · {{ ByteSize::from($item->progressBytesDone)->toNullableHuman() }} / {{ ByteSize::from($item->progressTotalBytes)->toNullableHuman() }}
                                    </div>
                                @elseif ($item->isInFlight())
                                    {{ __('Preparing…') }}
                                @else
                                    —
                                @endif
                            </flux:table.cell>
                            <flux:table.cell class="whitespace-nowrap">
                                {{ $item->startedAt?->diffForHumans() ?? '—' }}
                            </flux:table.cell>
                            <flux:table.cell class="whitespace-nowrap">
                                @php
                                    $durationSeconds = null;
                                    if ($item->startedAt !== null) {
                                        $durationEnd = $item->completedAt ?? now();
                                        $durationSeconds = (int) $item->startedAt->diffInSeconds($durationEnd, true);
                                    }
                                @endphp
                                @if ($durationSeconds === null)
                                    —
                                @elseif ($durationSeconds >= 60)
                                    {{ (int) floor($durationSeconds / 60) }}m {{ $durationSeconds % 60 }}s
                                @else
                                    {{ $durationSeconds }}s
                                @endif
                            </flux:table.cell>
                        </flux:table.row>
                    @empty
                        <flux:table.row>
                            <flux:table.cell colspan="7">{{ __('No runs match the current filters') }}</flux:table.cell>
                        </flux:table.row>
                    @endforelse
                </flux:table.rows>
            </flux:table>
        </div>

        @if ($this->runs->hasPages())
            <div class="mt-4">
                {{ $this->runs->links() }}
            </div>
        @endif
    @endif
</section>
