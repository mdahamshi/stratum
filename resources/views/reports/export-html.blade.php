<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>{{ $serverName }} — Backup & Recovery Report</title>
    <style>
        :root {
            --report-blue: #1e40af;
            --report-blue-100: #dbeafe;
            --report-blue-600: #2563eb;
            --report-blue-700: #1d4ed8;
        }

        * {
            box-sizing: border-box;
            margin: 0;
            padding: 0;
        }

        body {
            font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, "Helvetica Neue", Arial, sans-serif;
            line-height: 1.6;
            color: #18181b;
            background: #fafafa;
            padding: 2rem 1rem;
        }

        .container {
            max-width: 800px;
            margin: 0 auto;
        }

        .report-paper {
            background: #fff;
            border: 1px solid #e4e4e7;
            border-radius: 0.75rem;
            padding: 1.5rem;
            box-shadow: 0 1px 2px 0 rgb(0 0 0 / 0.05);
        }

        header {
            margin-bottom: 2rem;
            padding-bottom: 1.5rem;
            border-bottom: 1px solid #e4e4e7;
        }

        .wordmark {
            font-size: 1.125rem;
            font-weight: 600;
            color: #18181b;
            letter-spacing: -0.01em;
        }

        h1 {
            margin-top: 0.5rem;
            font-size: 1.875rem;
            font-weight: 700;
            color: #18181b;
            line-height: 1.2;
        }

        .meta {
            margin-top: 0.5rem;
            font-size: 0.875rem;
            color: #71717a;
        }

        .version-badge {
            margin-top: 0.75rem;
            display: inline-flex;
            align-items: center;
            gap: 0.25rem;
            padding: 0.25rem 0.75rem;
            font-size: 0.75rem;
            font-weight: 500;
            color: var(--report-blue-700);
            background: var(--report-blue-100);
            border-radius: 9999px;
        }

        section {
            margin-bottom: 2rem;
        }

        .section-title {
            font-size: 1.125rem;
            font-weight: 600;
            color: #18181b;
            margin-bottom: 1rem;
        }

        .score-panel {
            border: 1px solid #e4e4e7;
            border-radius: 0.75rem;
            padding: 1.5rem;
        }

        .score-grid {
            display: flex;
            flex-direction: column;
            gap: 1.5rem;
        }

        @media (min-width: 768px) {
            .score-grid {
                flex-direction: row;
                align-items: flex-end;
                justify-content: space-between;
            }
        }

        .score-main {
            flex: 1;
            text-align: center;
        }

        @media (min-width: 768px) {
            .score-main {
                text-align: left;
            }
        }

        .score-total {
            font-size: 3rem;
            font-weight: 700;
            font-variant-numeric: tabular-nums;
            color: #18181b;
            line-height: 1;
        }

        .score-total span {
            font-size: 1.5rem;
            font-weight: 400;
            color: #a1a1aa;
        }

        .score-label {
            margin-top: 0.5rem;
            font-size: 1.125rem;
            font-weight: 500;
            color: #3f3f46;
        }

        .evidence-bar {
            flex: 1;
            max-width: 50%;
        }

        .evidence-bar-track {
            height: 0.5rem;
            background: #e4e4e7;
            border-radius: 9999px;
            overflow: hidden;
        }

        .evidence-bar-fill {
            height: 100%;
            background: var(--report-blue-600);
            border-radius: 9999px;
            transition: width 0.5s ease;
        }

        .evidence-date {
            margin-top: 0.5rem;
            font-size: 0.875rem;
            color: #71717a;
        }

        .notice {
            padding: 0.75rem;
            border-radius: 0.5rem;
            font-size: 0.875rem;
            margin-top: 1rem;
        }

        .notice.amber {
            background: #fffbeb;
            color: #92400e;
        }

        .notice.zinc {
            background: #f4f4f5;
            color: #52525b;
        }

        .evidence-summary {
            display: grid;
            gap: 1rem;
        }

        .evidence-item {
            display: flex;
            flex-direction: column;
            gap: 0.5rem;
            padding: 1rem;
            background: #f4f4f5;
            border-radius: 0.75rem;
        }

        @media (min-width: 640px) {
            .evidence-item {
                flex-direction: row;
                align-items: center;
                justify-content: space-between;
            }
        }

        .evidence-label {
            font-weight: 500;
            color: #18181b;
        }

        .evidence-value {
            display: flex;
            align-items: center;
            gap: 0.75rem;
            color: #3f3f46;
        }

        .status-badge {
            display: inline-flex;
            align-items: center;
            gap: 0.25rem;
            font-weight: 500;
            font-size: 0.875rem;
        }

        .status-badge.pass {
            color: #059669;
        }

        .status-badge.fail {
            color: #dc2626;
        }

        .status-badge.pass svg,
        .status-badge.fail svg {
            width: 1rem;
            height: 1rem;
        }

        .evidence-date-small {
            font-size: 0.875rem;
            color: #71717a;
        }

        .rto-badge {
            display: inline-flex;
            align-items: center;
            gap: 0.25rem;
            padding: 0.125rem 0.5rem;
            font-size: 0.75rem;
            font-family: ui-monospace, SFMono-Regular, Menlo, Consolas, monospace;
            color: #3f3f46;
            background: #e4e4e7;
            border-radius: 0.25rem;
        }

        .evidence-missing {
            color: #71717a;
        }

        .coverage-grid {
            display: grid;
            gap: 1rem;
        }

        @media (min-width: 640px) {
            .coverage-grid {
                grid-template-columns: repeat(3, 1fr);
            }
        }

        .coverage-item {
            display: flex;
            flex-direction: column;
            gap: 0.5rem;
            padding: 1rem;
            border-radius: 0.75rem;
        }

        .coverage-item.persistent {
            background: #dcfce7;
        }

        .coverage-item.derived {
            background: #fffbeb;
        }

        .coverage-item.unresolved {
            background: #f4f4f5;
        }

        .coverage-label {
            display: flex;
            align-items: baseline;
            gap: 0.5rem;
            font-weight: 500;
            color: #18181b;
        }

        .coverage-count {
            font-family: ui-monospace, SFMono-Regular, Menlo, Consolas, monospace;
            font-variant-numeric: tabular-nums;
            color: var(--report-blue-600);
        }

        .coverage-desc {
            font-size: 0.875rem;
            color: #3f3f46;
        }

        .verification-evidence {
            font-size: 0.875rem;
            color: #3f3f46;
            line-height: 1.7;
        }

        .verification-evidence p {
            margin-bottom: 0.75rem;
        }

        .verification-evidence strong {
            font-weight: 600;
        }

        .verification-evidence .text-emerald {
            color: #059669;
        }

        .verification-evidence .text-red {
            color: #dc2626;
        }

        .storage-grid {
            display: grid;
            gap: 1rem;
        }

        @media (min-width: 640px) {
            .storage-grid {
                grid-template-columns: repeat(2, 1fr);
            }
        }

        .storage-item {
            padding: 1rem;
            background: #f4f4f5;
            border-radius: 0.75rem;
        }

        .storage-label {
            font-size: 0.75rem;
            text-transform: uppercase;
            letter-spacing: 0.05em;
            color: #a1a1aa;
            margin-bottom: 0.25rem;
        }

        .storage-subtitle {
            font-size: 0.75rem;
            font-weight: 400;
            color: #71717a;
            margin-top: 0.125rem;
        }

        .storage-value {
            font-family: ui-monospace, SFMono-Regular, Menlo, Consolas, monospace;
            font-size: 1.25rem;
            font-weight: 600;
            color: #18181b;
        }

        /* Savings card (paper mode) */
        .savings-card {
            background: #fff;
            border: 1px solid #e4e4e7;
            border-radius: 0.75rem;
            padding: 1.25rem 1.5rem;
        }

        .savings-card-header {
            display: flex;
            align-items: center;
            gap: 0.75rem;
        }

        .savings-card-icon-tile {
            width: 2rem;
            height: 2rem;
            flex-shrink: 0;
            display: flex;
            align-items: center;
            justify-content: center;
            border-radius: 0.5rem;
            background: #10796b1a;
            /* #10796b at 10% opacity */
        }

        .savings-card-icon-tile svg {
            width: 1.25rem;
            height: 1.25rem;
            color: #10796b;
        }

        .savings-card-title {
            font-size: 1.125rem;
            font-weight: 600;
            color: #18181b;
            line-height: 1.3;
        }

        .savings-card-subtitle {
            font-size: 0.875rem;
            color: #71717a;
            margin-top: 0.125rem;
        }

        .savings-card-reduction {
            margin-top: 1.5rem;
            display: flex;
            flex-wrap: wrap;
            align-items: flex-end;
            gap: 1rem 1.5rem;
        }

        .savings-card-pct {
            font-size: 3rem;
            font-weight: 700;
            font-variant-numeric: tabular-nums;
            line-height: 1;
            color: #10796b;
        }

        .savings-card-pct.zero {
            color: #a1a1aa;
        }

        .savings-card-reduction-text {
            display: flex;
            flex-direction: column;
            gap: 0.25rem;
        }

        .savings-card-reduction-heading {
            font-size: 1.125rem;
            font-weight: 600;
            color: #18181b;
        }

        .savings-card-reduction-subline {
            font-size: 0.875rem;
            color: #71717a;
        }

        .savings-card-not-available {
            margin-top: 1.5rem;
            font-size: 0.875rem;
            color: #71717a;
        }

        .savings-card-metrics {
            margin-top: 1.5rem;
        }

        .savings-card-metric-row {
            display: flex;
            align-items: baseline;
            justify-content: space-between;
            gap: 1rem;
        }

        .savings-card-metric-label {
            font-size: 0.75rem;
            text-transform: uppercase;
            letter-spacing: 0.05em;
            color: #71717a;
        }

        .savings-card-metric-value {
            font-family: ui-monospace, SFMono-Regular, Menlo, Consolas, monospace;
            font-size: 1rem;
            font-weight: 600;
            color: #18181b;
        }

        .savings-bar-track {
            height: 0.5rem;
            background: #e4e4e7;
            border-radius: 9999px;
            overflow: hidden;
            margin-top: 0.5rem;
        }

        .savings-bar {
            height: 100%;
            background: #10796b;
            border-radius: 9999px;
        }

        .savings-card-grid {
            margin-top: 1.5rem;
            padding-top: 1.25rem;
            border-top: 1px solid #e4e4e7;
            display: grid;
            grid-template-columns: 1fr 1fr;
            gap: 1rem;
        }

        .savings-card-grid-item {
            display: flex;
            flex-direction: column;
            gap: 0.25rem;
        }

        .savings-card-grid-label {
            font-size: 0.75rem;
            text-transform: uppercase;
            letter-spacing: 0.05em;
            color: #71717a;
        }

        .savings-card-grid-value {
            font-family: ui-monospace, SFMono-Regular, Menlo, Consolas, monospace;
            font-size: 0.875rem;
            font-weight: 600;
            color: #18181b;
        }

        .savings-card-grid-caption {
            font-size: 0.75rem;
            color: #71717a;
        }

        .savings-card-disclaimer {
            margin-top: 1.25rem;
            display: flex;
            align-items: flex-start;
            gap: 0.5rem;
            font-size: 0.75rem;
            color: #71717a;
        }

        .savings-card-disclaimer svg {
            width: 1rem;
            height: 1rem;
            flex-shrink: 0;
            margin-top: 0.0625rem;
            color: #71717a;
        }

        .savings-card-nothing {
            margin-top: 1.5rem;
            font-size: 0.875rem;
            color: #71717a;
        }

        .limitations-list {
            list-style: none;
        }

        .limitation-item {
            display: flex;
            align-items: flex-start;
            gap: 0.5rem;
            padding: 0.5rem 0;
            font-size: 0.875rem;
            color: #3f3f46;
        }

        .limitation-icon {
            color: #f59e0b;
            flex-shrink: 0;
            margin-top: 0.125rem;
            width: 1.25rem;
            height: 1.25rem;
        }

        footer {
            margin-top: 2rem;
            padding-top: 1.5rem;
            border-top: 1px solid #e4e4e7;
        }

        .footer-line {
            font-size: 0.875rem;
            color: #71717a;
        }

        .attribution-link {
            margin-top: 0.5rem;
            font-size: 0.875rem;
            color: #71717a;
        }

        .attribution-link a {
            color: var(--report-blue-600);
            text-decoration: none;
        }

        .attribution-link a:hover {
            text-decoration: underline;
        }

        /* Print styles */
        @page {
            margin: 1.5cm;
            size: auto;
        }

        @media print {
            body {
                background: #fff;
                padding: 0;
            }

            .report-paper {
                border: none;
                border-radius: 0;
                padding: 0;
                box-shadow: none;
            }

            header,
            section {
                break-inside: avoid;
            }

            .score-panel,
            .evidence-item,
            .coverage-item {
                break-inside: avoid;
            }

            .evidence-bar-fill {
                -webkit-print-color-adjust: exact;
                print-color-adjust: exact;
            }

            .status-badge.pass,
            .status-badge.fail {
                -webkit-print-color-adjust: exact;
                print-color-adjust: exact;
            }

            .coverage-item.persistent,
            .coverage-item.derived,
            .coverage-item.unresolved,
            .evidence-item,
            .storage-item,
            .notice {
                -webkit-print-color-adjust: exact;
                print-color-adjust: exact;
            }

            .footer-line,
            .attribution-link {
                color: #52525b !important;
            }

            .attribution-link a {
                color: var(--report-blue-700) !important;
                -webkit-print-color-adjust: exact;
                print-color-adjust: exact;
            }
        }
    </style>
