<?php

namespace App\Services\Reports;

use App\Models\Report;
use App\Support\ByteSize;
use App\Support\LocalTime;
use Carbon\Carbon;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\View;
use Illuminate\View\View as ViewObject;

class ReportExporter
{
    public function html(Report $report): string
    {
        $serverName = $report->server->name;
        $payload = $report->payload ?? [];
        $createdAt = $report->created_at;
        $stratumVersion = $report->stratum_version;
        $attributionUrl = Config::get('stratum.attribution_url', '');

        /** @var ViewObject $view */
        $view = View::make('reports.export-html', [
            'serverName' => $serverName,
            'payload' => $payload,
            'createdAt' => $createdAt,
            'stratumVersion' => $stratumVersion,
            'attributionUrl' => $attributionUrl,
        ]);

        return $view->render();
    }

    public function json(Report $report): string
    {
        $envelope = [
            'generated_at' => $report->created_at->toIso8601String(),
            'payload_schema_version' => $report->payload_schema_version,
            'payload' => $report->payload ?? [],
        ];

        if ($report->stratum_version !== null) {
            $envelope['stratum_version'] = $report->stratum_version;
        }

        $json = json_encode($envelope, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);

        if ($json === false) {
            throw new \RuntimeException('Failed to encode report JSON: '.json_last_error_msg());
        }

        return $json;
    }

