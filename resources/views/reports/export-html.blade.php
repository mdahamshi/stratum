<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>{{ $serverName }} — Backup & Recovery Report</title>
    <style>
        * { box-sizing: border-box; margin: 0; padding: 0; }
        body {
            font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, "Helvetica Neue", Arial, sans-serif;
            line-height: 1.6;
            color: #18181b;
            background: #fafafa;
            padding: 2rem 1rem;
        }
        .container { max-width: 800px; margin: 0 auto; }
        .header {
            text-align: center;
            margin-bottom: 2rem;
            padding-bottom: 1.5rem;
            border-bottom: 1px solid #e4e4e7;
        }
        .header h1 {
            font-size: 1.875rem;
            font-weight: 700;
            color: #18181b;
            margin-bottom: 0.5rem;
        }
        .header .meta {
            font-size: 0.875rem;
            color: #71717a;
        }
        .section {
            background: #fff;
            border: 1px solid #e4e4e7;
            border-radius: 0.75rem;
            padding: 1.5rem;
            margin-bottom: 1.5rem;
        }
        .section h2 {
            font-size: 1.125rem;
            font-weight: 600;
            color: #18181b;
            margin-bottom: 1rem;
            padding-bottom: 0.5rem;
            border-bottom: 1px solid #e4e4e7;
        }
        .section h3 {
            font-size: 1rem;
            font-weight: 600;
            color: #3f3f46;
            margin-bottom: 0.5rem;
        }
        .score-card {
            text-align: center;
            margin-bottom: 1.5rem;
        }
        .score-total {
            font-size: 3rem;
            font-weight: 700;
            color: #18181b;
        }
        .score-total span {
            font-size: 1.5rem;
            font-weight: 400;
            color: #a1a1aa;
        }
        .score-label {
            font-size: 0.875rem;
            color: #71717a;
            margin-top: 0.25rem;
        }
        .component-row {
            display: flex;
            justify-content: space-between;
            align-items: center;
            padding: 0.5rem 0;
            border-bottom: 1px solid #f4f4f5;
        }
        .component-row:last-child { border-bottom: none; }
        .component-label { font-size: 0.875rem; color: #3f3f46; }
        .component-state {
            display: flex;
            align-items: center;
            gap: 0.5rem;
            font-size: 0.875rem;
            font-weight: 500;
        }
        .component-state.pass { color: #059669; }
        .component-state.fail { color: #dc2626; }
        .component-state.na { color: #a1a1aa; }
        .badge {
            display: inline-flex;
            align-items: center;
            padding: 0.25rem 0.5rem;
            font-size: 0.75rem;
            font-weight: 500;
            border-radius: 0.375rem;
        }
        .badge.emerald { background: #dcfce7; color: #166534; }
        .badge.red { background: #fee2e2; color: #991b1b; }
        .badge.zinc { background: #f4f4f5; color: #71717a; }
        .grid-2 { display: grid; grid-template-columns: repeat(2, 1fr); gap: 1rem; }
        .grid-3 { display: grid; grid-template-columns: repeat(3, 1fr); gap: 1rem; }
        @media (max-width: 640px) {
            .grid-2, .grid-3 { grid-template-columns: 1fr; }
        }
        .stat-item { text-align: center; }
        .stat-label {
            font-size: 0.75rem;
            text-transform: uppercase;
            letter-spacing: 0.05em;
            color: #a1a1aa;
            margin-bottom: 0.25rem;
        }
        .stat-value { font-size: 1.25rem; font-weight: 600; color: #18181b; }
        .notice {
            padding: 0.75rem;
            border-radius: 0.5rem;
            font-size: 0.875rem;
            margin-top: 1rem;
        }
        .notice.amber { background: #fffbeb; color: #92400e; }
        .notice.zinc { background: #f4f4f5; color: #52525b; }
        .limitations-list { list-style: none; }
        .limitation-item {
            display: flex;
            align-items: flex-start;
            gap: 0.5rem;
            padding: 0.5rem 0;
            font-size: 0.875rem;
            color: #3f3f46;
        }
        .limitation-icon { color: #f59e0b; flex-shrink: 0; margin-top: 0.125rem; }
        .centered-notice {
            text-align: center;
            padding: 2rem;
            color: #71717a;
        }
        .centered-notice svg { width: 2rem; height: 2rem; margin-bottom: 0.5rem; }
    </style>
</head>
<body>
    <div class="container">
        <header class="header">
            <h1>{{ $serverName }} — Backup & Recovery Report</h1>
            <div class="meta">
                Generated {{ $createdAt->format('Y-m-d H:i') }}
                @if ($stratumVersion !== null)
                    · Stratum {{ $stratumVersion }}
                @endif
            </div>
        </header>

        {{-- Recovery Score --}}
        <section class="section">
            <h2>Recovery Score</h2>
            @if (isset($payload['score']))
                @php
                    $score = $payload['score'];
                    $components = $score['components'] ?? [];
                @endphp
                <div class="score-card">
                    <div class="score-total">{{ $score['total'] }}<span>/100</span></div>
                    <div class="score-label">Recovery Score</div>
                </div>

                <div>
                    @foreach ([
                        ['label' => 'Backup completed', 'key' => 'backup'],
                        ['label' => 'DB dump integrity', 'key' => 'db_dump'],
                        ['label' => 'Persistent volumes backed up', 'key' => 'persistent_volumes'],
                        ['label' => 'Derived data correctly excluded', 'key' => 'derived_excluded'],
                        ['label' => 'Restore-safety procedure verified', 'key' => 'restore_safety'],
                        ['label' => 'Verified restore test passed', 'key' => 'verified_restore'],
                    ] as $component)
                        @php
                            $value = $components[$component['key']] ?? null;
                            $state = match(true) {
                                $value === null => 'na',
                                $value > 0 => 'pass',
                                default => 'fail',
                            };
                        @endphp
                        <div class="component-row">
                            <span class="component-label">{{ $component['label'] }}</span>
                            <div class="component-state {{ $state }}">
                                @if ($state === 'pass')
                                    <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"></path></svg>
                                    Pass
                                @elseif ($state === 'fail')
                                    <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12"></path></svg>
                                    Fail
                                @else
                                    N/A
                                @endif
                            </div>
                        </div>
                    @endforeach
                </div>

                @if ($score['staleness_capped'] ?? false)
                    <div class="notice amber">
                        Capped at 50 — restore not verified within 2× the scheduled test interval
                    </div>
                @endif

                @if (($score['unknown_data_penalty'] ?? 0) > 0)
                    <div class="notice zinc">
                        −{{ $score['unknown_data_penalty'] }} (unknown data penalty)
                    </div>
                @endif
            @else
                <div class="centered-notice">
                    <svg fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M13 16h-1v-4h-1m1-4h.01M21 12a9 9 0 11-18 0 9 9 0 0118 0z"></path></svg>
                    <h3>No score yet</h3>
                    <p>No Recovery Score was available when this report was generated.</p>
                </div>
            @endif
        </section>

        {{-- Latest Backup --}}
        <section class="section">
            <h2>Latest Backup</h2>
            @if (isset($payload['latest_backup']))
                @php $backup = $payload['latest_backup']; @endphp
                <div class="grid-2">
                    <div class="stat-item">
                        <div class="stat-label">Status</div>
                        <div class="stat-value">
                            <span class="badge {{ $backup['status'] === 'completed' ? 'emerald' : 'red' }}">
                                {{ ucfirst($backup['status']) }}
                            </span>
                        </div>
                    </div>
                    <div class="stat-item">
                        <div class="stat-label">Completed</div>
                        <div class="stat-value">{{ $backup['finished_at'] ? \Carbon\Carbon::parse($backup['finished_at'])->diffForHumans() : '—' }}</div>
                    </div>
                </div>
            @else
                <div class="centered-notice">
                    <svg fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M13 16h-1v-4h-1m1-4h.01M21 12a9 9 0 11-18 0 9 9 0 0118 0z"></path></svg>
                    <h3>Not measured</h3>
                    <p>No backup data was available when this report was generated.</p>
                </div>
            @endif
        </section>

        {{-- Database Dump Integrity --}}
        <section class="section">
            <h2>Database Dump Integrity</h2>
            @if (isset($payload['db_dump']))
                @php $dbDump = $payload['db_dump']; @endphp
                <div>
                    <div class="stat-label">Status</div>
                    <div class="stat-value">
                        <span class="badge {{ $dbDump['status'] === 'verified' ? 'emerald' : 'red' }}">
                            {{ ucfirst($dbDump['status']) }}
                        </span>
                    </div>
                </div>
            @else
                <div class="centered-notice">
                    <svg fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M13 16h-1v-4h-1m1-4h.01M21 12a9 9 0 11-18 0 9 9 0 0118 0z"></path></svg>
                    <h3>Not measured</h3>
                    <p>No database dump integrity data was available when this report was generated.</p>
                </div>
            @endif
        </section>

        {{-- Coverage --}}
        <section class="section">
            <h2>Coverage</h2>
            @if (isset($payload['coverage']))
                @php $coverage = $payload['coverage']; @endphp
                <div class="grid-3">
                    <div class="stat-item">
                        <div class="stat-label">Persistent</div>
                        <div class="stat-value">{{ $coverage['persistent'] ?? 0 }}</div>
                    </div>
                    <div class="stat-item">
                        <div class="stat-label">Derived</div>
                        <div class="stat-value">{{ $coverage['derived'] ?? 0 }}</div>
                    </div>
                    <div class="stat-item">
                        <div class="stat-label">Unresolved</div>
                        <div class="stat-value">{{ $coverage['unresolved'] ?? 0 }}</div>
                    </div>
                </div>
            @else
                <div class="centered-notice">
                    <svg fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M13 16h-1v-4h-1m1-4h.01M21 12a9 9 0 11-18 0 9 9 0 0118 0z"></path></svg>
                    <h3>Not measured</h3>
                    <p>No coverage data was available when this report was generated.</p>
                </div>
            @endif
        </section>

        {{-- Derived Data Exclusion --}}
        <section class="section">
            <h2>Derived Data Exclusion</h2>
            @if (isset($payload['derived_exclusion']))
                @php $derived = $payload['derived_exclusion']; @endphp
                <div class="grid-2">
                    <div class="stat-item">
                        <div class="stat-label">Excluded Count</div>
                        <div class="stat-value">{{ $derived['count'] ?? 0 }}</div>
                    </div>
                    <div class="stat-item">
                        <div class="stat-label">Data Nature</div>
                        <div class="stat-value">{{ $derived['nature'] ?? '—' }}</div>
                    </div>
                </div>
            @else
                <div class="centered-notice">
                    <svg fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M13 16h-1v-4h-1m1-4h.01M21 12a9 9 0 11-18 0 9 9 0 0118 0z"></path></svg>
                    <h3>Not measured</h3>
                    <p>No derived exclusion data was available when this report was generated.</p>
                </div>
            @endif
        </section>

        {{-- Latest Restore Test --}}
        <section class="section">
            <h2>Latest Restore Test</h2>
            @if (isset($payload['latest_restore_test']))
                @php $restore = $payload['latest_restore_test']; @endphp
                <div class="grid-3">
                    <div class="stat-item">
                        <div class="stat-label">Status</div>
                        <div class="stat-value">
                            <span class="badge {{ $restore['status'] === 'passed' ? 'emerald' : 'red' }}">
                                {{ ucfirst($restore['status']) }}
                            </span>
                        </div>
                    </div>
                    <div class="stat-item">
                        <div class="stat-label">Completed</div>
                        <div class="stat-value">{{ $restore['finished_at'] ? \Carbon\Carbon::parse($restore['finished_at'])->diffForHumans() : '—' }}</div>
                    </div>
                    <div class="stat-item">
                        <div class="stat-label">RTO</div>
                        <div class="stat-value">
                            @if (isset($restore['rto_seconds']))
                                @php
                                    $minutes = (int) floor($restore['rto_seconds'] / 60);
                                    $seconds = $restore['rto_seconds'] % 60;
                                    $rtoFormatted = $minutes . 'm' . str_pad($seconds, 2, '0', STR_PAD_LEFT) . 's';
                                @endphp
                                {{ $rtoFormatted }}
                            @else
                                —
                            @endif
                        </div>
                    </div>
                </div>
            @else
                <div class="centered-notice">
                    <svg fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M13 16h-1v-4h-1m1-4h.01M21 12a9 9 0 11-18 0 9 9 0 0118 0z"></path></svg>
                    <h3>Not measured</h3>
                    <p>No restore test data was available when this report was generated.</p>
                </div>
            @endif
        </section>

        {{-- Limitations --}}
        <section class="section">
            <h2>Limitations</h2>
            @if (isset($payload['limitations']) && is_array($payload['limitations']) && count($payload['limitations']) > 0)
                <ul class="limitations-list">
                    @foreach ($payload['limitations'] as $limitation)
                        <li class="limitation-item">
                            <svg class="limitation-icon w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 9v2m0 4h.01m-6.938 4h13.856c1.54 0 2.502-1.667 1.732-3L13.732 4c-.77-1.333-2.694-1.333-3.464 0L3.34 16c-.77 1.333.192 3 1.732 3z"></path></svg>
                            <span>{{ __($limitation) }}</span>
                        </li>
                    @endforeach
                </ul>
            @else
                <div class="centered-notice">
                    <svg fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M13 16h-1v-4h-1m1-4h.01M21 12a9 9 0 11-18 0 9 9 0 0118 0z"></path></svg>
                    <h3>Not measured</h3>
                    <p>No limitations were recorded when this report was generated.</p>
                </div>
            @endif
        </section>

        {{-- Storage --}}
        <section class="section">
            <h2>Storage</h2>
            @if (isset($payload['storage']) && is_array($payload['storage']) && count($payload['storage']) > 0)
                @php $storage = $payload['storage']; @endphp
                <div class="grid-2">
                    @if (isset($storage['backup_bytes']))
                        <div class="stat-item">
                            <div class="stat-label">Backup Size</div>
                            <div class="stat-value">{{ \App\Support\ByteSize::from($storage['backup_bytes'])->toHuman() }}</div>
                        </div>
                    @endif
                    @if (isset($storage['transfer_bytes']))
                        <div class="stat-item">
                            <div class="stat-label">Transfer Size</div>
                            <div class="stat-value">{{ \App\Support\ByteSize::from($storage['transfer_bytes'])->toHuman() }}</div>
                        </div>
                    @endif
                </div>
            @else
                <div class="centered-notice">
                    <svg fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M13 16h-1v-4h-1m1-4h.01M21 12a9 9 0 11-18 0 9 9 0 0118 0z"></path></svg>
                    <h3>Not measured</h3>
                    <p>No storage data was available when this report was generated.</p>
                </div>
            @endif
        </section>
    </div>
</body>
</html>