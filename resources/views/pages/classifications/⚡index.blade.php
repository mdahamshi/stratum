<?php

use App\Enums\DataNature;
use App\Enums\Tier;
use App\Models\Classification;
use App\Models\Server;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Title('Classification Results')] class extends Component {
    public ?string $dataNatureFilter = null;
    public ?string $tierFilter = null;

    /**
     * The authenticated user's servers, each with its storage items and
     * classifications. Scoped to the owning user — never a global query.
     *
     * @return Collection<int, Server>
     */
    #[Computed]
    public function servers(): Collection
    {
        return Server::query()
            ->where('user_id', Auth::id())
            ->with([
                'storageItems.classifications',
                'storageItems.application',
            ])
            ->orderBy('name')
            ->get()
            ->each(function (Server $server): void {
                $this->authorize('view', $server);
            });
    }

    /**
     * Apply data_nature filter to a query builder if set.
     */
    private function applyDataNatureFilter($query): void
    {
        if ($this->dataNatureFilter !== null) {
            $query->where('data_nature', $this->dataNatureFilter);
        }
    }

    /**
     * Apply tier filter to a query builder if set.
     */
    private function applyTierFilter($query): void
    {
        if ($this->tierFilter !== null) {
            $query->where('tier', $this->tierFilter);
        }
    }

    /**
     * Get filtered classifications for a storage item.
     *
     * @return Collection<int, Classification>
     */
    public function filteredClassifications($storageItem): Collection
    {
        $query = $storageItem->classifications();

        $this->applyDataNatureFilter($query);
        $this->applyTierFilter($query);

        return $query->get();
    }
};
?>

<section class="w-full">
    <div class="flex items-center justify-between">
        <div>
            <flux:heading level="1" class="mb-2">{{ __('Classification Results') }}</flux:heading>
            <flux:subheading>{{ __('Per-volume classification: data nature, tier, confidence, and reason') }}</flux:subheading>
        </div>
    </div>

    <div class="mt-6 flex flex-wrap gap-3">
        <flux:select wire:model.live="dataNatureFilter" class="w-48">
            <flux:select.option value="">{{ __('All data natures') }}</flux:select.option>
            @foreach (DataNature::cases() as $nature)
                <flux:select.option value="{{ $nature->value }}">{{ $nature->label() }}</flux:select.option>
            @endforeach
        </flux:select>

        <flux:select wire:model.live="tierFilter" class="w-48">
            <flux:select.option value="">{{ __('All tiers') }}</flux:select.option>
            @foreach (Tier::cases() as $tier)
                <flux:select.option value="{{ $tier->value }}">{{ $tier->label() }}</flux:select.option>
            @endforeach
        </flux:select>
    </div>

    @forelse ($this->servers as $server)
        <div class="mt-8">
            <div class="flex items-center gap-3 mb-3">
                <flux:heading level="2">
                    <flux:link :href="route('servers.show', $server)" wire:navigate>{{ $server->name }}</flux:link>
                </flux:heading>
                <flux:text class="text-zinc-400">{{ $server->hostname }}</flux:text>
            </div>

            @php
                $filteredItems = $server->storageItems->filter(function ($item) {
                    return $this->filteredClassifications($item)->isNotEmpty();
                });
            @endphp

            @if ($filteredItems->isEmpty())
                <flux:callout variant="info" icon="information-circle">
                    {{ __('No classifications match the current filters for this server.') }}
                </flux:callout>
            @else
                <div class="overflow-hidden rounded-xl px-4 ring-1 ring-zinc-800/10 dark:ring-white/20">
                    <flux:table>
                        <flux:table.columns>
                            <flux:table.column>{{ __('Application') }}</flux:table.column>
                            <flux:table.column>{{ __('Mount path') }}</flux:table.column>
                            <flux:table.column>{{ __('Data nature') }}</flux:table.column>
                            <flux:table.column>{{ __('Tier') }}</flux:table.column>
                            <flux:table.column align="end">{{ __('Confidence') }}</flux:table.column>
                            <flux:table.column>{{ __('Reason') }}</flux:table.column>
                        </flux:table.columns>

                        <flux:table.rows>
                            @foreach ($filteredItems as $item)
                                @php
                                    $classifications = $this->filteredClassifications($item);
                                @endphp
                                @foreach ($classifications as $classification)
                                    <flux:table.row :key="$classification->id">
                                        <flux:table.cell>{{ $item->application?->name ?? '—' }}</flux:table.cell>
                                        <flux:table.cell>{{ $item->mount_path }}</flux:table.cell>
                                        <flux:table.cell>
                                            <flux:badge :color="$classification->data_nature->badgeColor()">
                                                {{ $classification->data_nature->label() }}
                                            </flux:badge>
                                        </flux:table.cell>
                                        <flux:table.cell>
                                            <flux:badge :color="$classification->tier->badgeColor()">
                                                {{ $classification->tier->label() }}
                                            </flux:badge>
                                        </flux:table.cell>
                                        <flux:table.cell align="end">
                                            @if ($classification->confidence !== null)
                                                {{ $classification->confidence }}%
                                            @else
                                                —
                                            @endif
                                        </flux:table.cell>
                                        <flux:table.cell>
                                            <span class="font-mono text-xs text-zinc-500 dark:text-zinc-400">
                                                {{ $classification->reason }}
                                            </span>
                                        </flux:table.cell>
                                    </flux:table.row>
                                @endforeach
                            @endforeach
                        </flux:table.rows>
                    </flux:table>
                </div>
            @endif
        </div>
    @empty
        <div class="mt-8 flex flex-col items-center justify-center rounded-xl border border-dashed border-zinc-300 px-6 py-16 text-center dark:border-zinc-700">
            <flux:icon.magnifying-glass variant="solid" class="size-10 text-zinc-400 dark:text-zinc-500" />

            <flux:heading level="2" class="mt-4">{{ __('No classification results yet') }}</flux:heading>

            <flux:text class="mt-2 max-w-sm">
                {{ __('Add a server and run a discovery scan to generate classification results for its storage items.') }}
            </flux:text>

            <flux:button :href="route('servers.create')" variant="primary" class="mt-6" wire:navigate>
                <flux:icon.plus variant="mini" />
                {{ __('Add a server') }}
            </flux:button>
        </div>
    @endforelse
</section>
