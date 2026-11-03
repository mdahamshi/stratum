<?php

use App\Enums\AuditAction;
use App\Enums\AuditResult;
use App\Models\AuditLog;
use App\Models\User;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Title('Audit Log')] class extends Component {
    public ?int $filterUserId = null;
    public ?string $filterAction = null;
    public ?string $filterResult = null;
    public ?string $filterDate = null;

    public function mount(): void
    {
        if (!Auth::user()?->isOwner()) {
            abort(403);
        }
    }

    /**
     * The authenticated user's own audit log entries, newest first.
     * Scoped to the owning user — never a global query. Entries with a null
     * user_id (failed logins, lockouts) belong to no tenant and are invisible
     * on every tenant's page.
     *
     * @return Collection<int, AuditLog>
     */
    #[Computed]
    public function entries(): Collection
    {
        $query = AuditLog::query()->where('user_id', Auth::id())->with('user')->latest('created_at');

        if ($this->filterUserId) {
            $query->where('user_id', $this->filterUserId);
        }

        if ($this->filterAction) {
            $query->where('action', $this->filterAction);
        }

        if ($this->filterResult) {
            $query->where('result', $this->filterResult);
        }

        if ($this->filterDate) {
            $query->whereDate('created_at', $this->filterDate);
        }

        return $query->get();
    }

    /**
     * The viewing user for the user filter dropdown.
     * Scoped to the owning user — never a global query.
     *
     * @return Collection<int, User>
     */
    #[Computed]
    public function users(): Collection
    {
        return User::query()
            ->where('id', Auth::id())
            ->orderBy('name')
            ->get(['id', 'name']);
    }

    /**
     * All audit actions for the action filter dropdown.
     *
     * @return array<string, string>
     */
    #[Computed]
    public function actions(): array
    {
        return array_combine(array_map(fn(AuditAction $a) => $a->value, AuditAction::cases()), array_map(fn(AuditAction $a) => $a->label(), AuditAction::cases()));
    }

    /**
     * All audit results for the result filter dropdown.
     *
     * @return array<string, string>
     */
    #[Computed]
    public function results(): array
    {
        return [
            AuditResult::SUCCESS->value => AuditResult::SUCCESS->label(),
            AuditResult::FAILURE->value => AuditResult::FAILURE->label(),
        ];
    }

    /**
     * Get the badge color for an audit result.
     */
    public function resultBadgeColor(AuditResult $result): string
    {
        return match ($result) {
            AuditResult::SUCCESS => 'green',
            AuditResult::FAILURE => 'red',
        };
    }

    /**
     * Reset all filters.
     */
    public function resetFilters(): void
    {
        $this->reset(['filterUserId', 'filterAction', 'filterResult', 'filterDate']);
    }
};

?>

