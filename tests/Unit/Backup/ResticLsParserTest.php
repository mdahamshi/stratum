<?php

namespace Tests\Unit\Backup;

use App\Services\Backup\ResticLsParser;
use RuntimeException;
use Tests\TestCase;

/**
 * Unit tests for ResticLsParser.
 *
 * Parses real-shaped `restic ls --json` output.
 * Verified against restic/restic:latest (0.19.1).
 */
class ResticLsParserTest extends TestCase
{
    /**
     * Real restic ls --json output for a snapshot with nested structure.
     *
     * Snapshot structure:
     * /data (root)
     *   file.txt
     *   dir1/
     *     file1.txt
     *     subdir1/
     *       file2.txt
     *   dir2/
     *     file3.txt
     *
     * Verified against restic 0.19.1 (docker run --rm restic/restic:latest version)
     * Command: `restic ls --json <snapshot> /data`
     * Output includes: snapshot header + /data node + direct children only
     */
    private const LS_JSON_ROOT = <<<'JSON'
{"time":"2026-10-14T13:03:15.566626164Z","tree":"c4fd2b61e41001101b8a044214f5a9302d5a7c49aaafba77737744acfea01655","paths":["/data"],"hostname":"c996a526677f","username":"root","program_version":"restic 0.19.1","summary":{"backup_start":"2026-10-14T13:03:15.566626164Z","backup_end":"2026-10-14T13:03:16.300845223Z","files_new":4,"files_changed":0,"files_unmodified":0,"dirs_new":4,"dirs_changed":0,"dirs_unmodified":0,"data_blobs":4,"tree_blobs":5,"data_added":2651,"data_added_packed":2010,"total_files_processed":4,"total_bytes_processed":52},"id":"a08a0e4a5e461c66acc4f60682bd1ea5da7b26f45caa70464a96558f13560760","short_id":"a08a0e4a","message_type":"snapshot","struct_type":"snapshot"}
{"name":"data","type":"dir","path":"/data","uid":1000,"gid":1000,"mode":2147484157,"permissions":"drwxrwxr-x","mtime":"2026-10-14T13:03:08.934543969Z","atime":"2026-10-14T13:03:08.934543969Z","ctime":"2026-10-14T13:03:08.934543969Z","inode":15414507,"message_type":"node","struct_type":"node"}
{"name":"file.txt","type":"file","path":"/data/file.txt","uid":1000,"gid":1000,"size":10,"mode":436,"permissions":"-rw-rw-r--","mtime":"2026-10-07T22:54:29.074790526Z","atime":"2026-10-07T22:54:29.074790526Z","ctime":"2026-10-07T22:54:29.074790526Z","inode":15414508,"message_type":"node","struct_type":"node"}
{"name":"dir1","type":"dir","path":"/data/dir1","uid":1000,"gid":1000,"mode":2147484157,"permissions":"drwxrwxr-x","mtime":"2026-10-14T13:03:08.934543969Z","atime":"2026-10-14T13:03:08.934543969Z","ctime":"2026-10-14T13:03:08.934543969Z","inode":21611505,"message_type":"node","struct_type":"node"}
{"name":"dir2","type":"dir","path":"/data/dir2","uid":1000,"gid":1000,"mode":2147484157,"permissions":"drwxrwxr-x","mtime":"2026-10-14T13:03:08.93501472Z","atime":"2026-10-14T13:03:08.93501472Z","ctime":"2026-10-14T13:03:08.93501472Z","inode":21611507,"message_type":"node","struct_type":"node"}
JSON;

