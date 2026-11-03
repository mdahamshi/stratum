<?php

use App\Enums\DataNature;
use App\Enums\MountType;
use App\Enums\Tier;
use App\Models\Classification;
use App\Models\Server;
use App\Models\StorageItem;
use App\Models\UserClassificationCorrection;
use App\Services\Classification\ClassificationResolution;
use App\Services\Classification\CuratedRuleSnippetGenerator;
use App\Services\PathSignatureBuilder;
use Flux\Flux;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use App\Support\ByteSize;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Title('Classification Results')] class extends Component {
    public array $promotingCorrectionIds = [];

    public function mount(): void
    {
        $this->promotingCorrectionIds = [];
    }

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
            ->with(['storageItems.classifications', 'storageItems.application'])
            ->orderBy('name')
            ->get()
            ->each(function (Server $server): void {
                $this->authorize('view', $server);
            });
    }

    /**
     * Count of UNRESOLVED (Tier::UNKNOWN + DataNature::UNRESOLVED) classifications per server
     * that do NOT already have a user correction.
     *
     * Used to conditionally render the per-server "Resolve N unresolved…" control.
     * Keyed by server id for O(1) lookup in the blade view.
     *
     * @return array<int, int>
     */
    #[Computed]
    public function unresolvedCountPerServer(): array
    {
        $resolution = $this->classificationResolution;
        $counts = [];
        foreach ($this->servers as $server) {
            $count = $server->storageItems->map(fn($item) => $resolution->latestFor($item))->filter(fn($c) => $c !== null && $c->tier === Tier::UNKNOWN && $c->data_nature === DataNature::UNRESOLVED)->filter(fn($c) => !$this->correctedNatures->has(PathSignatureBuilder::forItem($c->storageItem)))->count();
            $counts[$server->id] = $count;
        }

        return $counts;
    }

    /**
     * The authenticated user's existing corrections, keyed by path_signature.
     *
     * A single DB query backs both the "already resolved" row state and the
     * action's update-in-place collision check. Values are the cast DataNature
     * so the resolved badge can name the user's chosen nature.
     *
     * @return Collection<string, DataNature>
     */
    #[Computed]
    public function correctedNatures(): Collection
    {
        return UserClassificationCorrection::query()
            ->where('user_id', Auth::id())
            ->get(['path_signature', 'data_nature'])
            ->mapWithKeys(
                fn(UserClassificationCorrection $correction): array => [
                    $correction->path_signature => $correction->data_nature,
                ],
            );
    }

    /**
     * The authenticated user's resolution log — all their corrections with full
     * audit context, ordered newest first (classification-model.md §5).
     *
     * This is the read-side surfacing for GF-4a; the write/promote half
     * (curated-rule snippet generation) is implemented here via
     * promoteSnippet() / togglePromote().
     *
     * Eager-loads the full chain needed for promote-to-rule snippet generation:
     * sourceClassificationResolution -> storageItem -> application
     *
     * @return Collection<int, UserClassificationCorrection>
     */
    #[Computed]
    public function resolutionLog(): Collection
    {
        return UserClassificationCorrection::query()->where('user_id', Auth::id())->with('sourceClassificationResolution.storageItem.application')->latest('id')->get();
    }

    /**
     * ClassificationResolution service instance using the current user's corrections.
     */
    #[Computed]
    public function classificationResolution(): ClassificationResolution
    {
        return new ClassificationResolution($this->correctedNatures);
    }

    /**
     * Curated rule promotion snippets for the resolution log, keyed by correction id.
     *
     * Returns null when the correction's chain cannot resolve an application slug
     * (bare mount_path, missing source classification, etc.). This is memoized
     * per-request via the Computed attribute — display only, never writes config.
     *
     * @return array<int, string|null>
     */
    #[Computed]
    public function promoteSnippet(): array
    {
        $generator = new CuratedRuleSnippetGenerator();
        $snippets = [];

        foreach ($this->resolutionLog as $correction) {
            $snippets[$correction->id] = $generator->generate($correction);
        }

        return $snippets;
    }

    /**
     * Toggle the curated rule snippet display for a resolution log entry.
     */
    public function togglePromote(int $correctionId): void
    {
        $this->promotingCorrectionIds = in_array($correctionId, $this->promotingCorrectionIds, true) ? array_values(array_diff($this->promotingCorrectionIds, [$correctionId])) : [...$this->promotingCorrectionIds, $correctionId];
    }

    /**
     * Check if a correction's snippet is currently being promoted (visible).
     */
    public function isPromoting(int $correctionId): bool
    {
        return in_array($correctionId, $this->promotingCorrectionIds, true);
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
            <flux:heading level="1" class="mb-2">{{ __('Classification Results') }}</flux:heading>
            <flux:subheading>{{ __('Per-volume classification: data nature, tier, confidence, and reason') }}
            </flux:subheading>
        </div>
    </div>

    <div class="mt-8 overflow-x-auto rounded-xl px-4 ring-1 ring-zinc-800/10 dark:ring-white/20" tabindex="0" role="region" aria-label="{{ __('Servers') }}">
        @if ($this->servers->isEmpty())
            {{-- Empty state - no servers --}}
            <div class="mt-8 flex flex-col items-center justify-center rounded-xl border border-dashed border-zinc-300 px-6 py-16 text-center dark:border-zinc-700">
                <flux:icon.magnifying-glass variant="solid" class="size-10 text-zinc-400 dark:text-zinc-500" />

                <flux:heading level="2" class="mt-4">{{ __('No classification results yet') }}</flux:heading>

                <flux:text class="mt-2 max-w-sm">
                    {{ __('Add a server and run a discovery scan to generate classification results for its storage items.') }}
                </flux:text>

                <flux:button :href="route('servers.create')" variant="primary" class="mt-6" wire:navigate data-test="add-first-server">
                    <flux:icon.plus variant="mini" />
                    {{ __('Add a server') }}
                </flux:button>
            </div>
        @else
            {{-- Server list table --}}
            <flux:table class="min-w-[48rem]">
                <flux:table.columns>
                    <flux:table.column>{{ __('Name') }}</flux:table.column>
                    <flux:table.column>{{ __('Hostname') }}</flux:table.column>
                    <flux:table.column>{{ __('Classified') }}</flux:table.column>
                    <flux:table.column>{{ __('Unresolved') }}</flux:table.column>
                    <flux:table.column>{{ __('Last classified') }}</flux:table.column>
                    <flux:table.column align="end">{{ __('Actions') }}</flux:table.column>
                </flux:table.columns>

                <flux:table.rows>
                    @foreach ($this->servers as $server)
                        @php
                            $resolution = $this->classificationResolution;
                            $classifiedCount = $server->storageItems->map(fn($item) => $resolution->latestFor($item))->filter()->count();
                            $unresolvedCount = $this->unresolvedCountPerServer[$server->id] ?? 0;
                            $lastClassified = $server->storageItems->map(fn($item) => $resolution->latestFor($item))->filter()->max('created_at');
                        @endphp
                        <flux:table.row :key="$server->id">
                            <flux:table.cell>
                                <flux:link :href="route('servers.classifications', $server)" wire:navigate data-test="classification-link-{{ $server->id }}">
                                    {{ $server->name }}
                                </flux:link>
                            </flux:table.cell>
                            <flux:table.cell>{{ $server->hostname }}</flux:table.cell>
                            <flux:table.cell data-test="classified-count-{{ $server->id }}">{{ $classifiedCount }}</flux:table.cell>
                            <flux:table.cell data-test="unresolved-count-{{ $server->id }}">
                                @if ($unresolvedCount > 0)
                                    <flux:link :href="route('servers.classifications', $server)" wire:navigate data-test="unresolved-link-{{ $server->id }}">
                                        {{ $unresolvedCount }}
                                    </flux:link>
                                @else
                                    {{ $unresolvedCount }}
                                @endif
                            </flux:table.cell>
                            <flux:table.cell data-test="last-classified-{{ $server->id }}">
                                @if ($lastClassified)
                                    {{ $lastClassified->diffForHumans() }}
                                @else
                                    —
                                @endif
                            </flux:table.cell>
                            <flux:table.cell align="end">
                                <flux:link :href="route('servers.classifications', $server)" wire:navigate variant="ghost">
                                    {{ __('View') }}
                                </flux:link>
                            </flux:table.cell>
                        </flux:table.row>
                    @endforeach
                </flux:table.rows>
            </flux:table>
        @endif
    </div>

    <section class="w-full mt-16">
        <div class="flex items-center justify-between">
            <div>
                <flux:heading level="2" class="mb-2">{{ __('Resolution log') }}</flux:heading>
                <flux:subheading>
                    {{ __('Your personal classification corrections. This log feeds curated-rule growth over time — review any entry as a curated rule via the Promote column.') }}
                </flux:subheading>
            </div>
        </div>

        @if ($this->resolutionLog->isEmpty())
            <div class="mt-6 flex flex-col items-center justify-center rounded-xl border border-dashed border-zinc-300 px-6 py-16 text-center dark:border-zinc-700">
                <flux:icon.clipboard class="size-10 text-zinc-400 dark:text-zinc-500" />
                <flux:heading level="3" class="mt-4">{{ __('No corrections yet') }}</flux:heading>
                <flux:text class="mt-2 max-w-sm">
                    {{ __('Resolve an UNKNOWN classification, confirm a LIKELY one, or override a CONFIDENT/LIKELY row to populate your resolution log.') }}
                </flux:text>
            </div>
        @else
            <div class="mt-6 overflow-x-auto rounded-xl px-4 ring-1 ring-zinc-800/10 dark:ring-white/20" tabindex="0" role="region" aria-label="{{ __('Resolution log') }}">
                <flux:table class="min-w-[64rem]">
                    <flux:table.columns>
                        <flux:table.column>{{ __('Path signature') }}</flux:table.column>
                        <flux:table.column>{{ __('Data nature') }}</flux:table.column>
                        <flux:table.column>{{ __('Original tier') }}</flux:table.column>
                        <flux:table.column align="end">{{ __('Size') }}</flux:table.column>
                        <flux:table.column>{{ __('Mount type') }}</flux:table.column>
                        <flux:table.column>{{ __('Host OS') }}</flux:table.column>
                        <flux:table.column>{{ __('Application') }}</flux:table.column>
                        <flux:table.column>{{ __('Created') }}</flux:table.column>
                        <flux:table.column>{{ __('Promote') }}</flux:table.column>
                    </flux:table.columns>

                    <flux:table.rows>
                        @foreach ($this->resolutionLog as $correction)
                            <flux:table.row :key="$correction->id">
                                <flux:table.cell>
                                    <span class="font-mono text-xs">{{ $correction->path_signature }}</span>
                                </flux:table.cell>
                                <flux:table.cell>
                                    <flux:badge class="inline-flex items-center gap-1 rounded-full px-2 py-0.5 text-xs font-medium {{ $badgeColorMap[$correction->data_nature->badgeColor()] ?? 'text-zinc-600 dark:text-zinc-400' }} bg-transparent">
                                        {{ $correction->data_nature->label() }}
                                    </flux:badge>
                                </flux:table.cell>
                                <flux:table.cell>
                                    <flux:badge class="inline-flex items-center gap-1 rounded-full px-2 py-0.5 text-xs font-medium {{ $badgeColorMap[$correction->original_tier->badgeColor()] ?? 'text-zinc-600 dark:text-zinc-400' }} bg-transparent">
                                        {{ $correction->original_tier->label() }}
                                    </flux:badge>
                                </flux:table.cell>
                                <flux:table.cell align="end">
                                    {{ ByteSize::from($correction->size_bytes)->toNullableHuman() }}
                                </flux:table.cell>
                                <flux:table.cell>
                                    {{ $correction->mount_type?->label() ?? '—' }}
                                </flux:table.cell>
                                <flux:table.cell>{{ $correction->host_os ?? '—' }}</flux:table.cell>
                                <flux:table.cell>{{ $correction->host_application ?? '—' }}</flux:table.cell>
                                <flux:table.cell>
                                    {{ $correction->created_at->diffForHumans() }}
                                </flux:table.cell>
                                <flux:table.cell>
                                    @php
                                        $snippet = $this->promoteSnippet[$correction->id] ?? null;
                                    @endphp
                                    @if ($snippet !== null)
                                        <flux:button size="xs" variant="outline" wire:click="togglePromote({{ $correction->id }})" data-test="promote-button">
                                            {{ $this->isPromoting($correction->id) ? __('Hide snippet') : __('Review as curated rule') }}
                                        </flux:button>
                                    @else
                                        <flux:text class="text-zinc-400 text-xs">
                                            {{ __('Resolve a path from a live scan to enable promotion') }}
                                        </flux:text>
                                    @endif
                                </flux:table.cell>
                            </flux:table.row>
                            @if (($this->promoteSnippet[$correction->id] ?? null) !== null)
                                <flux:table.row :key="'promote-'.$correction->id" class="{{ $this->isPromoting($correction->id) ? '' : 'hidden' }}">
                                    <flux:table.cell :colspan="9">
                                        <pre class="bg-zinc-900 text-zinc-100 text-xs p-3 rounded overflow-x-auto font-mono whitespace-pre-wrap break-words">{{ $this->promoteSnippet[$correction->id] }}</pre>
                                    </flux:table.cell>
                                </flux:table.row>
                            @endif
                        @endforeach
                    </flux:table.rows>
                </flux:table>
            </div>
        @endif
    </section>
</section>
