<?php

use App\Enums\ProxmoxGuestType;
use App\Models\BackupPlan;
use App\Models\DiskLayoutAdvisory;
use App\Models\RecoveryScore;
use App\Models\Server;
use App\Models\VerificationRun;
use Illuminate\Support\Collection;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Title('Verification')] class extends Component {
    public Server $server;

    public function mount(Server $server): void
    {
        $this->authorize('view', $server);

        $this->server = $server;
    }

    /**
     * Latest RecoveryScore for the server (may be null).
     */
    #[Computed]
    public function score(): ?RecoveryScore
    {
        return $this->server->recoveryScores()->latest('calculated_at')->first();
    }

    /**
     * Verification runs for the server, newest first.
     *
     * @return Collection<int, VerificationRun>
     */
    #[Computed]
    public function runs(): Collection
    {
        return $this->server->verificationRuns()->latest('created_at')->get();
    }

    /**
     * DiskLayoutAdvisories for the server's storage items that have a restore-safety result.
     *
     * @return Collection<int, DiskLayoutAdvisory>
     */
    #[Computed]
    public function advisories(): Collection
    {
        $storageItemIds = $this->server->storageItems()->pluck('id')->toArray();

        if ($storageItemIds === []) {
            return collect();
        }

        return DiskLayoutAdvisory::query()
            ->whereIn('storage_item_id', $storageItemIds)
            ->whereNotNull('last_restore_safety_result_id')
            ->with(['storageItem', 'lastRestoreSafetyResult'])
            ->get();
    }

    /**
     * Latest finalized backup plan for the server (for unknown data line on score card).
     */
    #[Computed]
    public function latestPlan(): ?BackupPlan
    {
        return $this->server->backupPlans()
            ->whereNotNull('finalized_at')
            ->latest('finalized_at')
            ->first();
    }
};
?>