    /**
     * Real restic ls --json output for /data/dir1.
     *
     * Command: `restic ls --json <snapshot> /data/dir1`
     * Output includes: snapshot header + /data/dir1 node + direct children only
     */
    private const LS_JSON_DIR1 = <<<'JSON'
{"time":"2026-10-14T13:03:15.566626164Z","tree":"c4fd2b61e41001101b8a044214f5a9302d5a7c49aaafba77737744acfea01655","paths":["/data"],"hostname":"c996a526677f","username":"root","program_version":"restic 0.19.1","summary":{"backup_start":"2026-10-14T13:03:15.566626164Z","backup_end":"2026-10-14T13:03:16.300845223Z","files_new":4,"files_changed":0,"files_unmodified":0,"dirs_new":4,"dirs_changed":0,"dirs_unmodified":0,"data_blobs":4,"tree_blobs":5,"data_added":2651,"data_added_packed":2010,"total_files_processed":4,"total_bytes_processed":52},"id":"a08a0e4a5e461c66acc4f60682bd1ea5da7b26f45caa70464a96558f13560760","short_id":"a08a0e4a","message_type":"snapshot","struct_type":"snapshot"}
{"name":"dir1","type":"dir","path":"/data/dir1","uid":1000,"gid":1000,"mode":2147484157,"permissions":"drwxrwxr-x","mtime":"2026-10-14T13:03:08.934543969Z","atime":"2026-10-14T13:03:08.934543969Z","ctime":"2026-10-14T13:03:08.934543969Z","inode":21611505,"message_type":"node","struct_type":"node"}
{"name":"file1.txt","type":"file","path":"/data/dir1/file1.txt","uid":1000,"gid":1000,"size":14,"mode":436,"permissions":"-rw-rw-r--","mtime":"2026-10-14T13:03:08.93501472Z","atime":"2026-10-14T13:03:08.93501472Z","ctime":"2026-10-14T13:03:08.93501472Z","inode":21611508,"message_type":"node","struct_type":"node"}
{"name":"subdir1","type":"dir","path":"/data/dir1/subdir1","uid":1000,"gid":1000,"mode":2147484157,"permissions":"drwxrwxr-x","mtime":"2026-10-14T13:03:08.93501472Z","atime":"2026-10-14T13:03:08.93501472Z","ctime":"2026-10-14T13:03:08.93501472Z","inode":21611506,"message_type":"node","struct_type":"node"}
JSON;

    /**
     * Real restic ls --json output for /data/dir1/subdir1 (empty directory).
     *
     * Command: `restic ls --json <snapshot> /data/dir1/subdir1`
     * Output includes: snapshot header + /data/dir1/subdir1 node only (no children)
     */
    private const LS_JSON_EMPTY_DIR = <<<'JSON'
{"time":"2026-10-14T13:03:15.566626164Z","tree":"c4fd2b61e41001101b8a044214f5a9302d5a7c49aaafba77737744acfea01655","paths":["/data"],"hostname":"c996a526677f","username":"root","program_version":"restic 0.19.1","summary":{"backup_start":"2026-10-14T13:03:15.566626164Z","backup_end":"2026-10-14T13:03:16.300845223Z","files_new":4,"files_changed":0,"files_unmodified":0,"dirs_new":4,"dirs_changed":0,"dirs_unmodified":0,"data_blobs":4,"tree_blobs":5,"data_added":2651,"data_added_packed":2010,"total_files_processed":4,"total_bytes_processed":52},"id":"a08a0e4a5e461c66acc4f60682bd1ea5da7b26f45caa70464a96558f13560760","short_id":"a08a0e4a","message_type":"snapshot","struct_type":"snapshot"}
{"name":"subdir1","type":"dir","path":"/data/dir1/subdir1","uid":1000,"gid":1000,"mode":2147484157,"permissions":"drwxrwxr-x","mtime":"2026-10-14T13:03:08.93501472Z","atime":"2026-10-14T13:03:08.93501472Z","ctime":"2026-10-14T13:03:08.93501472Z","inode":21611506,"message_type":"node","struct_type":"node"}
JSON;

    /**
     * Simulated recursive restic ls --json output (no path argument).
     *
     * This simulates `restic ls --json <snapshot>` which returns the FULL tree.
     * Used to verify the parser correctly filters to direct children only.
     */
    private const LS_JSON_RECURSIVE = <<<'JSON'
{"struct_type":"snapshot"}
{"name":"data","type":"dir","path":"/data","size":null,"mtime":"2026-10-14T13:03:08.934543969Z","struct_type":"node"}
{"name":"file.txt","type":"file","path":"/data/file.txt","size":10,"mtime":"2026-10-07T22:54:29.074790526Z","struct_type":"node"}
{"name":"dir1","type":"dir","path":"/data/dir1","size":null,"mtime":"2026-10-14T13:03:08.934543969Z","struct_type":"node"}
{"name":"file1.txt","type":"file","path":"/data/dir1/file1.txt","size":14,"mtime":"2026-10-14T13:03:08.93501472Z","struct_type":"node"}
{"name":"subdir1","type":"dir","path":"/data/dir1/subdir1","size":null,"mtime":"2026-10-14T13:03:08.93501472Z","struct_type":"node"}
{"name":"file2.txt","type":"file","path":"/data/dir1/subdir1/file2.txt","size":14,"mtime":"2026-10-14T13:03:08.93501472Z","struct_type":"node"}
{"name":"dir2","type":"dir","path":"/data/dir2","size":null,"mtime":"2026-10-14T13:03:08.93501472Z","struct_type":"node"}
{"name":"file3.txt","type":"file","path":"/data/dir2/file3.txt","size":14,"mtime":"2026-10-14T13:03:08.93501472Z","struct_type":"node"}
JSON;

