<?php

namespace Tests\Unit\Support\E2E;

use PHPUnit\Framework\TestCase;
use Tests\Support\E2E\WireFixtures;

/**
 * Guards WireFixtures against drifting from the real restic wire structs.
 *
 * The fixture's whole value is that it mirrors what restic actually prints; a
 * stray invented key or renamed field keeps the canned Tier-A harness green
 * against a shape restic never sends.
 */
class WireFixturesTest extends TestCase
{
    /**
     * restic v0.17.0 internal/ui/backup/json.go summaryOutput — the exact key set.
     *
     * @var list<string>
     */
    private const RESTIC_SUMMARY_KEYS = [
        'message_type',
        'files_new',
        'files_changed',
        'files_unmodified',
        'dirs_new',
        'dirs_changed',
        'dirs_unmodified',
        'data_blobs',
        'tree_blobs',
        'data_added',
        'data_added_packed',
        'total_files_processed',
        'total_bytes_processed',
        'total_duration',
        'snapshot_id',
        'dry_run',
    ];

    public function test_backup_summary_line_carries_exactly_restics_summary_keys(): void
    {
        $summaries = array_values(array_filter(
            array_map(
                fn (string $line): array => is_array($decoded = json_decode($line, true)) ? $decoded : [],
                explode("\n", trim(WireFixtures::resticBackupLog('abc123'))),
            ),
            fn (array $message): bool => ($message['message_type'] ?? '') === 'summary',
        ));

        $this->assertCount(1, $summaries);

        $keys = array_keys($summaries[0]);
        sort($keys);

        $expected = self::RESTIC_SUMMARY_KEYS;
        sort($expected);

        $this->assertSame($expected, $keys);
    }

    public function test_snapshot_uses_restics_excludes_field_not_exclude_paths(): void
    {
        $snapshots = json_decode(WireFixtures::resticSnapshotsLog('abc123', ['/srv/data']), true);

        $this->assertIsArray($snapshots);
        $this->assertArrayHasKey('excludes', $snapshots[0]);
        $this->assertArrayNotHasKey('exclude_paths', $snapshots[0]);
    }

    public function test_forget_group_emits_host_as_a_bare_string(): void
    {
        $raw = WireFixtures::resticForgetLog('stratum-1', ['deadbeef']);
        $group = json_decode(explode("\n", $raw)[0], true);

        $this->assertIsArray($group);
        $this->assertSame('stratum-1', $group[0]['host']);
        $this->assertArrayNotHasKey('hosts', $group[0]);
    }

    /**
     * restic 0.19.1 snapshots --json output (cmd_snapshots.go + data.SnapshotSummary).
     *
     * Verified against live restic/restic:0.19.1 output.
     */
    public function test_restic_snapshots_log_matches_real_wire_format(): void
    {
        $raw = WireFixtures::resticSnapshotsLog('abc123', ['/srv/data']);
        $snapshots = json_decode($raw, true);

        $this->assertIsArray($snapshots);
        $this->assertCount(1, $snapshots);

        $sn = $snapshots[0];

        // Top-level fields
        $this->assertArrayHasKey('time', $sn);
        $this->assertArrayHasKey('tree', $sn);
        $this->assertArrayHasKey('paths', $sn);
        $this->assertArrayHasKey('hostname', $sn);
        $this->assertArrayHasKey('username', $sn);
        $this->assertArrayHasKey('uid', $sn);
        $this->assertArrayHasKey('gid', $sn);
        $this->assertArrayHasKey('id', $sn);
        $this->assertArrayHasKey('short_id', $sn);
        $this->assertArrayHasKey('excludes', $sn);
        $this->assertArrayHasKey('tags', $sn);
        $this->assertArrayHasKey('parent', $sn);
        $this->assertArrayHasKey('original', $sn);
        $this->assertArrayHasKey('program_version', $sn);
        $this->assertArrayHasKey('summary', $sn);

        // Summary fields matching restic 0.19.1 SnapshotSummary
        $summary = $sn['summary'];
        $this->assertIsArray($summary);

        $expectedSummaryKeys = [
            'backup_start',
            'backup_end',
            'files_new',
            'files_changed',
            'files_unmodified',
            'dirs_new',
            'dirs_changed',
            'dirs_unmodified',
            'data_blobs',
            'tree_blobs',
            'data_added',
            'data_added_packed',
            'total_files_processed',
            'total_bytes_processed',
        ];

        foreach ($expectedSummaryKeys as $key) {
            $this->assertArrayHasKey($key, $summary, "Missing summary key: $key");
        }

        // Ensure total_blob_size is NOT present (it doesn't exist in restic 0.19.1)
        $this->assertArrayNotHasKey('total_blob_size', $summary);

        // program_version should be restic 0.19.1
        $this->assertStringStartsWith('restic 0.19', $sn['program_version']);
    }
}
