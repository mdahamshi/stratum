<?php

use App\Enums\AuditAction;
use App\Enums\AuditResult;
use App\Models\Report;
use App\Models\Server;
use App\Services\AuditLogger;
use App\Services\Reports\ReportExporter;
use Flux\Flux;
use Illuminate\Support\Js;
use Illuminate\Support\Str;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Title('Report')] class extends Component {
    public Server $server;
    public Report $report;
    public bool $showDeleteModal = false;

    public function mount(Server $server, Report $report): void
    {
        // Ensure report belongs to this server
        if ($report->server_id !== $server->id) {
            abort(404);
        }

        // Owner-only via policy; foreign ids 404
        if (! auth()->user()?->can('view', $report)) {
            abort(404);
        }

        $this->server = $server;
        $this->report = $report;
    }

    public function deleteReport(AuditLogger $audit): void
    {
        $this->authorize('delete', $this->report);

        $reportId = $this->report->id;
        $serverId = $this->server->id;
        $serverName = $this->server->name;
        $reportCreatedAt = $this->report->created_at;

        $this->report->delete();

        $audit->record(
            AuditAction::REPORT_DELETED,
            AuditResult::SUCCESS,
            Report::class,
            $reportId,
            "Report from {$reportCreatedAt->diffForHumans()}",
            ['server_id' => $serverId]
        );

        Flux::toast(variant: 'success', text: __('Report deleted.'));

        $this->redirectRoute('servers.verification', [$this->server], navigate: true);
    }

    public function downloadHtml(ReportExporter $exporter, AuditLogger $audit)
    {
        $this->authorize('view', $this->report);

        $reportId = $this->report->id;
        $serverId = $this->server->id;
        $serverName = $this->server->name;

        $audit->record(
            AuditAction::REPORT_EXPORTED,
            AuditResult::SUCCESS,
            Report::class,
            $reportId,
            "HTML export of {$serverName}",
            ['format' => 'html', 'server_id' => $serverId]
        );

        $filename = 'stratum-' . Str::slug($serverName) . '-' . $this->report->created_at->format('Y-m-d.Hi') . '.html';

        return response()->streamDownload(
            fn () => print($exporter->html($this->report)),
            $filename,
            ['Content-Type' => 'text/html; charset=UTF-8']
        );
    }

    public function downloadJson(ReportExporter $exporter, AuditLogger $audit)
    {
        $this->authorize('view', $this->report);

        $reportId = $this->report->id;
        $serverId = $this->server->id;
        $serverName = $this->server->name;

        $audit->record(
            AuditAction::REPORT_EXPORTED,
            AuditResult::SUCCESS,
            Report::class,
            $reportId,
            "JSON export of {$serverName}",
            ['format' => 'json', 'server_id' => $serverId]
        );

        $filename = 'stratum-' . Str::slug($serverName) . '-' . $this->report->created_at->format('Y-m-d.Hi') . '.json';

        return response()->streamDownload(
            fn () => print($exporter->json($this->report)),
            $filename,
            ['Content-Type' => 'application/json; charset=UTF-8']
        );
    }

    public function copyMarkdown(ReportExporter $exporter, AuditLogger $audit)
    {
        $this->authorize('view', $this->report);

        $reportId = $this->report->id;
        $serverId = $this->server->id;
        $serverName = $this->server->name;

        $audit->record(
            AuditAction::REPORT_EXPORTED,
            AuditResult::SUCCESS,
            Report::class,
            $reportId,
            "Markdown export of {$serverName}",
            ['format' => 'markdown', 'server_id' => $serverId]
        );

        $markdown = $exporter->markdown($this->report);

        return $this->js("navigator.clipboard.writeText(" . Js::from($markdown) . ").then(() => { window.dispatchEvent(new CustomEvent('report-markdown-copied')); });");
    }

    public function closeDeleteModal(): void
    {
        $this->showDeleteModal = false;
    }

    #[Computed]
    public function payload(): array
    {
        return $this->report->payload ?? [];
    }

    #[Computed]
    public function hasScore(): bool
    {
        return isset($this->payload['score']);
    }

    #[Computed]
    public function generatedAt(): string
    {
        return $this->report->created_at->diffForHumans();
    }

    #[Computed]
    public function stratumVersion(): ?string
    {
        return $this->report->stratum_version;
    }
};
?>

