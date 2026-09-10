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
{"message_type":"starting","files_total":100,"bytes_total":1024}
{"message_type":"status","files_done":50,"bytes_done":512}
{"message_type":"summary","snapshot_id":"abc123def456","files_new":10,"bytes_added":2048,"total_files":110,"total_bytes":3072}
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
{"message_type":"summary","snapshot_id":"first","files_new":1,"bytes_added":100,"total_files":10,"total_bytes":1000}
{"message_type":"status","files_done":5}
{"message_type":"summary","snapshot_id":"second","files_new":2,"bytes_added":200,"total_files":12,"total_bytes":1200}
JSON;

        $summary = ResticJsonParser::parseResticSummary($rawOutput);

        $this->assertNotNull($summary);
        $this->assertEquals('second', $summary['snapshot_id']);
        $this->assertEquals(2, $summary['files_new']);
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
{"message_type":"starting"}
not valid json
{"message_type":"summary","snapshot_id":"valid","files_new":5,"bytes_added":1000,"total_files":50,"total_bytes":5000}
JSON;

        $summary = ResticJsonParser::parseResticSummary($rawOutput);

        $this->assertNotNull($summary);
        $this->assertEquals('valid', $summary['snapshot_id']);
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
}
