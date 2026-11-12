<?php

namespace Tests\Unit\Backup;

use App\Services\Backup\ResticJsonParser;
use Tests\TestCase;

/**
 * Unit tests for ResticJsonParser.
 *
 * Parses real-shaped restic --json line stream and docker State JSON.
 */
class ResticJsonParserTest extends TestCase
{
    public function test_parse_restic_summary_from_json_lines(): void
    {
        $rawOutput = <<<'JSON'
{"message_type":"status","total_files":100,"total_bytes":1024,"files_done":50,"bytes_done":512}
{"message_type":"status","total_files":100,"total_bytes":1024,"files_done":75,"bytes_done":768}
{"message_type":"summary","snapshot_id":"abc123def456","files_new":10,"data_added":2048,"total_files_processed":110,"total_bytes_processed":3072}
JSON;

        $summary = ResticJsonParser::parseResticSummary($rawOutput);

        $this->assertNotNull($summary);
        $this->assertEquals('abc123def456', $summary['snapshot_id']);
        $this->assertEquals(10, $summary['files_new']);
        $this->assertEquals(2048, $summary['bytes_added']);
        $this->assertEquals(110, $summary['total_files']);
        $this->assertEquals(3072, $summary['total_bytes']);
    }

    public function test_parse_restic_summary_returns_last_summary(): void
    {
        $rawOutput = <<<'JSON'
{"message_type":"summary","snapshot_id":"first","files_new":1,"data_added":100,"total_files_processed":10,"total_bytes_processed":1000}
{"message_type":"status","files_done":5}
{"message_type":"summary","snapshot_id":"second","files_new":2,"data_added":200,"total_files_processed":12,"total_bytes_processed":1200}
JSON;

        $summary = ResticJsonParser::parseResticSummary($rawOutput);

        $this->assertNotNull($summary);
        $this->assertEquals('second', $summary['snapshot_id']);
        $this->assertEquals(2, $summary['files_new']);
    }

    public function test_parse_latest_status_returns_last_backup_status(): void
    {
        $rawOutput = <<<'JSON'
{"message_type":"status","percent_done":0.1,"total_files":10,"total_bytes":1024,"files_done":1,"bytes_done":100}
{"message_type":"status","percent_done":0.42,"total_files":10,"total_bytes":1024,"files_done":5,"bytes_done":512}
{"message_type":"summary","snapshot_id":"abc","files_new":5}
JSON;

        $status = ResticJsonParser::parseLatestStatus($rawOutput);

        $this->assertNotNull($status);
        $this->assertSame(0.42, $status['percent_done']);
        $this->assertSame(512, $status['bytes_done']);
        $this->assertSame(1024, $status['total_bytes']);
        $this->assertSame(5, $status['files_done']);
        $this->assertSame(10, $status['total_files']);
    }

    public function test_parse_latest_status_accepts_restore_keys(): void
    {
        $rawOutput = <<<'JSON'
{"message_type":"status","percent_done":0.7,"total_files":20,"total_bytes":2048,"files_restored":7,"bytes_restored":1024}
JSON;

        $status = ResticJsonParser::parseLatestStatus($rawOutput);

        $this->assertNotNull($status);
        $this->assertSame(1024, $status['bytes_done']);
        $this->assertSame(7, $status['files_done']);
    }

    public function test_parse_latest_status_returns_null_when_none(): void
    {
        $rawOutput = <<<'JSON'
{"message_type":"summary","snapshot_id":"abc"}
not json
JSON;

        $this->assertNull(ResticJsonParser::parseLatestStatus($rawOutput));
        $this->assertNull(ResticJsonParser::parseLatestStatus(''));
    }

    public function test_parse_restic_summary_returns_null_for_empty(): void
    {
        $summary = ResticJsonParser::parseResticSummary('');
        $this->assertNull($summary);

        $summary = ResticJsonParser::parseResticSummary('not json at all');
        $this->assertNull($summary);
    }

