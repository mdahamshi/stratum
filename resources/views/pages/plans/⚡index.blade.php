<?php

use App\Enums\Policy;
use App\Models\BackupPlan;
use App\Models\Server;
use App\Services\PlanFinalization;
use App\Support\ByteSize;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Title('Backup Plans')] class extends Component {
    /**
     * The authenticated user's servers, each with its LATEST backup plan
     * plus the plan's items and their storage items with applications.
     *
     * @return Collection<int, Server>
     */
    #[Computed]
    public function servers(): Collection
    {
        return Server::query()
            ->where('user_id', Auth::id())
            ->with([
                'backupPlans' => fn ($q) => $q->latest('id')->limit(1),
                'backupPlans.items.storageItem.application',
            ])
            ->orderBy('name')
            ->get()
            ->each(function (Server $server): void {
                $this->authorize('view', $server);
            });
    }

    public function finalize(int $planId): void
    {
        $plan = BackupPlan::findOrFail($planId);
        $this->authorize('update', $plan);

        try {
            app(PlanFinalization::class)->finalize($plan);
            $this->dispatch('toast', text: 'Plan finalized', variant: 'success');
        } catch (\App\Exceptions\PlanBlockedException $e) {
            $this->dispatch('toast', text: $e->getMessage(), variant: 'error');
        } catch (\LogicException) {
            $this->dispatch('toast', text: 'Plan was already finalized', variant: 'warning');
        }

        unset($this->servers);
    }
}
?>

<section class="w-full">
    <div class="flex items-center justify-between">
        <div>
            <flux:heading level="1" class="mb-2">{{ __('Backup Plans') }}</flux:heading>
            <flux:subheading>{{ __('Per-server latest backup plan manifest with policy breakdown') }}</flux:subheading>
        </div>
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
                    $plan = $server->backupPlans->first();
                @endphp

                @if ($plan === null)
                    <flux:callout variant="info" icon="information-circle">
                        {{ __('This server has no backup plan yet.') }}
                    </flux:callout>
                @else
                    @php
                        $blockingItems = app(PlanFinalization::class)->blockingItems($plan);
                        $reviewItems = $plan->items->where('policy', Policy::REVIEW);
                    @endphp

                    <div class="mt-4 grid grid-cols-2 md:grid-cols-4 gap-4">
                    <div class="rounded-lg bg-zinc-50 p-4 dark:bg-zinc-800/50">
                        <flux:heading level="4" class="text-sm font-medium text-zinc-500 dark:text-zinc-400">
                            {{ __('Required') }}
                        </flux:heading>
                        <div class="mt-1 flex items-baseline gap-2">
                            <flux:badge :color="Policy::REQUIRED->badgeColor()" class="text-sm">
                                {{ \App\Support\ByteSize::from($plan->required_size_bytes)->toNullableHuman() }}
                            </flux:badge>
                        </div>
                    </div>

                    <div class="rounded-lg bg-zinc-50 p-4 dark:bg-zinc-800/50">
                        <flux:heading level="4" class="text-sm font-medium text-zinc-500 dark:text-zinc-400">
                            {{ __('Excluded') }}
                        </flux:heading>
                        <div class="mt-1 flex items-baseline gap-2">
                            <flux:badge :color="Policy::EXCLUDE->badgeColor()" class="text-sm">
                                {{ \App\Support\ByteSize::from($plan->excluded_size_bytes)->toNullableHuman() }}
                            </flux:badge>
                        </div>
                    </div>

                    <div class="rounded-lg bg-zinc-50 p-4 dark:bg-zinc-800/50">
                        <flux:heading level="4" class="text-sm font-medium text-zinc-500 dark:text-zinc-400">
                            {{ __('Review') }}
                        </flux:heading>
                        <div class="mt-1 flex items-baseline gap-2">
                            <flux:badge :color="Policy::REVIEW->badgeColor()" class="text-sm">
                                {{ \App\Support\ByteSize::from($plan->review_size_bytes)->toNullableHuman() }}
                            </flux:badge>
                        </div>
                    </div>

                    <div class="rounded-lg bg-zinc-50 p-4 dark:bg-zinc-800/50">
                        <flux:heading level="4" class="text-sm font-medium text-zinc-500 dark:text-zinc-400">
                            {{ __('Unknown') }}
                        </flux:heading>
                        <div class="mt-1 flex items-baseline gap-2">
                            <flux:badge :color="Policy::ASK->badgeColor()" class="text-sm">
                                {{ \App\Support\ByteSize::from($plan->unknown_size_bytes)->toNullableHuman() }}
                            </flux:badge>
                        </div>
                    </div>
