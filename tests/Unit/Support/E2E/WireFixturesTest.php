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
}