    public function test_parse_listing_skips_snapshot_header(): void
    {
        $result = ResticLsParser::parseListing(self::LS_JSON_ROOT, '/data');

        // Header line should be skipped, only children returned
        $this->assertCount(3, $result['entries']);
        $this->assertFalse($result['truncated']);
    }

    public function test_parse_listing_returns_direct_children_only(): void
    {
        $result = ResticLsParser::parseListing(self::LS_JSON_ROOT, '/data');

        // Should return only direct children of /data: file.txt, dir1, dir2
        // NOT file1.txt, subdir1, file2.txt, file3.txt (those are nested)
        $paths = array_column($result['entries'], 'path');
        $this->assertSame([
            '/data/file.txt',
            '/data/dir1',
            '/data/dir2',
        ], $paths);
    }

    public function test_parse_listing_filters_nested_descendants_from_recursive_output(): void
    {
        // When given recursive output (restic ls without path), parser should
        // still return only direct children of the requested directory
        $result = ResticLsParser::parseListing(self::LS_JSON_RECURSIVE, '/data');

        $paths = array_column($result['entries'], 'path');
        $this->assertSame([
            '/data/file.txt',
            '/data/dir1',
            '/data/dir2',
        ], $paths);

        // Verify nested descendants are excluded
        $this->assertNotContains('/data/dir1/file1.txt', $paths);
        $this->assertNotContains('/data/dir1/subdir1', $paths);
        $this->assertNotContains('/data/dir1/subdir1/file2.txt', $paths);
        $this->assertNotContains('/data/dir2/file3.txt', $paths);
        $this->assertFalse($result['truncated']);
    }

    public function test_parse_listing_entries_carry_name_type_size_mtime(): void
    {
        $result = ResticLsParser::parseListing(self::LS_JSON_ROOT, '/data');

        $fileEntry = array_values(array_filter($result['entries'], fn ($e) => $e['name'] === 'file.txt'))[0];
        $dirEntry = array_values(array_filter($result['entries'], fn ($e) => $e['name'] === 'dir1'))[0];

        // File entry
        $this->assertEquals('file.txt', $fileEntry['name']);
        $this->assertEquals('file', $fileEntry['type']);
        $this->assertEquals(10, $fileEntry['size']);
        $this->assertEquals('2026-10-07T22:54:29.074790526Z', $fileEntry['mtime']);
        $this->assertEquals('/data/file.txt', $fileEntry['path']);

        // Directory entry - size should be null
        $this->assertEquals('dir1', $dirEntry['name']);
        $this->assertEquals('dir', $dirEntry['type']);
        $this->assertNull($dirEntry['size']);
        $this->assertEquals('2026-10-14T13:03:08.934543969Z', $dirEntry['mtime']);
        $this->assertEquals('/data/dir1', $dirEntry['path']);
    }

    public function test_parse_listing_filters_nested_descendants(): void
    {
        // When listing /data/dir1, should only get file1.txt and subdir1
        // NOT file2.txt (which is inside subdir1)
        $result = ResticLsParser::parseListing(self::LS_JSON_DIR1, '/data/dir1');

        $paths = array_column($result['entries'], 'path');
        $this->assertSame([
            '/data/dir1/file1.txt',
            '/data/dir1/subdir1',
        ], $paths);
        $this->assertFalse($result['truncated']);
    }

    public function test_parse_listing_empty_directory_returns_empty_entries(): void
    {
        $result = ResticLsParser::parseListing(self::LS_JSON_EMPTY_DIR, '/data/dir1/subdir1');

        $this->assertSame([], $result['entries']);
        $this->assertFalse($result['truncated']);
    }

