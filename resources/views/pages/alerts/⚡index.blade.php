<?php

use App\Models\Alert;
use App\Support\ByteSize;
use Flux\Flux;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Component;
use Livewire\WithPagination;

new #[Title('Alerts')] class extends Component {
    use WithPagination;

    /**
     * The alert id whose delete-confirmation modal is currently open, or null.
     */
    public ?int $confirmingDeleteAlertId = null;

    /**
     * The alert id whose dismiss-confirmation modal is currently open, or null.
     */
    public ?int $confirmingDismissAlertId = null;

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
     * A dismissal row for the same (server_id, dedup_key) marks the row as
     * "dismissed" (muted, acknowledged) while keeping it visible and deletable.
     *
     * @return \Illuminate\Contracts\Pagination\LengthAwarePaginator<int, Alert>
     */
    #[Computed]
    public function alerts(): \Illuminate\Contracts\Pagination\LengthAwarePaginator
    {
        $serverIds = Auth::user()?->servers()->pluck('id') ?? collect();

        return Alert::query()
            ->whereIn('alerts.server_id', $serverIds)
            ->with('server')
            ->select('alerts.*')
            ->selectRaw('exists (select 1 from alert_dismissals d where d.server_id = alerts.server_id and d.dedup_key = alerts.dedup_key) as is_dismissed')
            ->orderBy('alerts.created_at', 'desc')
            ->orderBy('alerts.id', 'desc')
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
     * Open (or toggle closed) the delete-confirmation modal for an alert row.
     */
    public function confirmDeleteAlert(int $alertId): void
    {
        $this->confirmingDeleteAlertId = $this->confirmingDeleteAlertId === $alertId ? null : $alertId;
        $this->confirmingDismissAlertId = null;
    }

    /**
     * Open (or toggle closed) the dismiss-confirmation modal for an alert row.
     */
    public function confirmDismissAlert(int $alertId): void
    {
        $this->confirmingDismissAlertId = $this->confirmingDismissAlertId === $alertId ? null : $alertId;
        $this->confirmingDeleteAlertId = null;
    }

    /**
     * Delete one alert belonging to the authenticated user.
     *
     * Authorization runs through the alert's owning-server update policy
     * (AlertPolicy delegates to the server owner), so a user can only remove
     * alerts on servers they own.
     *
     * Deliberately no audit entry: deleting an alert is cosmetic cleanup of a
     * display record, not a domain or coverage decision. Coverage decisions go
     * through exclusion and stay audited (audit action `backup_exclusion.exclude`).
     */
    public function deleteAlert(int $alertId): void
    {
        $alert = Alert::findOrFail($alertId);
        $this->authorize('update', $alert);

        $alert->delete();

        unset($this->alerts, $this->hasAlerts);

        $this->confirmingDeleteAlertId = null;

        Flux::toast(variant: 'success', text: __('Alert deleted.'));
    }

    /**
     * Dismiss a coverage-gap alert by silencing its dedup key for this server.
     *
     * Authorization runs through the alert's owning-server update policy (same
     * as delete). SERVER_UNREACHABLE is rejected: config/alerts.php documents the
     * diagnosed 9-day invisibility precedent — an unreachable server must keep
     * nagging daily until reachable, and it self-clears on recovery. Alerts with
     * no dedup_key cannot be silenced safely.
     *
     * No audit entry: deleting/dismissing an alert is notification management.
     * Coverage decisions go through exclusion and stay audited (backup_exclusion.exclude).
     */
    public function dismissAlert(int $alertId): void
    {
        $alert = Alert::findOrFail($alertId);
        $this->authorize('update', $alert);

        if ($alert->alert_type === \App\Enums\AlertType::SERVER_UNREACHABLE || $alert->dedup_key === null || $alert->dedup_key === '') {
            Flux::toast(variant: 'danger', text: __('This alert cannot be dismissed.'));

            $this->confirmingDismissAlertId = null;

            return;
        }

        \App\Models\AlertDismissal::query()->firstOrCreate([
            'server_id' => $alert->server_id,
            'dedup_key' => $alert->dedup_key,
        ]);

        unset($this->alerts, $this->hasAlerts);

        $this->confirmingDismissAlertId = null;

        Flux::toast(variant: 'success', text: __('Alert dismissed.'));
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
                    <flux:table.column align="end" sticky class="bg-white dark:bg-midnight-navy"><span class="sr-only">{{ __('Actions') }}</span></flux:table.column>
                </flux:table.columns>

                <flux:table.rows>
                    @forelse ($this->alerts as $alert)
                        <flux:table.row :key="$alert->id" @class(['opacity-60' => (bool) $alert->is_dismissed])>
                            <flux:table.cell>
                                <div class="flex flex-wrap items-center gap-2">
                                    <flux:badge class="inline-flex items-center gap-1 rounded-full px-2 py-0.5 text-xs font-medium {{ \App\Support\BadgeColors::classFor($this->alertBadgeColor($alert)) }} bg-transparent">
                                        {{ $alert->alert_type->label() }}
                                    </flux:badge>
                                    @if ($alert->is_dismissed)
                                        <flux:badge data-test="alert-dismissed" class="inline-flex items-center gap-1 rounded-full px-2 py-0.5 text-xs font-medium {{ \App\Support\BadgeColors::classFor('zinc') }} bg-transparent">
                                            {{ __('Dismissed') }}
                                        </flux:badge>
                                    @endif
                                </div>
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
                            <flux:table.cell align="end" sticky class="whitespace-nowrap bg-white dark:bg-midnight-navy">
                                <div class="flex flex-col items-end gap-1 sm:flex-row sm:items-center sm:justify-end">
                                    @unless ($alert->is_dismissed)
                                        @if (in_array($alert->alert_type, [\App\Enums\AlertType::REQUIRED_MOUNT_GONE, \App\Enums\AlertType::NEW_MOUNTS, \App\Enums\AlertType::NEW_APPS], true) && $alert->dedup_key)
                                            <x-row-action icon="bell-slash" wire:click="confirmDismissAlert({{ $alert->id }})" data-test="alert-dismiss">
                                                {{ __('Dismiss') }}
                                            </x-row-action>
                                        @endif
                                    @endunless
                                    <x-row-action danger icon="trash" wire:click="confirmDeleteAlert({{ $alert->id }})" data-test="alert-delete">
                                        {{ __('Delete') }}
                                    </x-row-action>
                                </div>
                            </flux:table.cell>
                        </flux:table.row>
                    @empty
                        <flux:table.row>
                            <flux:table.cell colspan="5">{{ __('No alerts to show') }}</flux:table.cell>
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

    <flux:modal name="confirm-delete-alert" class="max-w-lg" wire:model="confirmingDeleteAlertId" @close="$set('confirmingDeleteAlertId', null)">
        @php
            $deleteAlert = $this->confirmingDeleteAlertId ? \App\Models\Alert::find($this->confirmingDeleteAlertId) : null;
        @endphp
        @if ($deleteAlert)
            <div class="space-y-6">
                <div>
                    <flux:heading size="lg">{{ __('Delete this alert?') }}</flux:heading>

                    <flux:subheading class="mt-2">
                        {{ __('You are about to delete') }} <strong>{{ $deleteAlert->message }}</strong>.
                    </flux:subheading>
                </div>

                <div class="flex justify-end space-x-2 rtl:space-x-reverse">
                    <flux:modal.close>
                        <flux:button variant="filled" data-test="alert-delete-cancel">{{ __('Cancel') }}</flux:button>
                    </flux:modal.close>

                    <flux:button wire:click="deleteAlert({{ $deleteAlert->id }})" variant="danger" data-test="alert-delete-confirm">
                        {{ __('Delete') }}
                    </flux:button>
                </div>
            </div>
        @endif
    </flux:modal>

    <flux:modal name="confirm-dismiss-alert" class="max-w-lg" wire:model="confirmingDismissAlertId" @close="$set('confirmingDismissAlertId', null)">
        @php
            $dismissAlert = $this->confirmingDismissAlertId ? \App\Models\Alert::find($this->confirmingDismissAlertId) : null;
        @endphp
        @if ($dismissAlert)
            <div class="space-y-6">
                <div>
                    <flux:heading size="lg">{{ __('Dismiss this alert?') }}</flux:heading>

                    <flux:subheading class="mt-2">
                        {{ __('You are about to dismiss') }} <strong>{{ $dismissAlert->message }}</strong>. {{ __('It will stay muted for this server until the coverage gap resolves and reappears.') }}
                    </flux:subheading>
                </div>

                <div class="flex justify-end space-x-2 rtl:space-x-reverse">
                    <flux:modal.close>
                        <flux:button variant="filled" data-test="alert-dismiss-cancel">{{ __('Cancel') }}</flux:button>
                    </flux:modal.close>

                    <flux:button wire:click="dismissAlert({{ $dismissAlert->id }})" variant="primary" data-test="alert-dismiss-confirm">
                        {{ __('Dismiss') }}
                    </flux:button>
                </div>
            </div>
        @endif
    </flux:modal>
</section>
