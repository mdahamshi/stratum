<?php

use App\Enums\AuditAction;
use App\Enums\AuditResult;
use App\Models\Report;
use App\Models\Server;
use App\Services\AuditLogger;
use App\Services\Reports\ReportExporter;
use App\Support\ByteSize;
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
        if ($report->server_id !== $server->id) {
            abort(404);
        }

        if (!auth()->user()?->can('view', $report)) {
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

        $audit->record(AuditAction::REPORT_DELETED, AuditResult::SUCCESS, Report::class, $reportId, "Report from {$reportCreatedAt->diffForHumans()}", ['server_id' => $serverId]);

        Flux::toast(variant: 'success', text: __('Report deleted.'));

        $this->redirectRoute('servers.verification', [$this->server], navigate: true);
    }

    public function downloadHtml(ReportExporter $exporter, AuditLogger $audit)
    {
        $this->authorize('view', $this->report);

        $reportId = $this->report->id;
        $serverId = $this->server->id;
        $serverName = $this->server->name;

        $audit->record(AuditAction::REPORT_EXPORTED, AuditResult::SUCCESS, Report::class, $reportId, "HTML export of {$serverName}", ['format' => 'html', 'server_id' => $serverId]);

        $filename = 'stratum-' . Str::slug($serverName) . '-' . $this->report->created_at->format('Y-m-d.Hi') . '.html';

        return response()->streamDownload(fn() => print $exporter->html($this->report), $filename, ['Content-Type' => 'text/html; charset=UTF-8']);
    }

    public function downloadJson(ReportExporter $exporter, AuditLogger $audit)
    {
        $this->authorize('view', $this->report);

        $reportId = $this->report->id;
        $serverId = $this->server->id;
        $serverName = $this->server->name;

        $audit->record(AuditAction::REPORT_EXPORTED, AuditResult::SUCCESS, Report::class, $reportId, "JSON export of {$serverName}", ['format' => 'json', 'server_id' => $serverId]);

        $filename = 'stratum-' . Str::slug($serverName) . '-' . $this->report->created_at->format('Y-m-d.Hi') . '.json';

        return response()->streamDownload(fn() => print $exporter->json($this->report), $filename, ['Content-Type' => 'application/json; charset=UTF-8']);
    }

    public function copyMarkdown(ReportExporter $exporter, AuditLogger $audit)
    {
        $this->authorize('view', $this->report);

        $reportId = $this->report->id;
        $serverId = $this->server->id;
        $serverName = $this->server->name;

        $audit->record(AuditAction::REPORT_EXPORTED, AuditResult::SUCCESS, Report::class, $reportId, "Markdown export of {$serverName}", ['format' => 'markdown', 'server_id' => $serverId]);

        $markdown = $exporter->markdown($this->report);

        return $this->js('navigator.clipboard.writeText(' . Js::from($markdown) . ").then(() => { window.dispatchEvent(new CustomEvent('report-markdown-copied')); });");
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

    #[Computed]
    public function attributionUrl(): string
    {
        return config('stratum.attribution_url', '');
    }

    #[Computed]
    public function recoveryStatus(): array
    {
        $hasRestoreTest = isset($this->payload['latest_restore_test']);
        $restoreTestPassed = $hasRestoreTest && ($this->payload['latest_restore_test']['status'] ?? '') === 'passed';
        $restoreTestFailed = $hasRestoreTest && ($this->payload['latest_restore_test']['status'] ?? '') === 'failed';
        $hasBackup = isset($this->payload['latest_backup']) && ($this->payload['latest_backup']['status'] ?? '') === 'completed';

        if ($restoreTestPassed) {
            $date = $this->payload['latest_restore_test']['finished_at'] ?? null;
            return ['state' => 'verified', 'label' => __('Restore verified'), 'date' => $date];
        }

        if ($restoreTestFailed) {
            $date = $this->payload['latest_restore_test']['finished_at'] ?? null;
            return ['state' => 'failed', 'label' => __('Verification failed'), 'date' => $date];
        }

        if ($hasBackup) {
            $date = $this->payload['latest_backup']['finished_at'] ?? null;
            return ['state' => 'not-verified', 'label' => __('Not yet verified'), 'date' => $date];
        }

        return ['state' => 'no-score', 'label' => __('No score yet'), 'date' => null];
    }

    #[Computed]
    public function formatDate(?string $isoDate): string
    {
        if (!$isoDate) {
            return '—';
        }
        return \Carbon\Carbon::parse($isoDate)->diffForHumans();
    }

    #[Computed]
    public function formatRto(?int $seconds): string
    {
        if (!$seconds) {
            return '—';
        }
        $minutes = (int) floor($seconds / 60);
        $secs = $seconds % 60;
        return $minutes . 'm' . str_pad($secs, 2, '0', STR_PAD_LEFT) . 's';
    }
};
?>