<section class="w-full">
    <flux:breadcrumbs class="mb-4">
        <flux:breadcrumbs.item :href="route('profile.edit')" wire:navigate>{{ __('Settings') }}</flux:breadcrumbs.item>
        <flux:breadcrumbs.item>{{ __('Audit Log') }}</flux:breadcrumbs.item>
    </flux:breadcrumbs>

    <flux:heading level="1" class="mb-2">{{ __('Audit Log') }}</flux:heading>
    <flux:subheading>{{ __('Audit trail of the actions on your account') }}</flux:subheading>

    <div class="mt-8 w-full max-w-4xl space-y-8">
        <flux:card class="p-6">
            <flux:heading level="2" class="mb-1">{{ __('Filters') }}</flux:heading>
            <flux:text class="mb-4">{{ __('Narrow the audit log by user, action, result, or date') }}</flux:text>

            <div class="flex flex-col md:flex-row gap-3 mb-6">
                <flux:select wire:model="filterUserId" :label="__('User')" class="w-full md:w-[200px]">
                    <option value="">{{ __('All users') }}</option>
                    @foreach ($this->users as $user)
                        <option value="{{ $user->id }}">{{ $user->name }}</option>
                    @endforeach
                </flux:select>

                <flux:select wire:model="filterAction" :label="__('Action')" class="w-full md:w-[200px]">
                    <option value="">{{ __('All actions') }}</option>
                    @foreach ($this->actions as $value => $label)
                        <option value="{{ $value }}">{{ $label }}</option>
                    @endforeach
                </flux:select>

                <flux:select wire:model="filterResult" :label="__('Result')" class="w-full md:w-[200px]">
                    <option value="">{{ __('All results') }}</option>
                    @foreach ($this->results as $value => $label)
                        <option value="{{ $value }}">{{ $label }}</option>
                    @endforeach
                </flux:select>

                <flux:input wire:model="filterDate" :label="__('Date')" type="date" placeholder="{{ __('Select date') }}" class="w-full md:w-[200px]" />
            </div>

            @if ($this->filterUserId || $this->filterAction || $this->filterResult || $this->filterDate)
                <flux:button variant="ghost" size="sm" wire:click="resetFilters">
                    {{ __('Clear filters') }}
                </flux:button>
            @endif
        </flux:card>

        <div class="overflow-x-auto rounded-xl px-4 ring-1 ring-zinc-800/10 dark:ring-white/20" tabindex="0" role="region" aria-label="Audit log">
            <flux:table class="min-w-[48rem]">
                <flux:table.columns>
                    <flux:table.column>{{ __('User') }}</flux:table.column>
                    <flux:table.column>{{ __('Action') }}</flux:table.column>
                    <flux:table.column>{{ __('Resource') }}</flux:table.column>
                    <flux:table.column>{{ __('Timestamp') }}</flux:table.column>
                    <flux:table.column>{{ __('IP') }}</flux:table.column>
                    <flux:table.column align="end">{{ __('Result') }}</flux:table.column>
                </flux:table.columns>

                <flux:table.rows>
                    @forelse ($this->entries as $entry)
                        <flux:table.row :key="$entry->id">
                            <flux:table.cell>
                                @if ($entry->user)
                                    {{ $entry->user->name }}
                                @else
                                    <flux:text class="text-zinc-400 dark:text-zinc-500">{{ __('System') }}</flux:text>
                                @endif
                            </flux:table.cell>
                            <flux:table.cell>
                                <flux:badge variant="subtle">{{ $entry->action->label() }}</flux:badge>
                            </flux:table.cell>
                            <flux:table.cell class="font-mono text-sm">{{ $entry->resource_label }}</flux:table.cell>
                            <flux:table.cell class="whitespace-nowrap">{{ $entry->created_at->diffForHumans() }}
                            </flux:table.cell>
                            <flux:table.cell>
                                @if ($entry->ip_address)
                                    <span class="font-mono text-sm">{{ $entry->ip_address }}</span>
                                @else
                                    <flux:text class="text-zinc-400 dark:text-zinc-500">{{ __('—') }}</flux:text>
                                @endif
                            </flux:table.cell>
                            <flux:table.cell align="end">
                                <flux:badge :color="$this->resultBadgeColor($entry->result)">
                                    {{ $entry->result->label() }}
                                </flux:badge>
                            </flux:table.cell>
                        </flux:table.row>
                    @empty
                        <flux:table.row>
                            <flux:table.cell colspan="6" class="text-center py-8">
                                <flux:icon name="magnifying-glass" class="size-12 text-zinc-300 dark:text-zinc-600 mx-auto mb-4" />
                                <flux:heading level="3" class="mb-2">{{ __('No audit log entries') }}
                                </flux:heading>
                                <flux:text class="text-zinc-500 dark:text-zinc-400">
                                    {{ __('No entries match the current filters.') }}
                                </flux:text>
                            </flux:table.cell>
                        </flux:table.row>
                    @endforelse
                </flux:table.rows>
            </flux:table>
        </div>
    </div>
</section>