</div>

                    @if ($reviewItems->isNotEmpty())
                        <flux:callout variant="warning" class="w-full mt-2" data-test="review-items">
                            <div class="flex items-start gap-2">
                                <flux:icon.exclamation-triangle variant="solid" class="size-5 shrink-0 mt-0.5 text-amber-500" />
                                <div>
                                    <p class="font-medium">
                                        {{ __('This plan includes :count regenerable path(s) flagged for review — they don\'t block finalization because rebuild cost is real:', ['count' => $reviewItems->count()]) }}
                                    </p>
                                    <div class="mt-1 font-mono text-xs text-zinc-600 dark:text-zinc-400">
                                        {{ $reviewItems->take(5)->map(fn ($item) => $item->mount_path)->join(', ') }}
                                        @if ($reviewItems->count() > 5)
                                            {{ '… +'.($reviewItems->count() - 5).' more' }}
                                        @endif
                                    </div>
                                </div>
                            </div>
                        </flux:callout>
                    @endif

                    <div class="mt-4 flex items-center gap-3 flex-wrap">
    @if ($plan->finalized_at !== null)
        <flux:badge color="green" data-test="finalization-status">
            {{ __('Finalized') }}
        </flux:badge>
    @else
        @if ($blockingItems->isNotEmpty())
            <flux:badge color="red" data-test="finalization-status">
                {{ __('Blocked') }}
            </flux:badge>

            <flux:callout variant="danger" class="w-full mt-2" data-test="blocking-items">
                <div class="flex items-start gap-2">
                    <flux:icon.exclamation-triangle variant="solid" class="size-5 shrink-0 mt-0.5 text-red-500" />
                    <div>
                        <p class="font-medium">
                            {{ __('This plan can\'t be finalized yet — :count UNKNOWN item(s) need classification:', ['count' => $blockingItems->count()]) }}
                        </p>
                        <div class="mt-1 font-mono text-xs text-zinc-600 dark:text-zinc-400">
                            {{ $blockingItems->take(5)->map(fn ($item) => $item->mount_path)->join(', ') }}
                            @if ($blockingItems->count() > 5)
                                {{ '… +'.($blockingItems->count() - 5).' more' }}
                            @endif
                        </div>
                    </div>
                </div>
            </flux:callout>
        @else
            <flux:badge color="amber" data-test="finalization-status">
                {{ __('Review pending') }}
            </flux:badge>

            <flux:modal.trigger name="finalize-plan-{{ $plan->id }}">
                <flux:button
                    variant="primary"
                    data-test="finalize-plan-{{ $plan->id }}"
                >
                    {{ __('Finalize plan') }}
                </flux:button>
            </flux:modal.trigger>
        @endif
    @endif
</div>

                <div class="mt-6 overflow-hidden rounded-xl px-4 ring-1 ring-zinc-800/10 dark:ring-white/20">
                    <flux:table>
                        <flux:table.columns>
                            <flux:table.column>{{ __('Application') }}</flux:table.column>
                            <flux:table.column>{{ __('Mount path') }}</flux:table.column>
                            <flux:table.column>{{ __('Policy') }}</flux:table.column>
                            <flux:table.column align="end">{{ __('Size') }}</flux:table.column>
                            <flux:table.column>{{ __('Reason') }}</flux:table.column>
                        </flux:table.columns>

                        <flux:table.rows>
                            @foreach ($plan->items as $item)
                                <flux:table.row :key="$item->id">
                                    <flux:table.cell>{{ $item->storageItem->application?->name ?? '—' }}</flux:table.cell>
                                    <flux:table.cell>{{ $item->mount_path }}</flux:table.cell>
                                    <flux:table.cell>
                                        <div class="flex items-center gap-2">
                                            <flux:badge :color="$item->policy->badgeColor()">
                                                {{ $item->policy->label() }}
                                            </flux:badge>
                                            @if ($item->policy === Policy::REVIEW)
                                                <flux:icon.arrow-path variant="mini" class="size-4 text-amber-500" data-test="review-row-{{ $item->id }}" />
                                            @endif
                                        </div>
                                    </flux:table.cell>
                                    <flux:table.cell align="end">
                                        <span class="font-mono text-sm">
                                            {{ \App\Support\ByteSize::from($item->size_bytes)->toNullableHuman() }}
                                        </span>
                                    </flux:table.cell>
                                    <flux:table.cell>
                                        <span class="font-mono text-xs text-zinc-500 dark:text-zinc-400">
                                            {{ $item->reason }}
                                        </span>
                                    </flux:table.cell>
                                </flux:table.row>
                            @endforeach
                        </flux:table.rows>
                    </flux:table>
                </div>

                @if ($plan->finalized_at === null && $blockingItems->isEmpty())
                    <flux:modal name="finalize-plan-{{ $plan->id }}" class="max-w-lg">
                        <form wire:submit="finalize({{ $plan->id }})" class="space-y-6">
                            <div>
                                <flux:heading size="lg">{{ __('Finalize this plan?') }}</flux:heading>

                                <flux:subheading>
                                    {{ __('This will lock the manifest in for the server <strong>:server</strong>. The plan will be marked as finalized and scheduled backups will use this exact policy set. UNKNOWN items (ASK policy) would block this action — there are currently none.', ['server' => $server->name]) }}
                                </flux:subheading>
                            </div>

                            <div class="flex justify-end space-x-2 rtl:space-x-reverse">
                                <flux:modal.close>
                                    <flux:button variant="filled">{{ __('Cancel') }}</flux:button>
                                </flux:modal.close>

                                <flux:button variant="primary" type="submit" loading="finalize" data-test="confirm-finalize-plan-{{ $plan->id }}">
                                    {{ __('Finalize plan') }}
                                </flux:button>
                            </div>
                        </form>
                    </flux:modal>
                @endif
            @endif
        </div>
    @empty
        <div class="mt-8 flex flex-col items-center justify-center rounded-xl border border-dashed border-zinc-300 px-6 py-16 text-center dark:border-zinc-700">
            <flux:icon.archive-box variant="solid" class="size-10 text-zinc-400 dark:text-zinc-500" />

            <flux:heading level="2" class="mt-4">{{ __('No backup plans yet') }}</flux:heading>

            <flux:text class="mt-2 max-w-sm">
                {{ __('Add a server and run a discovery scan to generate backup plans for its storage.') }}
            </flux:text>

            <flux:button :href="route('servers.create')" variant="primary" class="mt-6" wire:navigate data-test="add-first-server">
                <flux:icon.plus variant="mini" />
                {{ __('Add your first server') }}
            </flux:button>
        </div>
    @endforelse
</section>