<section class="w-full">
    <flux:breadcrumbs class="mb-4">
        <flux:breadcrumbs.item :href="route('servers.index')" wire:navigate>{{ __('Servers') }}</flux:breadcrumbs.item>
        <flux:breadcrumbs.item :href="route('servers.show', $server)" wire:navigate>{{ $server->name }}</flux:breadcrumbs.item>
        <flux:breadcrumbs.item :href="route('servers.verification', $server)" wire:navigate>{{ __('Verification') }}</flux:breadcrumbs.item>
        <flux:breadcrumbs.item>{{ __('Report') }}</flux:breadcrumbs.item>
    </flux:breadcrumbs>

    <div class="flex items-center justify-between mb-4">
        <div>
            <flux:heading level="1" class="mb-1">{{ $server->name }}</flux:heading>
            <flux:subheading>{{ __('Report generated :time', ['time' => $this->generatedAt]) }}</flux:subheading>
        </div>
        <div class="flex items-center gap-2">
            @if ($this->stratumVersion !== null)
                <flux:badge variant="outline" class="text-xs">{{ $this->stratumVersion }}</flux:badge>
            @endif
            <flux:button variant="outline" wire:click="downloadHtml" data-test="download-html">
                <flux:icon name="arrow-down-tray" variant="mini" />
                {{ __('Download HTML') }}
            </flux:button>
            <flux:button variant="outline" wire:click="downloadJson" data-test="download-json">
                <flux:icon name="arrow-down-tray" variant="mini" />
                {{ __('Download JSON') }}
            </flux:button>
            <flux:button variant="outline" wire:click="copyMarkdown" data-test="copy-markdown" x-on:report-markdown-copied.window="copied = true; setTimeout(() => copied = false, 2000)" x-data="{ copied: false }">
                <flux:icon name="clipboard-document" variant="mini" />
                <span x-show="!copied">{{ __('Copy Markdown') }}</span>
                <span x-show="copied" class="text-emerald-600 dark:text-emerald-400">{{ __('Copied') }}</span>
            </flux:button>
            <flux:modal.trigger name="confirm-report-delete">
                <flux:button variant="danger" data-test="delete-report-trigger">
                    <flux:icon.trash variant="mini" />
                    {{ __('Delete report') }}
                </flux:button>
            </flux:modal.trigger>
        </div>
    </div>

    {{-- Score Section --}}
    <div class="mt-6">
        <flux:heading level="2" class="mb-3">{{ __('Recovery Score') }}</flux:heading>
        @if ($this->hasScore)
            @php
                $score = $this->payload['score'];
                $components = $score['components'] ?? [];
            @endphp
            <div class="rounded-xl border border-zinc-200 bg-white p-6 shadow-sm dark:border-zinc-700 dark:bg-zinc-900">
                <div class="mb-6 text-center">
                    <div class="text-5xl font-bold tracking-tight text-zinc-900 dark:text-white">
                        {{ $score['total'] }}<span class="text-2xl font-normal text-zinc-400">/100</span>
                    </div>
                    <div class="mt-1 text-sm text-zinc-500">{{ __('Recovery Score') }}</div>
                </div>

                <div class="space-y-3">
                    @foreach ([
                        ['label' => __('Backup completed'), 'key' => 'backup'],
                        ['label' => __('DB dump integrity'), 'key' => 'db_dump'],
                        ['label' => __('Persistent volumes backed up'), 'key' => 'persistent_volumes'],
                        ['label' => __('Derived data correctly excluded'), 'key' => 'derived_excluded'],
                        ['label' => __('Restore-safety procedure verified'), 'key' => 'restore_safety'],
                        ['label' => __('Verified restore test passed'), 'key' => 'verified_restore'],
                    ] as $component)
                        @php
                            $value = $components[$component['key']] ?? null;
                            $state = match(true) {
                                $value === null => 'na',
                                $value > 0 => 'pass',
                                default => 'fail',
                            };
                        @endphp
                        <div class="flex items-center justify-between gap-3">
                            <span class="text-sm text-zinc-700 dark:text-zinc-300">{{ $component['label'] }}</span>
                            <div class="flex items-center gap-2">
                                @if ($state === 'pass')
                                    <span class="inline-flex items-center gap-1 text-sm font-medium text-emerald-600 dark:text-emerald-400">
                                        <flux:icon.check-circle variant="mini" />
                                        {{ __('Pass') }}
                                    </span>
                                @elseif ($state === 'fail')
                                    <span class="inline-flex items-center gap-1 text-sm font-medium text-red-600 dark:text-red-400">
                                        <flux:icon.x-circle variant="mini" />
                                        {{ __('Fail') }}
                                    </span>
                                @else
                                    <span class="inline-flex items-center gap-1 text-sm font-medium text-zinc-400 dark:text-zinc-500">
                                        {{ __('N/A') }}
                                    </span>
                                @endif
                            </div>
                        </div>
                    @endforeach
                </div>

                @if ($score['staleness_capped'] ?? false)
                    <div class="mt-4 rounded-lg bg-amber-50 p-3 text-sm text-amber-800 dark:bg-amber-900/20 dark:text-amber-300">
                        {{ __('Capped at 50 — restore not verified within 2× the scheduled test interval') }}
                    </div>
                @endif

                @if (($score['unknown_data_penalty'] ?? 0) > 0)
                    <div class="mt-3 rounded-lg bg-zinc-50 p-3 text-sm text-zinc-600 dark:bg-zinc-800 dark:text-zinc-400">
                        {{ '−' . $score['unknown_data_penalty'] }}
                    </div>
                @endif
            </div>
        @else
            <flux:card class="p-6 text-center" data-test="no-score">
                <flux:icon.information-circle variant="mini" class="mx-auto text-zinc-400 mb-2" />
                <flux:heading level="3" class="mb-1">{{ __('No score yet') }}</flux:heading>
                <flux:text class="text-zinc-500">{{ __('No Recovery Score was available when this report was generated.') }}</flux:text>
            </flux:card>
        @endif
    </div>

    {{-- Latest Backup Section --}}
    <div class="mt-6">
        <flux:heading level="2" class="mb-3">{{ __('Latest Backup') }}</flux:heading>
        @if (isset($this->payload['latest_backup']))
            @php $backup = $this->payload['latest_backup']; @endphp
            <flux:card class="p-4">
                <div class="grid gap-4 sm:grid-cols-2">
                    <div>
                        <flux:text class="text-xs uppercase tracking-wide text-zinc-400">{{ __('Status') }}</flux:text>
                        <flux:heading level="4" class="mt-1">
                            <flux:badge :color="$backup['status'] === 'completed' ? 'emerald' : 'red'">
                                {{ ucfirst($backup['status']) }}
                            </flux:badge>
                        </flux:heading>
                    </div>
                    <div>
                        <flux:text class="text-xs uppercase tracking-wide text-zinc-400">{{ __('Completed') }}</flux:heading>
                        <flux:heading level="4" class="mt-1">{{ $backup['finished_at'] ? \Carbon\Carbon::parse($backup['finished_at'])->diffForHumans() : '—' }}</flux:heading>
                    </div>
                </div>
            </flux:card>
        @else
            <flux:card class="p-6 text-center" data-test="not-measured">
                <flux:icon.information-circle variant="mini" class="mx-auto text-zinc-400 mb-2" />
                <flux:heading level="3" class="mb-1">{{ __('Not measured') }}</flux:heading>
                <flux:text class="text-zinc-500">{{ __('No backup data was available when this report was generated.') }}</flux:text>
            </flux:card>
        @endif
    </div>

    {{-- DB Dump Section --}}
    <div class="mt-6">
        <flux:heading level="2" class="mb-3">{{ __('Database Dump Integrity') }}</flux:heading>
        @if (isset($this->payload['db_dump']))
            @php $dbDump = $this->payload['db_dump']; @endphp
            <flux:card class="p-4">
                <div>
                    <flux:text class="text-xs uppercase tracking-wide text-zinc-400">{{ __('Status') }}</flux:text>
                    <flux:heading level="4" class="mt-1">
                        <flux:badge :color="$dbDump['status'] === 'verified' ? 'emerald' : 'red'">
                            {{ ucfirst($dbDump['status']) }}
                        </flux:badge>
                    </flux:heading>
                </div>
            </flux:card>
        @else
            <flux:card class="p-6 text-center" data-test="not-measured">
                <flux:icon.information-circle variant="mini" class="mx-auto text-zinc-400 mb-2" />
                <flux:heading level="3" class="mb-1">{{ __('Not measured') }}</flux:heading>
                <flux:text class="text-zinc-500">{{ __('No database dump integrity data was available when this report was generated.') }}</flux:text>
            </flux:card>
        @endif
    </div>

    {{-- Coverage Section --}}
    <div class="mt-6">
        <flux:heading level="2" class="mb-3">{{ __('Coverage') }}</flux:heading>
        @if (isset($this->payload['coverage']))
            @php $coverage = $this->payload['coverage']; @endphp
            <flux:card class="p-4">
                <div class="grid gap-4 sm:grid-cols-3">
                    <div>
                        <flux:text class="text-xs uppercase tracking-wide text-zinc-400">{{ __('Persistent') }}</flux:text>
                        <flux:heading level="4" class="mt-1">{{ $coverage['persistent'] ?? 0 }}</flux:heading>
                    </div>
                    <div>
                        <flux:text class="text-xs uppercase tracking-wide text-zinc-400">{{ __('Derived') }}</flux:text>
                        <flux:heading level="4" class="mt-1">{{ $coverage['derived'] ?? 0 }}</flux:heading>
                    </div>
                    <div>
                        <flux:text class="text-xs uppercase tracking-wide text-zinc-400">{{ __('Unresolved') }}</flux:text>
                        <flux:heading level="4" class="mt-1">{{ $coverage['unresolved'] ?? 0 }}</flux:heading>
                    </div>
                </div>
            </flux:card>
        @else
            <flux:card class="p-6 text-center" data-test="not-measured">
                <flux:icon.information-circle variant="mini" class="mx-auto text-zinc-400 mb-2" />
                <flux:heading level="3" class="mb-1">{{ __('Not measured') }}</flux:heading>
                <flux:text class="text-zinc-500">{{ __('No coverage data was available when this report was generated.') }}</flux:text>
            </flux:card>
        @endif
    </div>

    {{-- Derived Exclusion Section --}}
    <div class="mt-6">
        <flux:heading level="2" class="mb-3">{{ __('Derived Data Exclusion') }}</flux:heading>
        @if (isset($this->payload['derived_exclusion']))
            @php $derivedExclusion = $this->payload['derived_exclusion']; @endphp
            <flux:card class="p-4">
                <div class="grid gap-4 sm:grid-cols-2">
                    <div>
                        <flux:text class="text-xs uppercase tracking-wide text-zinc-400">{{ __('Excluded Count') }}</flux:text>
                        <flux:heading level="4" class="mt-1">{{ $derivedExclusion['count'] ?? 0 }}</flux:heading>
                    </div>
                    <div>
                        <flux:text class="text-xs uppercase tracking-wide text-zinc-400">{{ __('Data Nature') }}</flux:text>
                        <flux:heading level="4" class="mt-1">{{ $derivedExclusion['nature'] ?? '—' }}</flux:heading>
                    </div>
                </div>
            </flux:card>
        @else
            <flux:card class="p-6 text-center" data-test="not-measured">
                <flux:icon.information-circle variant="mini" class="mx-auto text-zinc-400 mb-2" />
                <flux:heading level="3" class="mb-1">{{ __('Not measured') }}</flux:heading>
                <flux:text class="text-zinc-500">{{ __('No derived exclusion data was available when this report was generated.') }}</flux:text>
            </flux:card>
        @endif
    </div>

    {{-- Latest Restore Test Section --}}
    <div class="mt-6">
        <flux:heading level="2" class="mb-3">{{ __('Latest Restore Test') }}</flux:heading>
        @if (isset($this->payload['latest_restore_test']))
            @php $restoreTest = $this->payload['latest_restore_test']; @endphp
            <flux:card class="p-4">
                <div class="grid gap-4 sm:grid-cols-3">
                    <div>
                        <flux:text class="text-xs uppercase tracking-wide text-zinc-400">{{ __('Status') }}</flux:text>
                        <flux:heading level="4" class="mt-1">
                            <flux:badge :color="$restoreTest['status'] === 'passed' ? 'emerald' : 'red'">
                                {{ ucfirst($restoreTest['status']) }}
                            </flux:badge>
                        </flux:heading>
                    </div>
                    <div>
                        <flux:text class="text-xs uppercase tracking-wide text-zinc-400">{{ __('Completed') }}</flux:text>
                        <flux:heading level="4" class="mt-1">{{ $restoreTest['finished_at'] ? \Carbon\Carbon::parse($restoreTest['finished_at'])->diffForHumans() : '—' }}</flux:heading>
                    </div>
                    <div>
                        <flux:text class="text-xs uppercase tracking-wide text-zinc-400">{{ __('RTO') }}</flux:text>
                        @if (isset($restoreTest['rto_seconds']))
                            @php
                                $minutes = (int) floor($restoreTest['rto_seconds'] / 60);
                                $seconds = $restoreTest['rto_seconds'] % 60;
                                $rtoFormatted = $minutes . 'm' . str_pad($seconds, 2, '0', STR_PAD_LEFT) . 's';
                            @endphp
                            <flux:heading level="4" class="mt-1">{{ $rtoFormatted }}</flux:heading>
                        @else
                            <flux:heading level="4" class="mt-1 text-zinc-400">—</flux:heading>
                        @endif
                    </div>
                </div>
            </flux:card>
        @else
            <flux:card class="p-6 text-center" data-test="not-measured">
                <flux:icon.information-circle variant="mini" class="mx-auto text-zinc-400 mb-2" />
                <flux:heading level="3" class="mb-1">{{ __('Not measured') }}</flux:heading>
                <flux:text class="text-zinc-500">{{ __('No restore test data was available when this report was generated.') }}</flux:text>
            </flux:card>
        @endif
    </div>

    {{-- Limitations Section --}}
    <div class="mt-6">
        <flux:heading level="2" class="mb-3">{{ __('Limitations') }}</flux:heading>
        @if (isset($this->payload['limitations']) && is_array($this->payload['limitations']) && count($this->payload['limitations']) > 0)
            <flux:card class="p-4">
                <ul class="space-y-2">
                    @foreach ($this->payload['limitations'] as $limitation)
                        <li class="flex items-center gap-2 text-sm text-zinc-700 dark:text-zinc-300">
                            <flux:icon.exclamation-triangle variant="mini" class="text-amber-500" />
                            <span>{{ __($limitation) }}</span>
                        </li>
                    @endforeach
                </ul>
            </flux:card>
        @else
            <flux:card class="p-6 text-center" data-test="not-measured">
                <flux:icon.information-circle variant="mini" class="mx-auto text-zinc-400 mb-2" />
                <flux:heading level="3" class="mb-1">{{ __('Not measured') }}</flux:heading>
                <flux:text class="text-zinc-500">{{ __('No limitations were recorded when this report was generated.') }}</flux:text>
            </flux:card>
        @endif
    </div>

    {{-- Storage Section --}}
    <div class="mt-6">
        <flux:heading level="2" class="mb-3">{{ __('Storage') }}</flux:heading>
        @if (isset($this->payload['storage']) && is_array($this->payload['storage']) && count($this->payload['storage']) > 0)
            @php $storage = $this->payload['storage']; @endphp
            <flux:card class="p-4">
                <div class="grid gap-4 sm:grid-cols-2">
                    @if (isset($storage['backup_bytes']))
                        <div>
                            <flux:text class="text-xs uppercase tracking-wide text-zinc-400">{{ __('Backup Size') }}</flux:text>
                            <flux:heading level="4" class="mt-1">{{ \App\Support\ByteSize::from($storage['backup_bytes'])->toHuman() }}</flux:heading>
                        </div>
                    @endif
                    @if (isset($storage['transfer_bytes']))
                        <div>
                            <flux:text class="text-xs uppercase tracking-wide text-zinc-400">{{ __('Transfer Size') }}</flux:text>
                            <flux:heading level="4" class="mt-1">{{ \App\Support\ByteSize::from($storage['transfer_bytes'])->toHuman() }}</flux:heading>
                        </div>
                    @endif
                </div>
            </flux:card>
        @else
            <flux:card class="p-6 text-center" data-test="not-measured">
                <flux:icon.information-circle variant="mini" class="mx-auto text-zinc-400 mb-2" />
                <flux:heading level="3" class="mb-1">{{ __('Not measured') }}</flux:heading>
                <flux:text class="text-zinc-500">{{ __('No storage data was available when this report was generated.') }}</flux:text>
            </flux:card>
        @endif
    </div>

    {{-- Delete Confirmation Modal --}}
    <flux:modal name="confirm-report-delete" class="max-w-lg" wire:model="showDeleteModal" @close="closeDeleteModal">
        <form wire:submit="deleteReport" class="space-y-6">
            <div>
                <flux:heading size="lg">{{ __('Delete this report?') }}</flux:heading>

                <flux:subheading>
                    {{ __('This permanently deletes the report. This cannot be undone, but you can generate a new report at any time.') }}
                </flux:subheading>
            </div>

            <div class="flex justify-end space-x-2 rtl:space-x-reverse">
                <flux:modal.close>
                    <flux:button variant="filled">{{ __('Cancel') }}</flux:button>
                </flux:modal.close>

                <flux:button variant="danger" type="submit" data-test="confirm-delete-report">
                    {{ __('Delete report') }}
                </flux:button>
            </div>
        </form>
    </flux:modal>
</section>