    public function test_parse_restic_summary_handles_malformed_lines(): void
    {
        $rawOutput = <<<'JSON'
{"message_type":"status","total_files":100,"total_bytes":1024,"files_done":50,"bytes_done":512}
not valid json
{"message_type":"summary","snapshot_id":"valid","files_new":5,"bytes_added":1000,"total_files":50,"total_bytes":5000}
JSON;

        $summary = ResticJsonParser::parseResticSummary($rawOutput);

        $this->assertNotNull($summary);
        $this->assertEquals('valid', $summary['snapshot_id']);
    }

    /**
     * Pins the verified restic backup --json summary wire key names.
     *
     * Verified against restic/restic (upstream internal/ui/backup/json.go, tag v0.17.0):
     *   File: internal/ui/backup/json.go (summaryOutput struct)
     *   Tag: v0.17.0
     *   SUMMARY wire keys → manifest fields:
     *   - data_added → manifest.snapshot.bytes_added
     *   - total_files_processed → manifest.snapshot.total_files
     *   - total_bytes_processed → manifest.snapshot.total_bytes
     *   - snapshot_id → manifest.snapshot.snapshot_id
     *   - files_new → manifest.snapshot.files_new
     *
     * STATUS wire keys (bytes_done, files_done) are NOT in the summary;
     * they appear on individual status lines only.
     */
    public function test_parse_restic_summary_pins_verified_wire_keys(): void
    {
        $rawOutput = <<<'JSON'
{"message_type":"summary","snapshot_id":"abc123","files_new":5,"data_added":1024,"total_files_processed":15,"total_bytes_processed":2048}
JSON;

        $summary = ResticJsonParser::parseResticSummary($rawOutput);

        $this->assertNotNull($summary);
        $this->assertEquals('abc123', $summary['snapshot_id']);
        $this->assertEquals(5, $summary['files_new']);
        $this->assertEquals(1024, $summary['bytes_added']);
        $this->assertEquals(15, $summary['total_files']);
        $this->assertEquals(2048, $summary['total_bytes']);
    }

    public function test_parse_container_state_running(): void
    {
        $rawOutput = '{"Running":true,"ExitCode":0,"Status":"running"}';

        $state = ResticJsonParser::parseContainerState($rawOutput);

        $this->assertTrue($state['running']);
        $this->assertEquals(0, $state['exit_code']);
    }

    public function test_parse_container_state_stopped(): void
    {
        $rawOutput = '{"Running":false,"ExitCode":0,"Status":"exited"}';

        $state = ResticJsonParser::parseContainerState($rawOutput);

        $this->assertFalse($state['running']);
        $this->assertEquals(0, $state['exit_code']);
    }

    public function test_parse_container_state_failed(): void
    {
        $rawOutput = '{"Running":false,"ExitCode":1,"Status":"exited"}';

        $state = ResticJsonParser::parseContainerState($rawOutput);

        $this->assertFalse($state['running']);
        $this->assertEquals(1, $state['exit_code']);
    }

    public function test_parse_container_state_extended_returns_oom_killed(): void
    {
        $rawOutput = '{"Running":false,"ExitCode":137,"OOMKilled":true}';

        $state = ResticJsonParser::parseContainerStateExtended($rawOutput);

        $this->assertTrue($state['oom_killed']);
    }

    public function test_parse_container_state_extended_oom_killed_defaults_false(): void
    {
        $rawOutput = '{"Running":false,"ExitCode":0}';

        $state = ResticJsonParser::parseContainerStateExtended($rawOutput);

        $this->assertFalse($state['oom_killed']);
    }

    public function test_parse_container_state_invalid_json(): void
    {
        $state = ResticJsonParser::parseContainerState('not json');
        $this->assertFalse($state['running']);
        $this->assertNull($state['exit_code']);

        $state = ResticJsonParser::parseContainerState('');
        $this->assertFalse($state['running']);
        $this->assertNull($state['exit_code']);
    }

    public function test_tail_error_output_short(): void
    {
        $output = 'short error message';
        $result = ResticJsonParser::tailErrorOutput($output, 4);

        $this->assertEquals('short error message', $result);
    }

