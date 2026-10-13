<?php

use App\Contracts\ServerExecutor;
use App\Services\StorageDiscoveryService;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

class StorageDiscoveryServiceUnitTest extends TestCase
{
    private StorageDiscoveryService $service;

    private ReflectionMethod $groupByLongestPrefixMethod;

    protected function setUp(): void
    {
        $this->service = new StorageDiscoveryService($this->createMock(ServerExecutor::class));
        $this->groupByLongestPrefixMethod = new ReflectionMethod(StorageDiscoveryService::class, 'groupByLongestPrefix');
        $this->groupByLongestPrefixMethod->setAccessible(true);
    }

    private function groupByLongestPrefix(array $hostPaths, array $items, callable $pathOf): array
    {
        return $this->groupByLongestPrefixMethod->invoke($this->service, $hostPaths, $items, $pathOf);
    }

    #[Test]
    public function group_by_longest_prefix_assigns_hits_to_longest_matching_prefix(): void
    {
        $hostPaths = [
            '/mnt/data',
            '/mnt/data/app',
            '/mnt/data/app/logs',
        ];

        $hits = [
            '/mnt/data/app/logs/error.log',
            '/mnt/data/app/config.php',
            '/mnt/data/other.txt',
        ];

        $result = $this->groupByLongestPrefix($hostPaths, $hits, fn (string $hit): string => $hit);

        $this->assertEquals([
            '/mnt/data' => ['/mnt/data/other.txt'],
            '/mnt/data/app' => ['/mnt/data/app/config.php'],
            '/mnt/data/app/logs' => ['/mnt/data/app/logs/error.log'],
        ], $result);
    }

    #[Test]
    public function group_by_longest_prefix_handles_multiple_hits_per_mount(): void
    {
        $hostPaths = [
            '/mnt/a',
            '/mnt/a/b',
        ];

        $hits = [
            '/mnt/a/b/file1.txt',
            '/mnt/a/b/file2.txt',
            '/mnt/a/b/sub/file3.txt',
            '/mnt/a/file4.txt',
        ];

        $result = $this->groupByLongestPrefix($hostPaths, $hits, fn (string $hit): string => $hit);

        $this->assertEquals([
            '/mnt/a' => ['/mnt/a/file4.txt'],
            '/mnt/a/b' => [
                '/mnt/a/b/file1.txt',
                '/mnt/a/b/file2.txt',
                '/mnt/a/b/sub/file3.txt',
            ],
        ], $result);
    }

    #[Test]
    public function group_by_longest_prefix_uniformly_seeds_all_host_paths_even_when_empty(): void
    {
        $hostPaths = [
            '/mnt/empty',
            '/mnt/with_hits',
        ];

        $hits = [
            '/mnt/with_hits/file.txt',
        ];

        $result = $this->groupByLongestPrefix($hostPaths, $hits, fn (string $hit): string => $hit);

        $this->assertArrayHasKey('/mnt/empty', $result);
        $this->assertArrayHasKey('/mnt/with_hits', $result);
        $this->assertEquals([], $result['/mnt/empty']);
        $this->assertEquals(['/mnt/with_hits/file.txt'], $result['/mnt/with_hits']);
    }

    #[Test]
    public function group_by_longest_prefix_works_with_record_items_using_path_of_callable(): void
    {
        $hostPaths = [
            '/mnt/data',
            '/mnt/data/app',
        ];

        $records = [
            ['path' => '/mnt/data/app/logs/error.log', 'modified_at' => 1000.0],
            ['path' => '/mnt/data/other.txt', 'modified_at' => 2000.0],
        ];

        $result = $this->groupByLongestPrefix($hostPaths, $records, fn (array $record): string => $record['path']);

        $this->assertEquals([
            '/mnt/data' => [['path' => '/mnt/data/other.txt', 'modified_at' => 2000.0]],
            '/mnt/data/app' => [['path' => '/mnt/data/app/logs/error.log', 'modified_at' => 1000.0]],
        ], $result);
    }

    #[Test]
    public function group_by_longest_prefix_uniformly_seeds_all_host_paths_for_records_even_when_empty(): void
    {
        $hostPaths = [
            '/mnt/empty',
            '/mnt/with_hits',
        ];

        $records = [
            ['path' => '/mnt/with_hits/file.txt', 'modified_at' => 1000.0],
        ];

        $result = $this->groupByLongestPrefix($hostPaths, $records, fn (array $record): string => $record['path']);

        $this->assertArrayHasKey('/mnt/empty', $result);
        $this->assertArrayHasKey('/mnt/with_hits', $result);
        $this->assertEquals([], $result['/mnt/empty']);
        $this->assertEquals(
            [['path' => '/mnt/with_hits/file.txt', 'modified_at' => 1000.0]],
            $result['/mnt/with_hits']
        );
    }

    #[Test]
    public function group_by_longest_prefix_drops_hits_with_no_matching_host_path(): void
    {
        $hostPaths = [
            '/mnt/data',
        ];

        $hits = [
            '/mnt/data/file.txt',
            '/other/path/file.txt',
        ];

        $result = $this->groupByLongestPrefix($hostPaths, $hits, fn (string $hit): string => $hit);

        $this->assertEquals([
            '/mnt/data' => ['/mnt/data/file.txt'],
        ], $result);
    }

    #[Test]
    public function group_by_longest_prefix_exact_match_counts_as_prefix(): void
    {
        $hostPaths = [
            '/mnt/data',
        ];

        $hits = [
            '/mnt/data',
            '/mnt/data/',
        ];

        $result = $this->groupByLongestPrefix($hostPaths, $hits, fn (string $hit): string => $hit);

        $this->assertEquals([
            '/mnt/data' => ['/mnt/data', '/mnt/data/'],
        ], $result);
    }

    #[Test]
    public function group_by_longest_prefix_handles_nested_mounts_correctly(): void
    {
        $hostPaths = [
            '/mnt/media',
            '/mnt/media/jellyfin',
            '/mnt/media/plex',
        ];

        $hits = [
            '/mnt/media/jellyfin/movie.mp4',
            '/mnt/media/plex/show/episode.mkv',
            '/mnt/media/other.txt',
        ];

        $result = $this->groupByLongestPrefix($hostPaths, $hits, fn (string $hit): string => $hit);

        $this->assertEquals([
            '/mnt/media' => ['/mnt/media/other.txt'],
            '/mnt/media/jellyfin' => ['/mnt/media/jellyfin/movie.mp4'],
            '/mnt/media/plex' => ['/mnt/media/plex/show/episode.mkv'],
        ], $result);
    }
}