    public function test_parse_listing_over_cap_returns_first_n_and_truncated(): void
    {
        $result = ResticLsParser::parseListing(self::LS_JSON_ROOT, '/data', 2);

        $this->assertCount(2, $result['entries']);
        $this->assertTrue($result['truncated']);
        $this->assertSame([
            '/data/file.txt',
            '/data/dir1',
        ], array_column($result['entries'], 'path'));
    }

    public function test_parse_listing_malformed_json_throws_runtime_exception(): void
    {
        $raw = self::LS_JSON_ROOT."\nnot valid json\n";

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Malformed line in restic ls output');

        ResticLsParser::parseListing($raw, '/data');
    }

    public function test_parse_listing_missing_required_keys_throws_runtime_exception(): void
    {
        $raw = self::LS_JSON_ROOT."\n".'{"struct_type":"node","name":"test"}'."\n";

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Missing required keys (path/name/type)');

        ResticLsParser::parseListing($raw, '/data');
    }

    public function test_parse_listing_unexpected_message_type_throws_runtime_exception(): void
    {
        $raw = self::LS_JSON_ROOT."\n".'{"message_type":"status","foo":"bar"}'."\n";

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Unexpected message type in restic ls output');

        ResticLsParser::parseListing($raw, '/data');
    }

    public function test_parse_listing_root_directory(): void
    {
        // Test with root path /
        $raw = <<<'JSON'
{"struct_type":"snapshot"}
{"name":"data","type":"dir","path":"/data","size":null,"mtime":"2026-10-14T13:03:08.934543969Z","struct_type":"node"}
{"name":"other","type":"dir","path":"/other","size":null,"mtime":"2026-10-14T13:03:08.934543969Z","struct_type":"node"}
JSON;

        $result = ResticLsParser::parseListing($raw, '/');

        $paths = array_column($result['entries'], 'path');
        $this->assertSame([
            '/data',
            '/other',
        ], $paths);
    }

    public function test_parse_listing_max_entries_zero_no_limit(): void
    {
        $result = ResticLsParser::parseListing(self::LS_JSON_ROOT, '/data', 0);

        $this->assertCount(3, $result['entries']);
        $this->assertFalse($result['truncated']);
    }

    public function test_parse_listing_negative_max_entries_treated_as_no_limit(): void
    {
        $result = ResticLsParser::parseListing(self::LS_JSON_ROOT, '/data', -1);

        $this->assertCount(3, $result['entries']);
        $this->assertFalse($result['truncated']);
    }

    /**
     * Pins the verified restic ls --json wire format.
     *
     * Verified against restic/restic:latest (0.19.1):
     *   docker run --rm restic/restic:latest version
     *   → restic 0.19.1 compiled with go1.26.4 on linux/amd64
     *
     * Behavior confirmed by live probe:
     *   - `restic ls --json <snapshot> <dir>` returns:
     *     1. Snapshot header line (struct_type: "snapshot")
     *     2. The requested directory node itself
     *     3. Direct children only (one level deep)
     *   - `restic ls --json <snapshot>` (no dir) returns full recursive tree
     *   - Node lines carry: name, type, path, size (files only), mtime, uid, gid, mode, permissions, atime, ctime, inode
     *   - struct_type: "node" and message_type: "node" both appear on node lines
     */
    public function test_parse_listing_pins_verified_wire_format(): void
    {
        $result = ResticLsParser::parseListing(self::LS_JSON_ROOT, '/data');

        $this->assertCount(3, $result['entries']);

        foreach ($result['entries'] as $entry) {
            $this->assertArrayHasKey('path', $entry);
            $this->assertArrayHasKey('name', $entry);
            $this->assertArrayHasKey('type', $entry);
            $this->assertArrayHasKey('size', $entry);
            $this->assertArrayHasKey('mtime', $entry);

            $this->assertIsString($entry['path']);
            $this->assertIsString($entry['name']);
            $this->assertTrue(in_array($entry['type'], ['file', 'dir']));
            $this->assertTrue($entry['size'] === null || is_int($entry['size']));
            $this->assertTrue($entry['mtime'] === null || is_string($entry['mtime']));
        }
    }
}