</head>

<body>
    <div class="container">
        <article class="report-paper">
            {{-- Header --}}
            <header>
                <p class="wordmark">Storvanta</p>
                <h1>Backup & Recovery Report</h1>
                <p class="meta">
                    Report for {{ $serverName }} ·
                    Generated {{ \App\Support\LocalTime::format($createdAt) }} ({{ \App\Support\LocalTime::timezone() }})
                </p>
                @if ($stratumVersion !== null)
                    <div class="version-badge">
                        Storvanta {{ $stratumVersion }}
                    </div>
                @endif
            </header>

            {{-- Focal Recovery Status --}}
            <section aria-labelledby="recovery-status-heading">
                <h2 id="recovery-status-heading" class="sr-only">Recovery Status</h2>
                @php
                    $hasScore = isset($payload['score']);
                    $hasRestoreTest = isset($payload['latest_restore_test']);
                    $restoreTestPassed = $hasRestoreTest && ($payload['latest_restore_test']['status'] ?? '') === 'passed';
                    $restoreTestFailed = $hasRestoreTest && ($payload['latest_restore_test']['status'] ?? '') === 'failed';
                    $hasBackup = isset($payload['latest_backup']) && ($payload['latest_backup']['status'] ?? '') === 'completed';
                    $scoreTotal = $hasScore ? $payload['score']['total'] ?? null : null;
                    $evidenceDate = null;
                    $statusLabel = 'No score yet';
                    $statusState = 'no-score';

                    if ($restoreTestPassed) {
                        $statusState = 'verified';
                        $statusLabel = 'Restore verified';
                        $evidenceDate = $payload['latest_restore_test']['finished_at'] ?? null;
                    } elseif ($restoreTestFailed) {
                        $statusState = 'failed';
                        $statusLabel = 'Verification failed';
                        $evidenceDate = $payload['latest_restore_test']['finished_at'] ?? null;
                    } elseif ($hasBackup) {
                        $statusState = 'not-verified';
                        $statusLabel = 'Not yet verified';
                        $evidenceDate = $payload['latest_backup']['finished_at'] ?? null;
                    }

                    $formatDate = function (?string $isoDate): string {
                        if (!$isoDate) {
                            return '—';
                        }
                        return \Carbon\Carbon::parse($isoDate)->diffForHumans();
                    };
                    $formatRto = function (?int $seconds): string {
                        if (!$seconds) {
                            return '—';
                        }
                        $minutes = (int) floor($seconds / 60);
                        $secs = $seconds % 60;
                        return $minutes . 'm' . str_pad($secs, 2, '0', STR_PAD_LEFT) . 's';
                    };
                    $evidenceDateFormatted = $evidenceDate ? $formatDate($evidenceDate) : null;
                @endphp
                <div class="score-panel">
                    <div class="score-grid">
                        <div class="score-main">
                            @if ($hasScore)
                                <div class="score-total">{{ $scoreTotal }}<span>/100</span></div>
                            @else
                                <div class="score-total">—<span>/100</span></div>
                            @endif
                            <p class="score-label">{{ $statusLabel }}</p>
                        </div>
                        <div class="evidence-bar">
                            <div class="evidence-bar-track">
                                @if ($hasScore)
                                    <div class="evidence-bar-fill" style="width: {{ $scoreTotal }}%"></div>
                                @endif
                            </div>
                            @if ($evidenceDateFormatted)
                                <p class="evidence-date">Evidence from {{ $evidenceDateFormatted }}</p>
                            @endif
                        </div>
                    </div>

                    @if ($hasScore && ($payload['score']['staleness_capped'] ?? false))
                        <div class="notice amber">
                            Capped at 50 — restore not verified within 2× the scheduled test interval
                        </div>
                    @endif

                    @if ($hasScore && ($payload['score']['unknown_data_penalty'] ?? 0) > 0)
                        <div class="notice zinc">
                            −{{ $payload['score']['unknown_data_penalty'] }} Unknown data penalty
                        </div>
                    @endif
                </div>
            </section>

            {{-- Storage --}}
            @if (isset($payload['storage']) && is_array($payload['storage']))
                <section aria-labelledby="storage-heading">
                    <h2 id="storage-heading" class="section-title">Storage</h2>
                    @php
                        $storage = $payload['storage'];
                        $savings = $storage['savings'] ?? null;
                        $hasSavings = is_array($savings);
                        $hasLegacy = isset($storage['backup_bytes']) || isset($storage['transfer_bytes']);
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
                            $nothingMeasured = $baselineBytes === null && $storedBytes === null;
                            $barPercent = is_int($baselineBytes) && $baselineBytes > 0 && is_int($storedBytes) ? round(min(100, max(0, ($storedBytes / $baselineBytes) * 100)), 1) : null;
                            $baselineHuman = \App\Support\ByteSize::from($baselineBytes)->toNullableHuman();
                            $storedHuman = \App\Support\ByteSize::from($storedBytes)->toNullableHuman();
                            $scannedHuman = \App\Support\ByteSize::from($scannedBytes)->toNullableHuman();
                            $excludedHuman = \App\Support\ByteSize::from($excludedBytes)->toNullableHuman();
                        @endphp
                        <div class="savings-card">
                            <div class="savings-card-header">
                                <div class="savings-card-icon-tile" aria-hidden="true">
                                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                                        <path d="M3 3v18h18"></path>
                                        <path d="m19 9-5 5-4-4-3 3"></path>
                                    </svg>
                                </div>
                                <div>
                                    <h3 class="savings-card-title">{{ __('Backup savings') }}</h3>
                                    <p class="savings-card-subtitle">{{ __('Storage optimization') }}</p>
                                </div>
                            </div>

                            @if ($nothingMeasured)
                                <p class="savings-card-nothing">{{ __('Not measured yet') }}</p>
                            @else
                                @if (is_int($reductionPct) && $reductionPct >= 0)
                                    <div class="savings-card-reduction">
                                        <div class="savings-card-pct {{ $reductionPct > 0 ? '' : 'zero' }}">{{ $reductionPct }}%</div>
                                        <div class="savings-card-reduction-text">
                                            <h4 class="savings-card-reduction-heading">
                                                {{ $reductionPct > 0 ? __('Less data backed up') : __('Same size as a full-disk backup') }}
                                            </h4>
                                            <p class="savings-card-reduction-subline">{{ __('Compared with a full-disk backup') }}</p>
                                        </div>
                                    </div>
                                @elseif (!is_int($reductionPct) || $reductionPct < 0)
                                    <p class="savings-card-not-available">
                                        @if ($reductionPct === null)
                                            {{ __('Size reduction is not available yet.') }}
                                        @else
                                            {{ __('Backup size is larger than the full-disk baseline.') }}
                                        @endif
                                    </p>
                                @endif

                                <div class="savings-card-metrics">
                                    <div class="savings-card-metric-row">
                                        <span class="savings-card-metric-label">{{ __('Actual backup') }}</span>
                                        <span class="savings-card-metric-value">{{ $storedHuman }}</span>
                                    </div>
                                    @if ($barPercent !== null)
                                        <div class="savings-bar-track">
                                            <div class="savings-bar" role="img" aria-label="{{ __('Actual backup is :stored of a :baseline full-disk baseline', ['stored' => $storedHuman, 'baseline' => $baselineHuman]) }}" style="width: {{ $barPercent }}%"></div>
                                        </div>
                                    @endif
                                    <div class="savings-card-metric-row">
                                        <span class="savings-card-metric-label">{{ __('Full-disk baseline') }}</span>
                                        <span class="savings-card-metric-value">{{ $baselineHuman }}</span>
                                    </div>
                                </div>

                                <div class="savings-card-grid">
                                    <div class="savings-card-grid-item">
                                        <span class="savings-card-grid-label">{{ __('Scanned') }}</span>
                                        <span class="savings-card-grid-value">{{ $scannedHuman }}</span>
                                        @if ($coveragePct !== null)
                                            <span class="savings-card-grid-caption">{{ __('We only scan :pct% of the disk', ['pct' => $coveragePct]) }}</span>
                                        @endif
                                    </div>
                                    <div class="savings-card-grid-item">
                                        <span class="savings-card-grid-label">{{ __('Estimated excluded') }}</span>
                                        <span class="savings-card-grid-value">{{ $excludedHuman }}</span>
                                    </div>
                                </div>

                                <div class="savings-card-disclaimer">
                                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                        <circle cx="12" cy="12" r="10"></circle>
                                        <path d="M12 16v-4"></path>
                                        <path d="M12 8h.01"></path>
                                    </svg>
                                    <span>{{ __('A smaller backup doesn\'t prove it can be restored — verify restores to confirm.') }}</span>
                                </div>
                            @endif
                        </div>
                    @elseif ($hasLegacy)
                        {{-- Legacy fallback: backup_bytes / transfer_bytes (pre-task-254 reports) --}}
                        <div class="storage-grid">
                            @if (isset($backupBytes))
                                <div class="storage-item">
                                    <div class="storage-label">{{ __('Added by latest backup') }}</div>
                                    <div class="storage-value">{{ \App\Support\ByteSize::from($backupBytes)->toNullableHuman() }}</div>
                                </div>
                            @endif
                            @if (isset($transferBytes))
                                <div class="storage-item">
                                    <div class="storage-label">{{ __('Transferred') }}</div>
                                    <div class="storage-value">{{ \App\Support\ByteSize::from($transferBytes)->toNullableHuman() }}</div>
                                </div>
                            @endif
                        </div>
                    @else
                        <div class="storage-grid">
                            <div class="storage-item">
                                <div class="storage-label">{{ __('Storage') }}</div>
                                <div class="storage-value evidence-missing">{{ __('Not measured') }}</div>
                            </div>
                        </div>
                    @endif
                </section>
            @endif

            {{-- Evidence Summary --}}
            <section aria-labelledby="evidence-summary-heading">
                <h2 id="evidence-summary-heading" class="section-title">Evidence Summary</h2>
                <dl class="evidence-summary">
                    {{-- Restore Test --}}
                    @if (isset($payload['latest_restore_test']))
                        @php $rt = $payload['latest_restore_test']; @endphp
                        <div class="evidence-item">
                            <dt class="evidence-label">Restore test</dt>
                            <dd class="evidence-value">
                                @if ($rt['status'] === 'passed')
                                    <span class="status-badge pass">
                                        <svg fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"></path>
                                        </svg>
                                        Passed
                                    </span>
                                @else
                                    <span class="status-badge fail">
                                        <svg fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12"></path>
                                        </svg>
                                        Failed
                                    </span>
                                @endif
                                <span class="evidence-date-small">Completed
                                    {{ $formatDate($rt['finished_at'] ?? null) }}</span>
                                @if (isset($rt['rto_seconds']))
                                    @php
                                        $minutes = (int) floor($rt['rto_seconds'] / 60);
                                        $seconds = $rt['rto_seconds'] % 60;
                                        $rtoFormatted = $minutes . 'm' . str_pad($seconds, 2, '0', STR_PAD_LEFT) . 's';
                                    @endphp
                                    <span class="rto-badge">RTO {{ $rtoFormatted }}</span>
                                @endif
                            </dd>
                        </div>
                    @else
                        <div class="evidence-item">
                            <dt class="evidence-label">Restore test</dt>
                            <dd class="evidence-value evidence-missing">Not measured</dd>
                        </div>
                    @endif

                    {{-- Latest Backup --}}
                    @if (isset($payload['latest_backup']))
                        @php $backup = $payload['latest_backup']; @endphp
                        <div class="evidence-item">
                            <dt class="evidence-label">Latest backup</dt>
                            <dd class="evidence-value">
                                @if ($backup['status'] === 'completed')
                                    <span class="status-badge pass">
                                        <svg fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"></path>
                                        </svg>
                                        Completed
                                    </span>
                                @else
                                    <span class="status-badge fail">
                                        <svg fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12"></path>
                                        </svg>
                                        {{ ucfirst($backup['status']) }}
                                    </span>
                                @endif
                                <span class="evidence-date-small">Completed
                                    {{ $formatDate($backup['finished_at'] ?? null) }}</span>
                            </dd>
                        </div>
                    @else
                        <div class="evidence-item">
                            <dt class="evidence-label">Latest backup</dt>
                            <dd class="evidence-value evidence-missing">Not measured</dd>
                        </div>
                    @endif

                    {{-- Database Dump Integrity --}}
                    @if (isset($payload['db_dump']))
                        @php $dbDump = $payload['db_dump']; @endphp
                        <div class="evidence-item">
                            <dt class="evidence-label">Database dump integrity</dt>
                            <dd class="evidence-value">
                                @if ($dbDump['status'] === 'verified')
                                    <span class="status-badge pass">
                                        <svg fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"></path>
                                        </svg>
                                        Verified
                                    </span>
                                @else
                                    <span class="status-badge fail">
                                        <svg fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12"></path>
                                        </svg>
                                        {{ ucfirst($dbDump['status']) }}
                                    </span>
                                @endif
                            </dd>
                        </div>
                    @else
                        <div class="evidence-item">
                            <dt class="evidence-label">Database dump integrity</dt>
                            <dd class="evidence-value evidence-missing">Not measured</dd>
                        </div>
                    @endif
                </dl>
            </section>

            {{-- What Is Protected --}}
            @if (isset($payload['coverage']))
                <section aria-labelledby="coverage-heading">
                    <h2 id="coverage-heading" class="section-title">What is protected</h2>
                    @php
                        $coverage = $payload['coverage'];
                        $persistent = $coverage['persistent'] ?? 0;
                        $derived = $coverage['derived'] ?? 0;
                        $unresolved = $coverage['unresolved'] ?? 0;
                    @endphp
                    <dl class="coverage-grid">
                        <div class="coverage-item persistent">
                            <dt class="coverage-label">Persistent <span class="coverage-count">({{ $persistent }})</span></dt>
                            <dd class="coverage-desc">Protected data — included in backup</dd>
                        </div>
                        <div class="coverage-item derived">
                            <dt class="coverage-label">Derived <span class="coverage-count">({{ $derived }})</span></dt>
                            <dd class="coverage-desc">Excluded from backup by classification rule (regenerable data —
                                not data loss)</dd>
                        </div>
                        <div class="coverage-item unresolved">
                            <dt class="coverage-label">Unresolved <span class="coverage-count">({{ $unresolved }})</span></dt>
                            <dd class="coverage-desc">Needs review — classification could not determine data nature
                            </dd>
                        </div>
                    </dl>
                </section>
            @endif

            {{-- Verification Evidence --}}
            <section aria-labelledby="verification-evidence-heading">
                <h2 id="verification-evidence-heading" class="section-title">Verification evidence</h2>
                <div class="verification-evidence">
                    @if (isset($payload['latest_restore_test']) && ($payload['latest_restore_test']['status'] ?? '') === 'passed')
                        <p>A passed restore test proves that the backup can be restored and the database dump is
                            loadable. The test completed in
                            {{ $formatRto($payload['latest_restore_test']['rto_seconds'] ?? 0) }}.</p>
                    @elseif (isset($payload['latest_restore_test']) && ($payload['latest_restore_test']['status'] ?? '') === 'failed')
                        <p class="text-red">The latest restore test failed. The backup was not verified as restorable.
                        </p>
                    @elseif (isset($payload['latest_backup']) && ($payload['latest_backup']['status'] ?? '') === 'completed')
                        <p>A backup completed successfully, but no restore test has passed yet. A completed backup is
                            not proof of a successful restore.</p>
                    @else
                        <p>No backup or restore test data available to establish verification evidence.</p>
                    @endif

                    @if (isset($payload['db_dump']))
                        <p>Database dump integrity is checked separately during backup. Status:
                            <strong class="{{ ($payload['db_dump']['status'] ?? '') === 'verified' ? 'text-emerald' : 'text-red' }}">
                                {{ ucfirst($payload['db_dump']['status'] ?? 'unknown') }}
                            </strong>
                            . This is distinct from the restore test.
                        </p>
                    @endif
                </div>
            </section>

            {{-- Limitations --}}
            @php
                $hasLimitations = isset($payload['limitations']) && is_array($payload['limitations']) && count($payload['limitations']) > 0;
                $hasDivergence = isset($payload['latest_backup']) && isset($payload['coverage']) && ($payload['coverage']['derived'] ?? 0) > 0;
                $divergenceMessage = null;
                if ($hasDivergence) {
                    $derivedCount = $payload['coverage']['derived'];
                    if (isset($payload['derived_exclusion'])) {
                        $excludedCount = $payload['derived_exclusion']['count'] ?? 0;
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
                <section aria-labelledby="limitations-heading">
                    <h2 id="limitations-heading" class="section-title">Limitations</h2>
                    <ul class="limitations-list">
                        @if ($hasLimitations)
                            @foreach ($payload['limitations'] as $limitation)
                                <li class="limitation-item">
                                    <svg class="limitation-icon" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 9v2m0 4h.01m-6.938 4h13.856c1.54 0 2.502-1.667 1.732-3L13.732 4c-.77-1.333-2.694-1.333-3.464 0L3.34 16c-.77 1.333.192 3 1.732 3z">
                                        </path>
                                    </svg>
                                    <span>{{ __($limitation) }}</span>
                                </li>
                            @endforeach
                        @endif
                        @if ($divergenceMessage !== null)
                            <li class="limitation-item">
                                <svg class="limitation-icon" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 9v2m0 4h.01m-6.938 4h13.856c1.54 0 2.502-1.667 1.732-3L13.732 4c-.77-1.333-2.694-1.333-3.464 0L3.34 16c-.77 1.333.192 3 1.732 3z">
                                    </path>
                                </svg>
                                <span>{{ $divergenceMessage }}</span>
                            </li>
                        @endif
                    </ul>
                </section>
            @endif

            {{-- Footer --}}
            <footer>
                <p class="footer-line">
                    Generated by Storvanta on {{ $createdAt->toDateString() }}
                    @if ($stratumVersion !== null)
                        (v{{ $stratumVersion }})
                    @endif
                </p>
                @if ($attributionUrl !== '')
                    <p class="attribution-link">
                        <a href="{{ $attributionUrl }}" target="_blank" rel="noopener">{{ $attributionUrl }}</a>
                    </p>
                @endif
            </footer>
        </article>
    </div>
</body>

</html>