<section class="w-full">
    <flux:breadcrumbs class="mb-4 print:hidden">
        <flux:breadcrumbs.item :href="route('servers.index')" wire:navigate>{{ __('Servers') }}</flux:breadcrumbs.item>
        <flux:breadcrumbs.item :href="route('servers.show', $server)" wire:navigate>{{ $server->name }}
        </flux:breadcrumbs.item>
        <flux:breadcrumbs.item :href="route('servers.verification', $server)" wire:navigate>{{ __('Verification') }}
        </flux:breadcrumbs.item>
        <flux:breadcrumbs.item>{{ __('Report') }}</flux:breadcrumbs.item>
    </flux:breadcrumbs>

    <div class="flex flex-col gap-3 items-start sm:flex-row sm:items-center sm:justify-between mb-4 print:hidden">
        <div>
            <flux:heading level="1" class="mb-1">{{ $server->name }}</flux:heading>
            <flux:subheading>{{ __('Report generated :time', ['time' => $this->generatedAt]) }}</flux:subheading>
        </div>
        <div class="flex flex-wrap items-center gap-2">
            @if ($this->stratumVersion !== null)
                <flux:badge variant="outline" class="text-xs">{{ $this->stratumVersion }}</flux:badge>
            @endif
            <flux:button variant="outline" wire:click="downloadHtml" data-test="download-html" class="print:hidden">
                <span class="inline-flex items-center gap-1">
                    <flux:icon name="arrow-down-tray" variant="mini" />
                    {{ __('Download HTML') }}
                </span>
            </flux:button>
            <flux:button variant="outline" wire:click="downloadJson" data-test="download-json" class="print:hidden">
                <span class="inline-flex items-center gap-1">
                    <flux:icon name="arrow-down-tray" variant="mini" />
                    {{ __('Download JSON') }}
                </span>
            </flux:button>
            <flux:button variant="outline" wire:click="copyMarkdown" data-test="copy-markdown" x-on:report-markdown-copied.window="copied = true; setTimeout(() => copied = false, 2000)" x-data="{ copied: false }" class="print:hidden">
                <span class="inline-flex items-center gap-1">
                    <flux:icon name="clipboard-document" variant="mini" />
                    <span x-show="!copied">{{ __('Copy Markdown') }}</span>
                    <span x-show="copied" class="text-recovery-teal">{{ __('Copied') }}</span>
                </span>
            </flux:button>
            <flux:modal.trigger name="confirm-report-delete" class="print:hidden">
                <flux:button variant="danger" data-test="delete-report-trigger">
                    <span class="inline-flex items-center gap-1">
                        <flux:icon.trash variant="mini" />
                        {{ __('Delete report') }}
                    </span>
                </flux:button>
            </flux:modal.trigger>
        </div>
    </div>

    <article class="report-paper bg-white dark:bg-white rounded-xl border border-zinc-200 dark:border-zinc-200 shadow-sm p-6 md:p-8 print:shadow-none print:border-0 print:rounded-none print:p-0">
        {{-- Header --}}
        <header class="mb-8 pb-6 border-b border-zinc-200 dark:border-zinc-200 print:border-b print:border-zinc-300">
            <p class="text-lg font-semibold text-zinc-900 dark:text-zinc-900 tracking-tight">Storvanta</p>
            <h1 class="mt-2 text-2xl md:text-3xl font-bold text-zinc-900 dark:text-zinc-900">
                {{ __('Backup & Recovery Report') }}</h1>
            <p class="mt-2 text-zinc-600 dark:text-zinc-600">
                {{ __('Report for :server', ['server' => $this->server->name]) }} ·
                {{ __('Generated :time', ['time' => $this->generatedAt]) }}
            </p>
            @if ($this->stratumVersion !== null)
                <div class="mt-3">
                    <span class="inline-flex items-center gap-1 px-2 py-1 text-xs font-medium text-report-blue-700 dark:text-report-blue-700 bg-report-blue-100 dark:bg-report-blue-100 rounded-full">
                        {{ __('Storvanta') }} {{ $this->stratumVersion }}
                    </span>
                </div>
            @endif
        </header>

        {{-- Focal Recovery Status --}}
        <section class="mb-8" aria-labelledby="recovery-status-heading">
            <h2 id="recovery-status-heading" class="sr-only">{{ __('Recovery Status') }}</h2>
            <div class="report-score-panel rounded-xl border border-zinc-200 dark:border-zinc-200 p-6 md:p-8 print:break-inside-avoid">
                @php
                    $status = $this->recoveryStatus();
                    $scoreTotal = $this->hasScore ? $this->payload['score']['total'] ?? null : null;
                    $evidenceDate = $status['date'] ? $this->formatDate($status['date']) : null;
                @endphp
                <div class="flex flex-col md:flex-row md:items-end md:justify-between gap-6">
                    <div class="flex-1 text-center md:text-left">
                        @if ($this->hasScore)
                            <div class="text-5xl md:text-7xl font-bold tabular-nums text-zinc-900 dark:text-zinc-900 leading-none">
                                {{ $scoreTotal }}<span class="text-2xl md:text-3xl font-normal text-zinc-400 dark:text-zinc-400">/100</span>
                            </div>
                        @else
                            <div class="text-5xl md:text-7xl font-bold tabular-nums text-zinc-400 dark:text-zinc-400 leading-none">
                                —<span class="text-2xl md:text-3xl font-normal">/100</span>
                            </div>
                        @endif
                        <p class="mt-2 text-lg font-medium text-zinc-700 dark:text-zinc-700">{{ $status['label'] }}</p>
                    </div>
                    <div class="flex-1 md:w-1/2">
                        <div class="h-2 bg-zinc-200 dark:bg-zinc-200 rounded-full overflow-hidden">
                            @if ($this->hasScore)
                                <div class="h-full bg-report-blue-600 dark:bg-report-blue-600 rounded-full transition-all duration-500" style="width: {{ $scoreTotal }}%"></div>
                            @endif
                        </div>
                        @if ($evidenceDate)
                            <p class="mt-2 text-sm text-zinc-500 dark:text-zinc-500">
                                {{ __('Evidence from :date', ['date' => $evidenceDate]) }}
                            </p>
                        @endif
                    </div>
                </div>

                @if ($this->hasScore && ($this->payload['score']['staleness_capped'] ?? false))
                    <div class="mt-4 rounded-lg bg-amber-50 p-3 text-sm text-amber-800 dark:bg-amber-50 dark:text-amber-800 print:bg-amber-50 print:text-amber-800">
                        {{ __('Capped at 50 — restore not verified within 2× the scheduled test interval') }}
                    </div>
                @endif

                @if ($this->hasScore && ($this->payload['score']['unknown_data_penalty'] ?? 0) > 0)
                    <div class="mt-3 rounded-lg bg-zinc-50 p-3 text-sm text-zinc-600 dark:bg-zinc-50 dark:text-zinc-600 print:bg-zinc-50 print:text-zinc-600">
                        {{ '−' . $this->payload['score']['unknown_data_penalty'] }} {{ __('Unknown data penalty') }}
                    </div>
                @endif
            </div>
        </section>

        {{-- Evidence Summary --}}
        <section class="mb-8 print:break-inside-avoid" aria-labelledby="evidence-summary-heading">
            <h2 id="evidence-summary-heading" class="text-lg font-semibold text-zinc-900 dark:text-zinc-900 mb-4">
                {{ __('Evidence Summary') }}</h2>
            <dl class="space-y-4 text-sm">
                {{-- Restore Test --}}
                @if (isset($this->payload['latest_restore_test']))
                    @php $rt = $this->payload['latest_restore_test']; @endphp
                    <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-2 p-4 rounded-lg bg-zinc-50 dark:bg-zinc-50 print:bg-zinc-50">
                        <dt class="font-medium text-zinc-900 dark:text-zinc-900">{{ __('Restore test') }}</dt>
                        <dd class="flex items-center gap-3 text-zinc-700 dark:text-zinc-700">
                            @if ($rt['status'] === 'passed')
                                <span class="inline-flex items-center gap-1 text-recovery-teal font-medium">
                                    <flux:icon.check-circle variant="mini" />
                                    {{ __('Passed') }}
                                </span>
                            @else
                                <span class="inline-flex items-center gap-1 text-red-600 dark:text-red-600 font-medium">
                                    <flux:icon.x-circle variant="mini" />
                                    {{ __('Failed') }}
                                </span>
                            @endif
                            <span class="text-zinc-500 dark:text-zinc-500">{{ __('Completed :date', ['date' => $this->formatDate($rt['finished_at'] ?? null)]) }}</span>
                            @if (isset($rt['rto_seconds']))
                                <span class="inline-flex items-center gap-1 px-2 py-0.5 text-xs font-mono text-zinc-700 dark:text-zinc-700 bg-zinc-200 dark:bg-zinc-200 rounded">{{ __('RTO :rto', ['rto' => $this->formatRto($rt['rto_seconds'])]) }}</span>
                            @endif
                        </dd>
                    </div>
                @else
                    <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-2 p-4 rounded-lg bg-zinc-50 dark:bg-zinc-50 print:bg-zinc-50">
                        <dt class="font-medium text-zinc-900 dark:text-zinc-900">{{ __('Restore test') }}</dt>
                        <dd class="text-zinc-500 dark:text-zinc-500">{{ __('Not measured') }}</dd>
                    </div>
                @endif

                {{-- Latest Backup --}}
                @if (isset($this->payload['latest_backup']))
                    @php $backup = $this->payload['latest_backup']; @endphp
                    <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-2 p-4 rounded-lg bg-zinc-50 dark:bg-zinc-50 print:bg-zinc-50">
                        <dt class="font-medium text-zinc-900 dark:text-zinc-900">{{ __('Latest backup') }}</dt>
                        <dd class="flex items-center gap-3 text-zinc-700 dark:text-zinc-700">
                            @if ($backup['status'] === 'completed')
                                <span class="inline-flex items-center gap-1 text-recovery-teal font-medium">
                                    <flux:icon.check-circle variant="mini" />
                                    {{ __('Completed') }}
                                </span>
                            @else
                                <span class="inline-flex items-center gap-1 text-red-600 dark:text-red-600 font-medium">
                                    <flux:icon.x-circle variant="mini" />
                                    {{ ucfirst($backup['status']) }}
                                </span>
                            @endif
                            <span class="text-zinc-500 dark:text-zinc-500">{{ __('Completed :date', ['date' => $this->formatDate($backup['finished_at'] ?? null)]) }}</span>
                        </dd>
                    </div>
                @else
                    <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-2 p-4 rounded-lg bg-zinc-50 dark:bg-zinc-50 print:bg-zinc-50">
                        <dt class="font-medium text-zinc-900 dark:text-zinc-900">{{ __('Latest backup') }}</dt>
                        <dd class="text-zinc-500 dark:text-zinc-500">{{ __('Not measured') }}</dd>
                    </div>
                @endif

                {{-- DB Dump Integrity --}}
                @if (isset($this->payload['db_dump']))
                    @php $dbDump = $this->payload['db_dump']; @endphp
                    <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-2 p-4 rounded-lg bg-zinc-50 dark:bg-zinc-50 print:bg-zinc-50">
                        <dt class="font-medium text-zinc-900 dark:text-zinc-900">{{ __('Database dump integrity') }}
                        </dt>
                        <dd class="flex items-center gap-3 text-zinc-700 dark:text-zinc-700">
                            @if ($dbDump['status'] === 'verified')
                                <span class="inline-flex items-center gap-1 text-recovery-teal font-medium">
                                    <flux:icon.check-circle variant="mini" />
                                    {{ __('Verified') }}
                                </span>
                            @else
                                <span class="inline-flex items-center gap-1 text-red-600 dark:text-red-600 font-medium">
                                    <flux:icon.x-circle variant="mini" />
                                    {{ ucfirst($dbDump['status']) }}
                                </span>
                            @endif
                        </dd>
                    </div>
                @else
                    <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-2 p-4 rounded-lg bg-zinc-50 dark:bg-zinc-50 print:bg-zinc-50">
                        <dt class="font-medium text-zinc-900 dark:text-zinc-900">{{ __('Database dump integrity') }}
                        </dt>
                        <dd class="text-zinc-500 dark:text-zinc-500">{{ __('Not measured') }}</dd>
                    </div>
                @endif
            </dl>
        </section>

        {{-- What Is Protected --}}
        @if (isset($this->payload['coverage']))
            <section class="mb-8" aria-labelledby="coverage-heading">
                <h2 id="coverage-heading" class="text-lg font-semibold text-zinc-900 dark:text-zinc-900 mb-4">
                    {{ __('What is protected') }}</h2>
                <dl class="space-y-3 text-sm">
                    @php
                        $coverage = $this->payload['coverage'];
                        $persistent = $coverage['persistent'] ?? 0;
                        $derived = $coverage['derived'] ?? 0;
                        $unresolved = $coverage['unresolved'] ?? 0;
                    @endphp
                    <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-2 p-4 rounded-lg bg-emerald-50 dark:bg-emerald-50 print:bg-emerald-50">
                        <dt class="font-medium text-zinc-900 dark:text-zinc-900">{{ __('Persistent') }} <span class="font-mono tabular-nums text-report-blue-600 dark:text-report-blue-600">({{ $persistent }})</span>
                        </dt>
                        <dd class="text-zinc-700 dark:text-zinc-700">{{ __('Protected data — included in backup') }}
                        </dd>
                    </div>
                    <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-2 p-4 rounded-lg bg-amber-50 dark:bg-amber-50 print:bg-amber-50">
                        <dt class="font-medium text-zinc-900 dark:text-zinc-900">{{ __('Derived') }} <span class="font-mono tabular-nums text-report-blue-600 dark:text-report-blue-600">({{ $derived }})</span>
                        </dt>
                        <dd class="text-zinc-700 dark:text-zinc-700">
                            {{ __('Excluded from backup by classification rule (regenerable data — not data loss)') }}
                        </dd>
                    </div>
                    <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-2 p-4 rounded-lg bg-zinc-100 dark:bg-zinc-100 print:bg-zinc-100">
                        <dt class="font-medium text-zinc-900 dark:text-zinc-900">{{ __('Unresolved') }} <span class="font-mono tabular-nums text-report-blue-600 dark:text-report-blue-600">({{ $unresolved }})</span>
                        </dt>
                        <dd class="text-zinc-700 dark:text-zinc-700">
                            {{ __('Needs review — classification could not determine data nature') }}</dd>
                    </div>
                </dl>
            </section>
        @endif

        {{-- Verification Evidence --}}
        <section class="mb-8" aria-labelledby="verification-evidence-heading">
            <h2 id="verification-evidence-heading" class="text-lg font-semibold text-zinc-900 dark:text-zinc-900 mb-4">{{ __('Verification evidence') }}
            </h2>
            <div class="prose prose-zinc max-w-none text-sm">
                @if (isset($this->payload['latest_restore_test']) && ($this->payload['latest_restore_test']['status'] ?? '') === 'passed')
                    <p>{{ __('A passed restore test confirms that the backup can be restored and the database dump is loadable. The test completed in ') }}{{ $this->formatRto($this->payload['latest_restore_test']['rto_seconds'] ?? 0) }}{{ __('.') }}
                    </p>
                @elseif (isset($this->payload['latest_restore_test']) && ($this->payload['latest_restore_test']['status'] ?? '') === 'failed')
                    <p class="text-red-600 dark:text-red-600">
                        {{ __('The latest restore test failed. The backup was not verified as restorable.') }}</p>
                @elseif (isset($this->payload['latest_backup']) && ($this->payload['latest_backup']['status'] ?? '') === 'completed')
                    <p>{{ __('A backup completed successfully, but no restore test has passed yet. A completed backup is not proof of a successful restore.') }}
                    </p>
                @else
                    <p>{{ __('No backup or restore test data available to establish verification evidence.') }}</p>
                @endif

                @if (isset($this->payload['db_dump']))
                    <p class="mt-3">
                        {{ __('Database dump integrity is checked separately during backup. Status: ') }}
                        <strong class="{{ ($this->payload['db_dump']['status'] ?? '') === 'verified' ? 'text-recovery-teal' : 'text-red-600 dark:text-red-600' }}">
                            {{ ucfirst($this->payload['db_dump']['status'] ?? 'unknown') }}
                        </strong>
                        {{ __('. This is distinct from the restore test.') }}
                    </p>
                @endif
            </div>
        </section>

        {{-- Storage (savings funnel or legacy) --}}
        @if (isset($this->payload['storage']) && is_array($this->payload['storage']))
            <section class="mb-8" aria-labelledby="storage-heading">
                <h2 id="storage-heading" class="text-lg font-semibold text-zinc-900 dark:text-zinc-900 mb-4">
                    {{ __('Storage') }}</h2>
                @php
                    $storage = $this->payload['storage'];
                    $savings = $storage['savings'] ?? null;
                    $hasSavings = is_array($savings);
                    $backupBytes = $storage['backup_bytes'] ?? null;
                    $transferBytes = $storage['transfer_bytes'] ?? null;
                @endphp

                @if ($hasSavings)
                    @php
                        $baselineBytes = $savings['baseline_bytes'] ?? null;
                        $scannedBytes = $savings['scanned_bytes'] ?? null;
                        $excludedBytes = $savings['excluded_bytes'] ?? null;
                        $storedBytes = $savings['stored_bytes'] ?? null;
                        $reductionPct = $savings['reduction_pct'] ?? null;
                        $coveragePct = $savings['coverage_pct'] ?? null;
                        $funnelIsEmpty = $baselineBytes === null && $scannedBytes === null && $excludedBytes === null && $storedBytes === null;
                    @endphp

                    {{-- Headline --}}
                    @if (!$funnelIsEmpty)
                        <p class="mb-2 text-sm font-semibold text-zinc-900 dark:text-zinc-900">
                            {{ __('Full-disk backup would be :baseline; Storvanta stored :stored', [
                                'baseline' => ByteSize::from($baselineBytes)->toNullableHuman(),
                                'stored' => ByteSize::from($storedBytes)->toNullableHuman(),
                            ]) }}
                            @if ($reductionPct !== null)
                                <span class="font-mono tabular-nums text-zinc-700 dark:text-zinc-700">
                                    — {{ $reductionPct }}% {{ __('smaller') }}
                                </span>
                            @endif
                        </p>
                    @endif
                @endif

                <dl class="space-y-3 text-sm">
                    @if ($hasSavings)
                        {{-- Funnel rows --}}
                        @if ($funnelIsEmpty)
                            <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-2 p-4 rounded-lg bg-zinc-50 dark:bg-zinc-50 print:bg-zinc-50">
                                <dt class="font-medium text-zinc-900 dark:text-zinc-900">{{ __('Savings funnel') }}</dt>
                                <dd class="text-zinc-500 dark:text-zinc-500">{{ __('Not measured') }}</dd>
                            </div>
                        @else
                            @php
                                $funnelRows = [
                                    __('Full-disk baseline (df)') => $baselineBytes,
                                    __('Scanned (data paths)') => $scannedBytes,
                                    __('Excluded by classification (estimate)') => $excludedBytes,
                                    __('Stored (snapshot)') => $storedBytes,
                                ];
                            @endphp
                            @foreach ($funnelRows as $label => $bytes)
                                <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-2 p-4 rounded-lg bg-zinc-50 dark:bg-zinc-50 print:bg-zinc-50">
                                    <dt class="font-medium text-zinc-900 dark:text-zinc-900">
                                        {{ $label }}
                                        @if ($label === __('Scanned (data paths)') && $coveragePct !== null)
                                            <span class="block text-xs text-zinc-500 dark:text-zinc-500">
                                                {{ __('We only scan :pct% of the disk', ['pct' => $coveragePct]) }}
                                            </span>
                                        @endif
                                    </dt>
                                    <dd class="font-mono tabular-nums text-zinc-700 dark:text-zinc-700">
                                        {{ $bytes !== null ? ByteSize::from($bytes)->toNullableHuman() : '—' }}
                                    </dd>
                                </div>
                            @endforeach
                        @endif
                    @else
                        {{-- Legacy fallback: backup_bytes / transfer_bytes (pre-task-254 reports) --}}
                        <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-2 p-4 rounded-lg bg-zinc-50 dark:bg-zinc-50 print:bg-zinc-50">
                            <dt class="font-medium text-zinc-900 dark:text-zinc-900">{{ __('Added by latest backup') }}</dt>
                            <dd class="font-mono tabular-nums text-zinc-700 dark:text-zinc-700">{{ $backupBytes !== null ? ByteSize::from($backupBytes)->toNullableHuman() : __('Not measured') }}</dd>
                        </div>
                        <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-2 p-4 rounded-lg bg-zinc-50 dark:bg-zinc-50 print:bg-zinc-50">
                            <dt class="font-medium text-zinc-900 dark:text-zinc-900">{{ __('Transferred') }}</dt>
                            <dd class="font-mono tabular-nums text-zinc-700 dark:text-zinc-700">{{ $transferBytes !== null ? ByteSize::from($transferBytes)->toNullableHuman() : __('Not measured') }}</dd>
                        </div>
                    @endif
                </dl>
            </section>
        @endif

        {{-- Limitations --}}
        @php
            $hasLimitations = isset($this->payload['limitations']) && is_array($this->payload['limitations']) && count($this->payload['limitations']) > 0;
            $hasDivergence = isset($this->payload['latest_backup']) && isset($this->payload['coverage']) && ($this->payload['coverage']['derived'] ?? 0) > 0;
            $divergenceMessage = null;
            if ($hasDivergence) {
                $derivedCount = $this->payload['coverage']['derived'];
                if (isset($this->payload['derived_exclusion'])) {
                    $excludedCount = $this->payload['derived_exclusion']['count'] ?? 0;
                    if ($excludedCount < $derivedCount) {
                        $stillPresent = $derivedCount - $excludedCount;
                        $divergenceMessage = "{$stillPresent} of {$derivedCount} derived-classified paths were still present in the latest backup snapshot — needs review";
                    }
                } else {
                    $divergenceMessage = 'Derived exclusion could not be confirmed against the latest snapshot — needs review';
                }
            }
            $showLimitations = $hasLimitations || $divergenceMessage !== null;
        @endphp
        @if ($showLimitations)
            <section class="mb-8" aria-labelledby="limitations-heading">
                <h2 id="limitations-heading" class="text-lg font-semibold text-zinc-900 dark:text-zinc-900 mb-4">
                    {{ __('Limitations') }}</h2>
                <ul class="space-y-2 text-sm text-zinc-700 dark:text-zinc-700">
                    @if ($hasLimitations)
                        @foreach ($this->payload['limitations'] as $limitation)
                            <li class="flex items-start gap-2">
                                <flux:icon.information-circle variant="mini" class="mt-0.5 text-zinc-400 dark:text-zinc-400 shrink-0" />
                                <span>{{ __($limitation) }}</span>
                            </li>
                        @endforeach
                    @endif
                    @if ($divergenceMessage !== null)
                        <li class="flex items-start gap-2">
                            <flux:icon.information-circle variant="mini" class="mt-0.5 text-zinc-400 dark:text-zinc-400 shrink-0" />
                            <span>{{ $divergenceMessage }}</span>
                        </li>
                    @endif
                </ul>
            </section>
        @endif

        {{-- Footer --}}
        <footer class="pt-6 border-t border-zinc-200 dark:border-zinc-200 print:border-t print:border-zinc-300">
            <p class="text-sm text-zinc-500 dark:text-zinc-500">
                {{ __('Generated by Storvanta on :date', ['date' => $this->report->created_at->toDateString()]) }}
                @if ($this->stratumVersion !== null)
                    {{ __(' (v:version)', ['version' => $this->stratumVersion]) }}
                @endif
            </p>
            @if ($this->attributionUrl !== '')
                <p class="mt-2 text-sm text-zinc-500 dark:text-zinc-500">
                    <a href="{{ $this->attributionUrl }}" target="_blank" rel="noopener" class="text-report-blue-600 dark:text-report-blue-600 hover:underline">{{ $this->attributionUrl }}</a>
                </p>
            @endif
        </footer>
    </article>

    {{-- Delete Confirmation Modal --}}
    <flux:modal name="confirm-report-delete" class="max-w-lg print:hidden" wire:model="showDeleteModal" @close="closeDeleteModal">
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