<section class="w-full">
    <flux:breadcrumbs class="mb-4">
        <flux:breadcrumbs.item :href="route('servers.index')" wire:navigate>{{ __('Servers') }}</flux:breadcrumbs.item>
        <flux:breadcrumbs.item :href="route('servers.show', $server)" wire:navigate>{{ $server->name }}</flux:breadcrumbs.item>
        <flux:breadcrumbs.item>{{ __('Verification') }}</flux:breadcrumbs.item>
    </flux:breadcrumbs>

    <flux:heading level="1" class="mb-2">{{ $server->name }}</flux:heading>
    <flux:subheading>{{ __('Verification') }}</flux:subheading>

    {{-- Recovery Score Card --}}
    <div class="mt-8">
        @if ($this->score)
            <x-recovery-score-card :score="$this->score" :plan="$this->latestPlan" />
        @else
            <flux:card class="p-6 text-center" data-test="empty-score">
                <flux:icon.information-circle variant="mini" class="mx-auto text-zinc-400 mb-2" />
                <flux:heading level="3" class="mb-1">{{ __('No Recovery Score available') }}</flux:heading>
                <flux:text class="text-zinc-500">{{ __('Run a verification to generate a score.') }}</flux:text>
            </flux:card>
        @endif
    </div>

    {{-- Verification Run History --}}
    <div class="mt-10">
        <flux:heading level="2" class="mb-3">{{ __('Verification History') }}</flux:heading>

        @if ($this->runs->isNotEmpty())
            <div class="overflow-hidden rounded-xl px-4 ring-1 ring-zinc-800/10 dark:ring-white/20">
                <flux:table>
                    <flux:table.columns>
                        <flux:table.column>{{ __('Kind') }}</flux:table.column>
                        <flux:table.column>{{ __('Status') }}</flux:table.column>
                        <flux:table.column align="end">{{ __('RTO') }}</flux:table.column>
                        <flux:table.column align="end">{{ __('Started') }}</flux:table.column>
                        <flux:table.column align="end">{{ __('Completed') }}</flux:table.column>
                    </flux:table.columns>

                    <flux:table.rows>
                        @foreach ($this->runs as $run)
                            <flux:table.row :key="$run->id">
                                <flux:table.cell>{{ $run->kind->label() }}</flux:table.cell>
                                <flux:table.cell>
                                    <flux:badge :color="$run->status->badgeColor()">{{ $run->status->label() }}</flux:badge>
                                </flux:table.cell>
                                <flux:table.cell align="end">
                                    @if ($run->rto_seconds !== null)
                                        @php
                                            $minutes = (int) floor($run->rto_seconds / 60);
                                            $seconds = $run->rto_seconds % 60;
                                            $rtoFormatted = $minutes . 'm' . str_pad($seconds, 2, '0', STR_PAD_LEFT) . 's';
                                        @endphp
                                        {{ $rtoFormatted }}
                                    @else
                                        <span class="text-zinc-400">—</span>
                                    @endif
                                </flux:table.cell>
                                <flux:table.cell align="end">
                                    {{ $run->started_at?->diffForHumans() ?? '—' }}
                                </flux:table.cell>
                                <flux:table.cell align="end">
                                    {{ $run->completed_at?->diffForHumans() ?? '—' }}
                                </flux:table.cell>
                            </flux:table.row>
                        @endforeach
                    </flux:table.rows>
                </flux:table>
            </div>
        @else
            <flux:card class="p-6 text-center" data-test="empty-runs">
                <flux:icon.information-circle variant="mini" class="mx-auto text-zinc-400 mb-2" />
                <flux:heading level="3" class="mb-1">{{ __('No verification runs recorded') }}</flux:heading>
                <flux:text class="text-zinc-500">{{ __('Run a verification to see history here.') }}</flux:text>
            </flux:card>
        @endif
    </div>

    {{-- Restore-Safety Check --}}
    <div class="mt-10">
        <flux:heading level="2" class="mb-3">{{ __('Restore-Safety Check') }}</flux:heading>

        @if ($this->advisories->isNotEmpty())
            @foreach ($this->advisories as $advisory)
                @php
                    $result = $advisory->lastRestoreSafetyResult;
                    $guestType = $advisory->proxmox_guest_type;
                    $statusColor = $result?->status?->badgeColor() ?? 'zinc';
                    $statusLabel = $result?->status?->label() ?? '—';
                @endphp

                <flux:card class="mb-4 overflow-hidden">
                    <div class="p-4">
                        <div class="flex items-start justify-between gap-4">
                            <div>
                                <flux:heading level="3">{{ $advisory->storageItem->name }}</flux:heading>
                                <flux:text>{{ $advisory->storageItem->mount_path }}</flux:text>
                            </div>
                            <div class="flex items-center gap-2">
                                <flux:badge :color="$guestType === ProxmoxGuestType::VM ? 'indigo' : 'violet'">
                                    {{ $guestType === ProxmoxGuestType::VM ? 'VM' : 'LXC' }}
                                </flux:badge>
                                <flux:badge :color="$statusColor">{{ $statusLabel }}</flux:badge>
                            </div>
                        </div>

                        @if ($result)
                            <div class="mt-4 grid gap-4 sm:grid-cols-2">
                                <div>
                                    <flux:text class="text-xs uppercase tracking-wide text-zinc-400">{{ __('Run kind') }}</flux:text>
                                    <flux:heading level="4" class="mt-1">{{ $result->kind->label() }}</flux:heading>
                                </div>
                                <div>
                                    <flux:text class="text-xs uppercase tracking-wide text-zinc-400">{{ __('Started') }}</flux:text>
                                    <flux:heading level="4" class="mt-1">{{ $result->started_at?->diffForHumans() ?? '—' }}</flux:heading>
                                </div>
                                <div>
                                    <flux:text class="text-xs uppercase tracking-wide text-zinc-400">{{ __('Completed') }}</flux:text>
                                    <flux:heading level="4" class="mt-1">{{ $result->completed_at?->diffForHumans() ?? '—' }}</flux:heading>
                                </div>
                                @if ($result->rto_seconds !== null)
                                    <div>
                                        <flux:text class="text-xs uppercase tracking-wide text-zinc-400">{{ __('RTO') }}</flux:text>
                                        @php
                                            $minutes = (int) floor($result->rto_seconds / 60);
                                            $seconds = $result->rto_seconds % 60;
                                            $rtoFormatted = $minutes . 'm' . str_pad($seconds, 2, '0', STR_PAD_LEFT) . 's';
                                        @endphp
                                        <flux:heading level="4" class="mt-1">{{ $rtoFormatted }}</flux:heading>
                                    </div>
                                @endif
                            </div>

                            @if ($result->results && is_array($result->results))
                                <div class="mt-4">
                                    <flux:text class="text-xs uppercase tracking-wide text-zinc-400">{{ __('Details') }}</flux:text>
                                    <pre class="mt-2 max-h-48 overflow-auto rounded-lg bg-zinc-900/10 p-3 font-mono text-xs leading-relaxed text-zinc-800 dark:bg-zinc-900 dark:text-zinc-100">{{ json_encode($result->results, JSON_PRETTY_PRINT) }}</pre>
                                </div>
                            @endif
                        @endif
                    </div>
                </flux:card>
            @endforeach
        @else
            <flux:card class="p-6 text-center" data-test="empty-advisories">
                <flux:icon.information-circle variant="mini" class="mx-auto text-zinc-400 mb-2" />
                <flux:heading level="3" class="mb-1">{{ __('No restore-safety checks available') }}</flux:heading>
                <flux:text class="text-zinc-500">
                    {{ __('Restore-safety checks appear here after running a verified restore on a Proxmox guest with escalated paths.') }}
                </flux:text>
            </flux:card>
        @endif
    </div>
</section>