<?php

use App\Enums\Policy;
use App\Models\BackupPlan;
use App\Models\Server;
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

                <div class="mt-4 flex items-center gap-3">
                    @if ($plan->finalized_at === null)
                        <flux:badge color="amber" data-test="finalization-status">
                            {{ __('Review pending') }}
                        </flux:badge>
                    @else
                        <flux:badge color="green" data-test="finalization-status">
                            {{ __('Finalized') }}
                        </flux:badge>
                    @endif
                    @if ($plan->blocked_reason)
                        <flux:badge color="red" class="text-xs">
                            {{ $plan->blocked_reason }}
                        </flux:badge>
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
                                        <flux:badge :color="$item->policy->badgeColor()">
                                            {{ $item->policy->label() }}
                                        </flux:badge>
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
?>