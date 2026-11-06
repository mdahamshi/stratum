@props([
    'application' => null,
    'isStacked' => false,
    'editingApplicationId' => null,
    'editingName' => '',
    'editingNameHint' => null,
    'applicationDefaults' => [],
    'pendingIdentityProposals' => [],
    'identityCandidateSelection' => [],
    'isExcluded' => false,
])

@php
    $proposal = $pendingIdentityProposals->firstWhere('application_id', $application->id);
    $candidates = $proposal?->candidateApplications ?? collect();
    $isEditing = $editingApplicationId === $application->id;
    $defaultName = $applicationDefaults[$application->container_name ?? ''] ?? $application->displayName();
@endphp

<flux:table.row :key="$application->id">
    <flux:table.cell data-test="application-name">
        @if ($isEditing)
            <div class="flex flex-col gap-2 sm:flex-row sm:items-center sm:gap-2">
                <div class="flex flex-col w-full sm:w-auto flex-1">
                    <flux:input wire:model.live="editingName" class="w-full" data-test="application-name-input" />
                    @if ($editingNameHint !== null)
                        <flux:text class="mt-1 text-sm text-red-600 dark:text-red-400" data-test="application-name-hint">{{ $editingNameHint }}</flux:text>
                    @endif
                </div>
                <flux:button wire:click="saveApplicationName" variant="primary" size="sm" class="w-full sm:w-auto" data-test="application-save">
                    {{ __('Save') }}
                </flux:button>
                <flux:button wire:click="cancelEditing" variant="outline" size="sm" class="w-full sm:w-auto" data-test="application-cancel">
                    {{ __('Cancel') }}
                </flux:button>
                @if ($application->name_override !== null)
                    <flux:button wire:click="resetApplicationName({{ $application->id }})" variant="outline" size="sm" class="w-full sm:w-auto" data-test="application-reset">
                        {{ __('Reset') }}
                    </flux:button>
                @endif
            </div>
        @else
            {{ $application->displayName() }}
        @endif

        {{-- Identity confirmation prompt for new applications with pending proposals --}}
        @if ($proposal && $candidates->isNotEmpty())
            <div class="mt-3 p-3 bg-amber-50 dark:bg-amber-950/40 rounded-lg border border-amber-200 dark:border-amber-900" data-test="identity-prompt">
                <div class="flex flex-col gap-2 sm:flex-row sm:items-center sm:justify-between sm:gap-2">
                    <div class="flex items-center gap-2">
                        <flux:badge color="amber" data-test="identity-badge">{{ __('Needs confirmation') }}</flux:badge>
                        <flux:text class="text-sm text-amber-800 dark:text-amber-200">
                            {{ __('Looks like a redeploy of') }}
                            @if ($candidates->count() === 1)
                                <strong>{{ $candidates->first()->displayName() }}</strong>.
                            @else
                                <strong>{{ $candidates->map(fn($c) => $c->displayName())->join(', ') }}</strong>.
                            @endif
                            {{ __('Same app?') }}
                        </flux:text>
                    </div>

                    <div class="flex flex-col gap-2 sm:flex-row sm:items-center sm:gap-2">
                        @if ($candidates->count() > 1)
                            {{-- Multiple candidates: show select --}}
                            <flux:select wire:model="identityCandidateSelection.{{ $proposal->id }}" class="w-full sm:w-auto min-w-[160px]" data-test="identity-candidate-select" placeholder="{{ __('Select candidate') }}">
                                @foreach ($candidates as $candidate)
                                    <flux:select.option value="{{ $candidate->id }}">{{ $candidate->displayName() }}</flux:select.option>
                                @endforeach
                            </flux:select>
                        @endif
                        {{-- Single candidate: no input needed; fallback in confirmApplicationIdentity() handles it --}}

                        <flux:button wire:click="confirmApplicationIdentity({{ $proposal->id }})" variant="primary" size="sm" data-test="identity-confirm">
                            {{ __('Confirm') }}
                        </flux:button>

                        <flux:button wire:click="rejectApplicationIdentity({{ $proposal->id }})" variant="outline" size="sm" data-test="identity-reject">
                            {{ __('Reject') }}
                        </flux:button>
                    </div>
                </div>
            </div>
        @endif
    </flux:table.cell>

    <flux:table.cell>
        @if ($application->container_name)
            <div class="font-mono text-sm">{{ $application->container_name }}</div>
        @endif
        @if ($application->image)
            <div class="text-sm text-zinc-500 dark:text-zinc-400 truncate max-w-xs">{{ $application->image }}</div>
        @endif
    </flux:table.cell>

    <flux:table.cell>
        @if (!$isEditing)
            @if (!$isStacked)
                {{-- Standalone applications have exclude/include actions --}}
                <div class="flex flex-col gap-1 sm:flex-row sm:items-center sm:gap-2">
                    {{-- Exclude/Include application action --}}
                    @if ($isExcluded)
                        <flux:button wire:click="confirmIncludeApplication({{ $application->id }})" variant="outline" size="sm" data-test="application-include-backups" icon="archive-box">
                            {{ __('Include in backups') }}
                        </flux:button>
                    @else
                        <flux:button wire:click="confirmExcludeApplication({{ $application->id }})" variant="outline" size="sm" data-test="application-exclude-backups" icon="archive-box">
                            {{ __('Exclude from backups') }}
                        </flux:button>
                    @endif

                    <flux:button wire:click="startEditing({{ $application->id }})" variant="outline" size="sm" data-test="application-edit">
                        {{ __('Edit') }}
                    </flux:button>
                </div>

                @if ($isExcluded)
                    <flux:badge color="amber" size="sm" class="mt-1 sm:mt-0 shrink-0">
                        {{ __('Excluded from backups') }}
                    </flux:badge>
                @endif
            @else
                {{-- Stacked applications only have edit action --}}
                <flux:button wire:click="startEditing({{ $application->id }})" variant="outline" size="sm" data-test="application-edit">
                    {{ __('Edit') }}
                </flux:button>
            @endif
        @endif
    </flux:table.cell>
</flux:table.row>
