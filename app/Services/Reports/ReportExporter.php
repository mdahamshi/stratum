<?php

namespace App\Services\Reports;

use App\Models\Report;
use App\Support\ByteSize;
use Carbon\Carbon;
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

        /** @var ViewObject $view */
        $view = View::make('reports.export-html', [
            'serverName' => $serverName,
            'payload' => $payload,
            'createdAt' => $createdAt,
            'stratumVersion' => $stratumVersion,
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
        $lines[] = '# Stratum Report — '.$serverName;
        $lines[] = '';

        // Generated line
        $generatedLine = 'Generated '.$createdAt->format('Y-m-d H:i');
        if ($stratumVersion !== null) {
            $generatedLine .= ' · Stratum '.$stratumVersion;
        }
        $lines[] = $generatedLine;
        $lines[] = '';

        // Recovery Score
        $lines[] = '## Recovery Score';
        $lines[] = '';
        if (isset($payload['score'])) {
            $score = $payload['score'];
            $lines[] = 'Total: '.$score['total'].'/100';
            $lines[] = '';

            $components = $score['components'] ?? [];
            $componentLabels = [
                'backup' => 'Backup completed',
                'db_dump' => 'DB dump integrity',
                'persistent_volumes' => 'Persistent volumes backed up',
                'derived_excluded' => 'Derived data correctly excluded',
                'restore_safety' => 'Restore-safety procedure verified',
                'verified_restore' => 'Verified restore test passed',
            ];

            foreach ($componentLabels as $key => $label) {
                $value = $components[$key] ?? null;
                $state = match (true) {
                    $value === null => 'N/A',
                    $value > 0 => 'Pass',
                    default => 'Fail',
                };
                $lines[] = $label.': '.$state;
            }

            if (($score['staleness_capped'] ?? false)) {
                $lines[] = '';
                $lines[] = 'Capped at 50 — restore not verified within 2× the scheduled test interval';
            }

            if (($score['unknown_data_penalty'] ?? 0) > 0) {
                $lines[] = '';
                $lines[] = '−'.$score['unknown_data_penalty'].' (unknown data penalty)';
            }
        } else {
            $lines[] = 'No score yet';
        }
        $lines[] = '';

        // Latest Backup
        $lines[] = '## Latest Backup';
        $lines[] = '';
        if (isset($payload['latest_backup'])) {
            $backup = $payload['latest_backup'];
            $lines[] = 'Status: '.ucfirst($backup['status']);
            $lines[] = 'Completed: '.($backup['finished_at'] ? Carbon::parse($backup['finished_at'])->diffForHumans() : '—');
        } else {
            $lines[] = 'Not measured';
        }
        $lines[] = '';

        // Database Dump Integrity
        $lines[] = '## Database Dump Integrity';
        $lines[] = '';
        if (isset($payload['db_dump'])) {
            $dbDump = $payload['db_dump'];
            $lines[] = 'Status: '.ucfirst($dbDump['status']);
        } else {
            $lines[] = 'Not measured';
        }
        $lines[] = '';

        // Coverage
        $lines[] = '## Coverage';
        $lines[] = '';
        if (isset($payload['coverage'])) {
            $coverage = $payload['coverage'];
            $lines[] = 'Persistent: '.($coverage['persistent'] ?? 0);
            $lines[] = 'Derived: '.($coverage['derived'] ?? 0);
            $lines[] = 'Unresolved: '.($coverage['unresolved'] ?? 0);
        } else {
            $lines[] = 'Not measured';
        }
        $lines[] = '';

        // Derived Data Exclusion
        $lines[] = '## Derived Data Exclusion';
        $lines[] = '';
        if (isset($payload['derived_exclusion'])) {
            $derived = $payload['derived_exclusion'];
            $lines[] = 'Excluded Count: '.($derived['count'] ?? 0);
            $lines[] = 'Data Nature: '.($derived['nature'] ?? '—');
        } else {
            $lines[] = 'Not measured';
        }
        $lines[] = '';

        // Latest Restore Test
        $lines[] = '## Latest Restore Test';
        $lines[] = '';
        if (isset($payload['latest_restore_test'])) {
            $restore = $payload['latest_restore_test'];
            $lines[] = 'Status: '.ucfirst($restore['status']);
            $lines[] = 'Completed: '.($restore['finished_at'] ? Carbon::parse($restore['finished_at'])->diffForHumans() : '—');
            if (isset($restore['rto_seconds'])) {
                $minutes = (int) floor($restore['rto_seconds'] / 60);
                $seconds = $restore['rto_seconds'] % 60;
                $rtoFormatted = $minutes.'m'.str_pad((string) $seconds, 2, '0', STR_PAD_LEFT).'s';
                $lines[] = 'RTO: '.$rtoFormatted;
            }
        } else {
            $lines[] = 'Not measured';
        }
        $lines[] = '';

        // Limitations
        $lines[] = '## Limitations';
        $lines[] = '';
        if (isset($payload['limitations']) && is_array($payload['limitations']) && count($payload['limitations']) > 0) {
            foreach ($payload['limitations'] as $limitation) {
                $lines[] = '- '.__($limitation);
            }
        } else {
            $lines[] = 'Not measured';
        }
        $lines[] = '';

        // Storage
        $lines[] = '## Storage';
        $lines[] = '';
        if (isset($payload['storage']) && is_array($payload['storage']) && count($payload['storage']) > 0) {
            $storage = $payload['storage'];
            if (isset($storage['backup_bytes'])) {
                $lines[] = 'Backup Size: '.ByteSize::from($storage['backup_bytes'])->toHuman();
            }
            if (isset($storage['transfer_bytes'])) {
                $lines[] = 'Transfer Size: '.ByteSize::from($storage['transfer_bytes'])->toHuman();
            }
        } else {
            $lines[] = 'Not measured';
        }

        return implode("\n", $lines);
    }
}