    public function test_tail_error_output_long(): void
    {
        $output = str_repeat('x', 5000);
        $result = ResticJsonParser::tailErrorOutput($output, 4);

        $this->assertEquals(4 * 1024 + 3, strlen($result)); // 4KB + '...'
        $this->assertStringStartsWith('...', $result);
        $this->assertStringEndsWith(substr($output, -4096), $result);
    }

    /**
     * A tail stored BEFORE the SshConnection redaction seam existed still gets
     * scrubbed here: manifest['error'] is surfaced in email and UI, so a
     * re-displayed tail must not carry the credential (ADR 0001 decision 4).
     */
    public function test_tail_error_output_scrubs_credentials(): void
    {
        $output = "Fatal: unable to open config file\n"
            .'SSH command timed out: docker run -d --name stratum-restic-1-2'
            ." -e RESTIC_PASSWORD='hunter2' -e AWS_SECRET_ACCESS_KEY='shhh'"
            ." restic/restic backup --json /srv/data\n";

        $result = ResticJsonParser::tailErrorOutput($output, 4);

        $this->assertStringNotContainsString('hunter2', $result);
        $this->assertStringNotContainsString('shhh', $result);
        $this->assertStringContainsString('-e RESTIC_PASSWORD=***', $result);
        $this->assertStringContainsString('-e AWS_SECRET_ACCESS_KEY=***', $result);
        $this->assertStringContainsString('restic/restic backup --json /srv/data', $result);
    }

    public function test_tail_error_output_scrubs_password_flag(): void
    {
        $result = ResticJsonParser::tailErrorOutput('restic --password s3cret backup failed');

        $this->assertStringNotContainsString('s3cret', $result);
        $this->assertStringContainsString('--password=***', $result);
    }

    /**
     * Redaction runs BEFORE the 4KB cut, so a credential can never be sliced in
     * half by the truncation and left half-visible in the stored tail.
     */
    public function test_tail_error_output_scrubs_a_credential_in_a_long_output(): void
    {
        $output = str_repeat('x', 5000)
            ."\ndocker run -d --name stratum-restic-1-2"
            ." -e RESTIC_PASSWORD='hunter2' restic/restic backup --json /srv/data";

        $result = ResticJsonParser::tailErrorOutput($output, 4);

        $this->assertStringNotContainsString('hunter2', $result);
        $this->assertStringContainsString('-e RESTIC_PASSWORD=***', $result);
        $this->assertStringContainsString('restic/restic backup --json /srv/data', $result);
    }

    public function test_failure_reason_leads_with_reason_line_outside_tail_window(): void
    {
        $errorLine = 'Fatal: unable to write to /target: no space left on device';
        $statusLine = '{"message_type":"status","percent_done":0.5,"bytes_done":512,"total_bytes":1024,"files_done":1,"total_files":2}';

        $lines = [$errorLine];
        // Enough status lines to push the error line outside a 4 KB tail window.
        for ($i = 0; $i < 200; $i++) {
            $lines[] = $statusLine.str_repeat('x', 20);
        }
        $output = implode("\n", $lines);

        $result = ResticJsonParser::failureReason($output);

        $this->assertStringStartsWith($errorLine, $result);

        // The redacted raw tail is still present as evidence.
        $this->assertStringContainsString('...', $result);
    }

    public function test_failure_reason_no_non_status_lines(): void
    {
        $statusLine = '{"message_type":"status","percent_done":0.5,"bytes_done":512,"total_bytes":1024,"files_done":1,"total_files":2}';
        $output = implode("\n", array_fill(0, 10, $statusLine));

        $result = ResticJsonParser::failureReason($output);

        $this->assertStringStartsWith('restic exited without an error message (output was status lines only)', $result);
    }

    public function test_failure_reason_redacts_credentials_in_reason(): void
    {
        $errorLine = "Fatal: backup failed -e RESTIC_PASSWORD='hunter2'";
        $statusLine = '{"message_type":"status","percent_done":0.5}';
        $output = $errorLine."\n".implode("\n", array_fill(0, 5, $statusLine));

        $result = ResticJsonParser::failureReason($output);

        $this->assertStringStartsWith('Fatal: backup failed', $result);
        $this->assertStringNotContainsString('hunter2', $result);
    }

