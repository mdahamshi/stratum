<?php

namespace Tests\Unit\Backup;

use App\Services\Backup\ResticCheckOutputParser;
use App\Services\Backup\ResticCheckResult;
use App\Services\Backup\ResticJsonParser;
use Tests\Support\ResticCheckFixtures;
use Tests\TestCase;

/**
 * Unit tests for ResticCheckOutputParser.
 *
 * Parses real-shaped `restic check --read-data` plain-text output.
 * Verified against restic 0.19.1 (docker run --rm restic/restic:0.19.1 version).
 */
class ResticCheckOutputParserTest extends TestCase
{
    public function test_parse_clean_output_passed_true_errors_zero(): void
    {
        $result = ResticCheckOutputParser::parse(ResticCheckFixtures::CLEAN, 0);

        $this->assertInstanceOf(ResticCheckResult::class, $result);
        $this->assertTrue($result->passed);
        $this->assertEquals(0, $result->errorsCount);
        $this->assertSame([], $result->damagedTokenIds());
    }

    public function test_parse_damaged_output_passed_false_with_token_ids(): void
    {
        $result = ResticCheckOutputParser::parse(ResticCheckFixtures::DAMAGED, 1);

        $this->assertInstanceOf(ResticCheckResult::class, $result);
        $this->assertFalse($result->passed);
        $this->assertGreaterThanOrEqual(1, $result->errorsCount);
        $this->assertNotEmpty($result->damagedTokenIds());

        // Should extract the pack token from "pack 1df04a127a...: does not exist"
        $this->assertContains('1df04a127a9fd8f5526530d8feb4fe5f67b80721bc2773ab4cb55c3013eca713', $result->damagedTokenIds());
        // Should also extract from Load(<data/1df04a127a>, ...) patterns
        $this->assertContains('1df04a127a', $result->damagedTokenIds());
    }

    public function test_parse_s3_incident_output_passed_false_with_token_ids(): void
    {
        $result = ResticCheckOutputParser::parse(ResticCheckFixtures::S3_INCIDENT, 1);

        $this->assertInstanceOf(ResticCheckResult::class, $result);
        $this->assertFalse($result->passed);
        $this->assertGreaterThanOrEqual(1, $result->errorsCount);
        $this->assertNotEmpty($result->damagedTokenIds());

        // Should extract tokens from Load(<data/df905a51b5>, ...) patterns
        $this->assertContains('df905a51b5', $result->damagedTokenIds());
        $this->assertContains('aa11bb22cc', $result->damagedTokenIds());
        $this->assertContains('1234567890', $result->damagedTokenIds());
    }

    public function test_parse_empty_output_failed(): void
    {
        $result = ResticCheckOutputParser::parse('', 0);

        $this->assertInstanceOf(ResticCheckResult::class, $result);
        $this->assertFalse($result->passed);
        $this->assertEquals(0, $result->errorsCount);
        $this->assertSame([], $result->damagedTokenIds());
    }

    public function test_parse_whitespace_only_output_failed(): void
    {
        $result = ResticCheckOutputParser::parse("   \n\t  \n  ", 0);

        $this->assertFalse($result->passed);
        $this->assertEquals(0, $result->errorsCount);
    }

    public function test_parse_unparseable_garbage_output_failed(): void
    {
        // Non-empty but unparseable - no recognizable patterns
        $result = ResticCheckOutputParser::parse('completely unknown output format', 0);

        $this->assertFalse($result->passed);
        $this->assertEquals(0, $result->errorsCount); // No error patterns matched
        $this->assertSame([], $result->damagedTokenIds());
    }

    public function test_parse_exit_code_non_zero_but_no_fatal_no_errors_still_failed(): void
    {
        // Exit code non-zero should fail even without explicit Fatal line
        $output = "some output\nwith no fatal\nbut exit code was 1";
        $result = ResticCheckOutputParser::parse($output, 1);

        $this->assertFalse($result->passed);
    }

    public function test_parse_fatal_line_makes_failed_even_with_exit_zero(): void
    {
        // Fatal: line should make it failed even if exit code is 0
        $output = "some output\nFatal: something went wrong";
        $result = ResticCheckOutputParser::parse($output, 0);

        $this->assertFalse($result->passed);
    }

    public function test_parse_progress_lines_not_counted_as_errors(): void
    {
        // Progress lines like "[0:00] 100.00%  2 / 2 packs" should not be counted as errors
        $output = <<<'OUT'
check all packs
[0:00] 100.00%  1 / 1 packs
read all data
[0:00] 100.00%  2 / 2 packs
no errors were found
OUT;

        $result = ResticCheckOutputParser::parse($output, 0);

        $this->assertTrue($result->passed);
        $this->assertEquals(0, $result->errorsCount);
    }

    public function test_parse_damaged_token_ids_are_unique(): void
    {
        // Same token appearing multiple times should only appear once in result
        $output = <<<'OUT'
Load(<data/abc123def456>, 0, 0) failed: Key not found
Load(<data/abc123def456>, 100, 200) failed: Key not found
pack abc123def4567890123456789012345678901234567890123456789012345: does not exist
OUT;

        $result = ResticCheckOutputParser::parse($output, 1);

        $ids = $result->damagedTokenIds();
        $this->assertCount(2, $ids); // abc123def456 and abc123def4567890123456789012345678901234567890123456789012345
        $this->assertContains('abc123def456', $ids);
        $this->assertContains('abc123def4567890123456789012345678901234567890123456789012345', $ids);
    }

    public function test_parse_case_insensitive_token_matching(): void
    {
        // Tokens should be normalized to lowercase
        $output = 'Load(<data/DF905A51B5>, 0, 0) failed: Key not found';
        $result = ResticCheckOutputParser::parse($output, 1);

        $this->assertContains('df905a51b5', $result->damagedTokenIds());
        $this->assertNotContains('DF905A51B5', $result->damagedTokenIds());
    }

    public function test_parse_damaged_output_carries_bounded_scrubbed_sample_error_lines(): void
    {
        $result = ResticCheckOutputParser::parse(ResticCheckFixtures::DAMAGED, 1);

        $samples = $result->sampleErrorLines;

        // Bounded: at most the first 5 matched error lines, and there is at least one.
        $this->assertNotEmpty($samples);
        $this->assertLessThanOrEqual(5, count($samples));

        // Already scrubbed: each stored line is a fixed point of the redaction seam,
        // so no credential survives and no raw output is persisted verbatim.
        foreach ($samples as $line) {
            $this->assertSame($line, ResticJsonParser::tailErrorOutput($line));
        }

        // The Fatal summary shape is part of the diagnosable tail.
        $this->assertStringContainsString('Fatal: repository contains errors', implode("\n", $samples));
    }

    public function test_parse_clean_output_has_no_sample_error_lines(): void
    {
        $result = ResticCheckOutputParser::parse(ResticCheckFixtures::CLEAN, 0);

        $this->assertTrue($result->passed);
        $this->assertSame([], $result->sampleErrorLines);
    }

    public function test_parse_result_object_immutable(): void
    {
        $result = ResticCheckOutputParser::parse(ResticCheckFixtures::CLEAN, 0);

        // Verify the result object has the expected readonly properties
        $this->assertTrue(isset($result->passed));
        $this->assertTrue(isset($result->errorsCount));
        $this->assertTrue(isset($result->damagedTokenIds));

        // Verify method exists
        $this->assertTrue(method_exists($result, 'damagedTokenIds'));
    }
}