    public function markdown(Report $report): string
    {
        $serverName = $report->server->name;
        $payload = $report->payload ?? [];
        $createdAt = $report->created_at;
        $stratumVersion = $report->stratum_version;

        $lines = [];

        // Title
        $lines[] = '# Backup & Recovery Report — '.$serverName;
        $lines[] = '';

        // Generated line
        $generatedLine = 'Generated '.LocalTime::format($createdAt).' ('.LocalTime::timezone().')';
        if ($stratumVersion !== null) {
            $generatedLine .= ' · Storvanta '.$stratumVersion;
        }
        $lines[] = $generatedLine;
        $lines[] = '';

        // Recovery Status
        $lines[] = '## Recovery Status';
        $lines[] = '';
        $hasScore = isset($payload['score']);
        $hasRestoreTest = isset($payload['latest_restore_test']);
        $restoreTestPassed = $hasRestoreTest && ($payload['latest_restore_test']['status'] ?? '') === 'passed';
        $restoreTestFailed = $hasRestoreTest && ($payload['latest_restore_test']['status'] ?? '') === 'failed';
        $hasBackup = isset($payload['latest_backup']) && ($payload['latest_backup']['status'] ?? '') === 'completed';

        if ($hasScore) {
            $lines[] = 'Score: '.$payload['score']['total'].'/100';
        } else {
            $lines[] = 'Score: —/100';
        }

        if ($restoreTestPassed) {
            $lines[] = 'Status: Restore verified';
        } elseif ($restoreTestFailed) {
            $lines[] = 'Status: Verification failed';
        } elseif ($hasBackup) {
            $lines[] = 'Status: Not yet verified';
        } else {
            $lines[] = 'Status: No score yet';
        }

        if ($hasScore && ($payload['score']['staleness_capped'] ?? false)) {
            $lines[] = '';
            $lines[] = 'Capped at 50 — restore not verified within 2× the scheduled test interval';
        }

        if ($hasScore && (($payload['score']['unknown_data_penalty'] ?? 0) > 0)) {
            $lines[] = '';
            $lines[] = '−'.$payload['score']['unknown_data_penalty'].' (unknown data penalty)';
        }
        $lines[] = '';

        // Storage
        $lines[] = '## Storage';
        $lines[] = '';
        $savings = $payload['storage']['savings'] ?? null;
        $hasSavings = is_array($savings);
        $hasLegacy = isset($payload['storage']['backup_bytes']) || isset($payload['storage']['transfer_bytes']);
        $backupBytes = $payload['storage']['backup_bytes'] ?? null;
        $transferBytes = $payload['storage']['transfer_bytes'] ?? null;

        if ($hasSavings) {
            $baseline = $savings['baseline_bytes'] ?? null;
            $scanned = $savings['scanned_bytes'] ?? null;
            $excluded = $savings['excluded_bytes'] ?? null;
            $stored = $savings['stored_bytes'] ?? null;
            $reductionPct = $savings['reduction_pct'] ?? null;

            $hasSavingsValues = $baseline !== null
                || $scanned !== null
                || $excluded !== null
                || $stored !== null;

            if (! $hasSavingsValues) {
                $lines[] = 'Not measured';
            } else {
                // Headline sentence
                $headlineParts = [];
                if ($baseline !== null) {
                    $headlineParts[] = 'Full-disk backup would be '.ByteSize::from($baseline)->toHuman();
                }
                if ($stored !== null) {
                    $headlineParts[] = 'Storvanta stored '.ByteSize::from($stored)->toHuman();
                }
                $headline = implode('; ', $headlineParts);
                if ($reductionPct !== null) {
                    $headline .= ' — '.$reductionPct.'% smaller';
                }
                $lines[] = $headline.'.';

                // Funnel list block — only measured values are emitted
                $rows = [
                    'Full-disk baseline (df)' => $baseline,
                    'Scanned (data paths)' => $scanned,
                    'Excluded by classification (estimate)' => $excluded,
                    'Stored (snapshot)' => $stored,
                ];
                $coveragePct = $savings['coverage_pct'] ?? null;
                foreach ($rows as $label => $bytes) {
                    if ($bytes !== null) {
                        $line = '- '.$label.': '.ByteSize::from($bytes)->toHuman();
                        if ($label === 'Scanned (data paths)' && $coveragePct !== null) {
                            $line .= ' — we only scan '.$coveragePct.'% of the disk';
                        }
                        $lines[] = $line;
                    }
                }
            }
        } elseif ($hasLegacy) {
            // Legacy fallback: backup_bytes / transfer_bytes (pre-task-254 reports)
            if ($backupBytes !== null) {
                $lines[] = 'Added by latest backup: '.ByteSize::from($backupBytes)->toHuman();
            }
            if ($transferBytes !== null) {
                $lines[] = 'Transferred: '.ByteSize::from($transferBytes)->toHuman();
            }
        } else {
            $lines[] = 'Not measured';
        }
        $lines[] = '';

        // Evidence Summary
        $lines[] = '## Evidence Summary';
        $lines[] = '';

        // Restore Test
        $lines[] = '### Restore Test';
        $lines[] = '';
        if (isset($payload['latest_restore_test'])) {
            $rt = $payload['latest_restore_test'];
            $statusLabel = match ($rt['status']) {
                'passed' => 'Passed',
                'failed' => 'Failed',
                default => ucfirst($rt['status']),
            };
            $lines[] = 'Status: '.$statusLabel;
            $lines[] = 'Completed: '.($rt['finished_at'] ? Carbon::parse($rt['finished_at'])->diffForHumans() : '—');
            if (isset($rt['rto_seconds'])) {
                $minutes = (int) floor($rt['rto_seconds'] / 60);
                $seconds = $rt['rto_seconds'] % 60;
                $rtoFormatted = $minutes.'m'.str_pad((string) $seconds, 2, '0', STR_PAD_LEFT).'s';
                $lines[] = 'RTO: '.$rtoFormatted;
            }
        } else {
            $lines[] = 'Not measured';
        }
        $lines[] = '';

        // Latest Backup
        $lines[] = '### Latest Backup';
        $lines[] = '';
        if (isset($payload['latest_backup'])) {
            $backup = $payload['latest_backup'];
            $statusLabel = $backup['status'] === 'completed' ? 'Completed' : ucfirst($backup['status']);
            $lines[] = 'Status: '.$statusLabel;
            $lines[] = 'Completed: '.($backup['finished_at'] ? Carbon::parse($backup['finished_at'])->diffForHumans() : '—');
        } else {
            $lines[] = 'Not measured';
        }
        $lines[] = '';

        // Database Dump Integrity
        $lines[] = '### Database Dump Integrity';
        $lines[] = '';
        if (isset($payload['db_dump'])) {
            $dbDump = $payload['db_dump'];
            $statusLabel = $dbDump['status'] === 'verified' ? 'Verified' : ucfirst($dbDump['status']);
            $lines[] = 'Status: '.$statusLabel;
        } else {
            $lines[] = 'Not measured';
        }
        $lines[] = '';

        // What is protected
        $lines[] = '## What is protected';
        $lines[] = '';
        if (isset($payload['coverage'])) {
            $coverage = $payload['coverage'];
            $persistent = $coverage['persistent'] ?? 0;
            $derived = $coverage['derived'] ?? 0;
            $unresolved = $coverage['unresolved'] ?? 0;
            $lines[] = 'Persistent ('.$persistent.'): Protected data — included in backup';
            $lines[] = 'Derived ('.$derived.'): Excluded from backup by classification rule (regenerable data — not data loss)';
            $lines[] = 'Unresolved ('.$unresolved.'): Needs review — classification could not determine data nature';
        } else {
            $lines[] = 'Not measured';
        }
        $lines[] = '';

        // Verification Evidence
        $lines[] = '## Verification Evidence';
        $lines[] = '';
        if (isset($payload['latest_restore_test']) && ($payload['latest_restore_test']['status'] ?? '') === 'passed') {
            $rtoSeconds = $payload['latest_restore_test']['rto_seconds'] ?? 0;
            $minutes = (int) floor($rtoSeconds / 60);
            $seconds = $rtoSeconds % 60;
            $rtoFormatted = $minutes.'m'.str_pad((string) $seconds, 2, '0', STR_PAD_LEFT).'s';
            $lines[] = 'A passed restore test proves that the backup can be restored and the database dump is loadable. The test completed in '.$rtoFormatted.'.';
        } elseif (isset($payload['latest_restore_test']) && ($payload['latest_restore_test']['status'] ?? '') === 'failed') {
            $lines[] = 'The latest restore test failed. The backup was not verified as restorable.';
        } elseif (isset($payload['latest_backup']) && ($payload['latest_backup']['status'] ?? '') === 'completed') {
            $lines[] = 'A backup completed successfully, but no restore test has passed yet. A completed backup is not proof of a successful restore.';
        } else {
            $lines[] = 'No backup or restore test data available to establish verification evidence.';
        }

        if (isset($payload['db_dump'])) {
            $lines[] = '';
            $status = $payload['db_dump']['status'] ?? 'unknown';
            $lines[] = 'Database dump integrity is checked separately during backup. Status: '.ucfirst($status).'. This is distinct from the restore test.';
        }
        $lines[] = '';

        // Limitations
        $lines[] = '## Limitations';
        $lines[] = '';
        $limitationsRendered = false;
        if (isset($payload['limitations']) && is_array($payload['limitations']) && count($payload['limitations']) > 0) {
            foreach ($payload['limitations'] as $limitation) {
                $lines[] = '- '.__($limitation);
            }
            $limitationsRendered = true;
        }

        // Snapshot-divergence limitations
        if (isset($payload['latest_backup']) && isset($payload['coverage']) && ($payload['coverage']['derived'] ?? 0) > 0) {
            $derivedCount = $payload['coverage']['derived'];
            if (isset($payload['derived_exclusion'])) {
                $excludedCount = $payload['derived_exclusion']['count'] ?? 0;
                if ($excludedCount < $derivedCount) {
                    $stillPresent = $derivedCount - $excludedCount;
                    $lines[] = "- {$stillPresent} of {$derivedCount} derived-classified paths were still present in the latest backup snapshot — needs review";
                    $limitationsRendered = true;
                }
            } else {
                $lines[] = '- Derived exclusion could not be confirmed against the latest snapshot — needs review';
                $limitationsRendered = true;
            }
        }

        if (! $limitationsRendered) {
            $lines[] = 'Not measured';
        }

        return implode("\n", $lines);
    }
}