    public function test_parse_forget_output_from_real_restic_json_document(): void
    {
        // restic forget --json prints a SINGLE JSON document (array of
        // ForgetGroup objects), not a line stream.
        $rawOutput = <<<'JSON'
[{"tags":["daily"],"host":"web01","paths":["/data"],"keep":[{"time":"2026-09-09T02:00:00Z","tree":"abcd","paths":["/data"],"hostname":"web01","id":"1111111111111111111111111111111111111111111111111111111111111111","short_id":"11111111"}],"remove":[{"time":"2026-09-01T02:00:00Z","tree":"efgh","paths":["/data"],"hostname":"web01","id":"2222222222222222222222222222222222222222222222222222222222222222","short_id":"22222222"},{"time":"2026-08-25T02:00:00Z","tree":"ijkl","paths":["/data"],"hostname":"web01","id":"3333333333333333333333333333333333333333333333333333333333333333","short_id":"33333333"}]}]
JSON;

        $pruned = ResticJsonParser::parseForgetOutput($rawOutput);

        $this->assertSame([
            '2222222222222222222222222222222222222222222222222222222222222222',
            '3333333333333333333333333333333333333333333333333333333333333333',
        ], $pruned);
    }

    public function test_parse_forget_output_ignores_prune_progress_appended_after(): void
    {
        // With --prune, the forget document is followed by mixed text/JSON lines.
        $rawOutput = <<<'RAW'
[{"tags":[],"host":"web01","paths":["/data"],"keep":[],"remove":[{"time":"2026-08-10T02:00:00Z","tree":"mnop","paths":["/data"],"hostname":"web01","id":"4444444444444444444444444444444444444444444444444444444444444444","short_id":"44444444"}]}]
processing 2 snapshots
"count": 0
{"message_type":"prune_started"} not-a-real-json-line
removed 1 snapshots
RAW;

        $pruned = ResticJsonParser::parseForgetOutput($rawOutput);

        $this->assertSame([
            '4444444444444444444444444444444444444444444444444444444444444444',
        ], $pruned);
    }

    public function test_parse_forget_output_empty_when_no_removals(): void
    {
        $rawOutput = '[{"tags":[],"host":"web01","paths":["/data"],"keep":[{"id":"5555555555555555555555555555555555555555555555555555555555555555"}],"remove":[]}]';

        $this->assertSame([], ResticJsonParser::parseForgetOutput($rawOutput));
    }

    public function test_parse_forget_output_empty_for_garbage(): void
    {
        $this->assertSame([], ResticJsonParser::parseForgetOutput(''));
        $this->assertSame([], ResticJsonParser::parseForgetOutput('not json'));
        $this->assertSame([], ResticJsonParser::parseForgetOutput('[{"tags":[],"host":"web01","paths":["/data"],"keep":[{"id":"5555555555555555555555555555555555555555555555555555555555555555"}],"remove":[]}]'));
    }

    public function test_parse_forget_output_falls_back_to_short_id(): void
    {
        $rawOutput = '[{"tags":[],"host":"web01","paths":["/data"],"keep":[],"remove":[{"short_id":"66666666"}]}]';

        $this->assertSame(['66666666'], ResticJsonParser::parseForgetOutput($rawOutput));
    }

    public function test_parse_snapshot_paths_from_json_array(): void
    {
        // restic snapshots <id> --json prints a JSON ARRAY of snapshot
        // objects, each carrying its own `paths` array.
        $rawOutput = <<<'JSON'
[{"time":"2026-09-10T02:00:00Z","tree":"abcd","paths":["/srv/jellyfin","/srv/nzbget","/var/tmp/stratum/3/12/dumps"],"hostname":"home","id":"abc123","short_id":"abc123"}]
JSON;

        $paths = ResticJsonParser::parseSnapshotPaths($rawOutput);

        $this->assertSame([
            '/srv/jellyfin',
            '/srv/nzbget',
            '/var/tmp/stratum/3/12/dumps',
        ], $paths);
    }

    public function test_parse_snapshot_paths_multiple_snapshots_takes_first(): void
    {
        // Restore concerns only the requested snapshot (single-element array);
        // when multiple snapshots are present the first element wins.
        $rawOutput = <<<'JSON'
[{"paths":["/a","/b"]},{"paths":["/c"]}]
JSON;

        $this->assertSame(['/a', '/b'], ResticJsonParser::parseSnapshotPaths($rawOutput));
    }

    public function test_parse_snapshot_paths_returns_empty_for_garbage(): void
    {
        $this->assertSame([], ResticJsonParser::parseSnapshotPaths(''));
        $this->assertSame([], ResticJsonParser::parseSnapshotPaths('not json'));
        $this->assertSame([], ResticJsonParser::parseSnapshotPaths('[]'));
        $this->assertSame([], ResticJsonParser::parseSnapshotPaths('[{"id":"abc"}]'));
        $this->assertSame([], ResticJsonParser::parseSnapshotPaths('{"message_type":"snapshot"}'));
    }

    public function test_parse_snapshot_paths_strips_empty_entries(): void
    {
        $rawOutput = '[{"paths":["/a","","/b"]}]';

        $this->assertSame(['/a', '/b'], ResticJsonParser::parseSnapshotPaths($rawOutput));
    }

    /**
     * Tests for parseSnapshotStats (restic stats --mode raw-data --json)
     *
     * restic stats --mode raw-data --json prints a SINGLE JSON object with:
     *   - total_size (packed size in repo, what we store as stored_bytes)
     *   - total_uncompressed_size
     *   - compression_ratio
     *   - compression_progress
     *   - compression_space_saving
     *   - total_blob_count
     *   - snapshots_count
     *
     * Verified against restic/restic:0.19.1 live probe:
     *   {"total_size":525,"total_uncompressed_size":767,"compression_ratio":1.460952380952381,"compression_progress":100,"compression_space_saving":31.551499348109513,"total_blob_count":3,"snapshots_count":1}
     */
    public function test_parse_snapshot_stats_returns_total_size_as_int(): void
    {
        // Exact JSON from live probe with restic/restic:0.19.1
        $rawOutput = '{"total_size":525,"total_uncompressed_size":767,"compression_ratio":1.460952380952381,"compression_progress":100,"compression_space_saving":31.551499348109513,"total_blob_count":3,"snapshots_count":1}';

        $result = ResticJsonParser::parseSnapshotStats($rawOutput);

        $this->assertSame(525, $result);
    }

    public function test_parse_snapshot_stats_returns_total_size_as_float(): void
    {
        $rawOutput = '{"total_size":525.7,"total_uncompressed_size":767}';

        $result = ResticJsonParser::parseSnapshotStats($rawOutput);

        $this->assertSame(525, $result); // Cast to int
    }

    public function test_parse_snapshot_stats_returns_total_size_as_numeric_string(): void
    {
        $rawOutput = '{"total_size":"525","total_uncompressed_size":767}';

        $result = ResticJsonParser::parseSnapshotStats($rawOutput);

        $this->assertSame(525, $result);
    }

    public function test_parse_snapshot_stats_returns_null_for_missing_total_size(): void
    {
        $rawOutput = '{"total_uncompressed_size":767,"compression_ratio":1.5}';

        $this->assertNull(ResticJsonParser::parseSnapshotStats($rawOutput));
    }

    public function test_parse_snapshot_stats_returns_null_for_garbage(): void
    {
        $this->assertNull(ResticJsonParser::parseSnapshotStats(''));
        $this->assertNull(ResticJsonParser::parseSnapshotStats('not json'));
        $this->assertNull(ResticJsonParser::parseSnapshotStats('[]'));
        $this->assertNull(ResticJsonParser::parseSnapshotStats('{"total_size":null}'));
        $this->assertNull(ResticJsonParser::parseSnapshotStats('{"total_size":"abc"}'));
    }
}
