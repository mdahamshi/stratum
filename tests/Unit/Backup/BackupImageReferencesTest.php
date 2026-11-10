<?php

use App\Models\Application;
use App\Models\Backup;
use App\Models\Server;
use App\Services\Backup\BackupImageReferences;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

uses(TestCase::class);
uses(RefreshDatabase::class);

describe('BackupImageReferences', function () {
    beforeEach(function () {
        $this->server = Server::factory()->create();
        $this->app1 = Application::factory()->create([
            'server_id' => $this->server->id,
            'container_name' => 'myproject-app-1',
            'compose_project' => 'myproject',
            'compose_working_dir' => '/home/user/myproject',
            'compose_service' => 'app',
            'image' => 'nginx:latest',
            'image_digest' => null,
        ]);
        $this->app2 = Application::factory()->create([
            'server_id' => $this->server->id,
            'container_name' => 'myproject-db-1',
            'compose_project' => 'myproject',
            'compose_working_dir' => '/home/user/myproject',
            'compose_service' => 'db',
            'image' => 'postgres:16',
            'image_digest' => 'postgres@sha256:abc123',
        ]);
    });

    describe('capture()', function () {
        it('returns one entry per parsed container with seven keys and application_id when matched', function () {
            $containers = [
                [
                    'container_name' => 'myproject-app-1',
                    'image' => 'nginx:alpine',
                    'image_digest' => 'nginx@sha256:def456',
                    'compose_project' => 'myproject',
                    'compose_working_dir' => '/home/user/myproject',
                    'compose_service' => 'app',
                ],
                [
                    'container_name' => 'standalone-container',
                    'image' => 'redis:7',
                    'image_digest' => 'redis@sha256:ghi789',
                    'compose_project' => null,
                    'compose_working_dir' => null,
                    'compose_service' => null,
                ],
            ];

            $applications = collect([$this->app1, $this->app2]);
            $entries = BackupImageReferences::capture($containers, $applications);

            expect($entries)->toHaveCount(2);

            // First entry - matched by container_name
            expect($entries[0])->toBeArray()
                ->and($entries[0]['application_id'])->toBe($this->app1->id)
                ->and($entries[0]['container_name'])->toBe('myproject-app-1')
                ->and($entries[0]['compose_project'])->toBe('myproject')
                ->and($entries[0]['compose_working_dir'])->toBe('/home/user/myproject')
                ->and($entries[0]['compose_service'])->toBe('app')
                ->and($entries[0]['image'])->toBe('nginx:alpine')
                ->and($entries[0]['image_digest'])->toBe('nginx@sha256:def456');

            // Second entry - no match
            expect($entries[1])->toBeArray()
                ->and($entries[1]['application_id'])->toBeNull()
                ->and($entries[1]['container_name'])->toBe('standalone-container')
                ->and($entries[1]['compose_project'])->toBeNull()
                ->and($entries[1]['compose_working_dir'])->toBeNull()
                ->and($entries[1]['compose_service'])->toBeNull()
                ->and($entries[1]['image'])->toBe('redis:7')
                ->and($entries[1]['image_digest'])->toBe('redis@sha256:ghi789');
        });

        it('handles empty containers array', function () {
            $entries = BackupImageReferences::capture([], collect([]));
            expect($entries)->toBe([]);
        });
    });

    describe('fromBackup()', function () {
        it('creates instance from backup manifest images', function () {
            $backup = Backup::factory()->create([
                'manifest' => [
                    'images' => [
                        [
                            'application_id' => $this->app1->id,
                            'container_name' => 'myproject-app-1',
                            'compose_project' => 'myproject',
                            'compose_working_dir' => '/home/user/myproject',
                            'compose_service' => 'app',
                            'image' => 'nginx:alpine',
                            'image_digest' => 'nginx@sha256:def456',
                        ],
                        [
                            'application_id' => null,
                            'container_name' => 'standalone',
                            'compose_project' => null,
                            'compose_working_dir' => null,
                            'compose_service' => null,
                            'image' => 'redis:7',
                            'image_digest' => 'redis@sha256:ghi789',
                        ],
                    ],
                ],
            ]);

            $refs = BackupImageReferences::fromBackup($backup);
            expect($refs)->toBeInstanceOf(BackupImageReferences::class);
        });

        it('handles backup without images in manifest', function () {
            $backup = Backup::factory()->create(['manifest' => []]);

            $refs = BackupImageReferences::fromBackup($backup);
            expect($refs)->toBeInstanceOf(BackupImageReferences::class);
        });
    });

    describe('referenceFor()', function () {
        it('manifest digest wins over different Application digest', function () {
            $backup = Backup::factory()->create([
                'manifest' => [
                    'images' => [
                        [
                            'application_id' => $this->app1->id,
                            'container_name' => 'myproject-app-1',
                            'compose_project' => 'myproject',
                            'compose_working_dir' => '/home/user/myproject',
                            'compose_service' => 'app',
                            'image' => 'nginx:alpine',
                            'image_digest' => 'nginx@sha256:manifest-digest',
                        ],
                    ],
                ],
            ]);

            $refs = BackupImageReferences::fromBackup($backup);
            $result = $refs->referenceFor($this->app1);

            // App has image_digest 'postgres@sha256:abc123' but manifest has 'nginx@sha256:manifest-digest'
            // Manifest digest should win
            expect($result)->toBe('nginx@sha256:manifest-digest');
        });

        it('falls back to Application image_digest when no manifest entry', function () {
            // No manifest images
            $backup = Backup::factory()->create(['manifest' => ['images' => []]]);

            $refs = BackupImageReferences::fromBackup($backup);
            $result = $refs->referenceFor($this->app2);

            // app2 has image_digest 'postgres@sha256:abc123'
            expect($result)->toBe('postgres@sha256:abc123');
        });

        it('falls back to Application image when no manifest entry and no Application digest', function () {
            // Create an app without image_digest
            $app = Application::factory()->create([
                'server_id' => $this->server->id,
                'container_name' => 'test-no-digest',
                'image' => 'mysql:8.0',
                'image_digest' => null,
            ]);

            $backup = Backup::factory()->create(['manifest' => ['images' => []]]);

            $refs = BackupImageReferences::fromBackup($backup);
            $result = $refs->referenceFor($app);

            expect($result)->toBe('mysql:8.0');
        });

        it('falls back to manifest image when no manifest digest and no Application image_digest', function () {
            $backup = Backup::factory()->create([
                'manifest' => [
                    'images' => [
                        [
                            'application_id' => $this->app1->id,
                            'container_name' => 'myproject-app-1',
                            'compose_project' => 'myproject',
                            'compose_working_dir' => '/home/user/myproject',
                            'compose_service' => 'app',
                            'image' => 'nginx:alpine',
                            'image_digest' => null,
                        ],
                    ],
                ],
            ]);

            // app1 has image_digest = null, but manifest has image
            $refs = BackupImageReferences::fromBackup($backup);
            $result = $refs->referenceFor($this->app1);

            expect($result)->toBe('nginx:alpine');
        });

        it('resolves by container_name when no application_id match', function () {
            $backup = Backup::factory()->create([
                'manifest' => [
                    'images' => [
                        [
                            'application_id' => null,
                            'container_name' => 'myproject-app-1',
                            'compose_project' => 'myproject',
                            'compose_working_dir' => '/home/user/myproject',
                            'compose_service' => 'app',
                            'image' => 'nginx:alpine',
                            'image_digest' => 'nginx@sha256:from-container-name',
                        ],
                    ],
                ],
            ]);

            $refs = BackupImageReferences::fromBackup($backup);
            $result = $refs->referenceFor($this->app1);

            // Should match by container_name since application_id is null in manifest
            expect($result)->toBe('nginx@sha256:from-container-name');
        });

        it('resolves by compose_project + compose_working_dir + compose_service when no container_name match', function () {
            // Create an app that matches by compose fields but not container_name
            $app = Application::factory()->create([
                'server_id' => $this->server->id,
                'container_name' => 'different-container-name',
                'compose_project' => 'myproject',
                'compose_working_dir' => '/home/user/myproject',
                'compose_service' => 'app',
                'image' => 'mysql:8.0',
                'image_digest' => null,
            ]);

            $backup = Backup::factory()->create([
                'manifest' => [
                    'images' => [
                        [
                            'application_id' => null,
                            'container_name' => 'myproject-app-1',
                            'compose_project' => 'myproject',
                            'compose_working_dir' => '/home/user/myproject',
                            'compose_service' => 'app',
                            'image' => 'nginx:alpine',
                            'image_digest' => 'nginx@sha256:from-compose',
                        ],
                    ],
                ],
            ]);

            $refs = BackupImageReferences::fromBackup($backup);
            $result = $refs->referenceFor($app);

            // Should match by compose_project + compose_working_dir + compose_service
            expect($result)->toBe('nginx@sha256:from-compose');
        });

        it('resolves by compose_service alone as last resort', function () {
            $app = Application::factory()->create([
                'server_id' => $this->server->id,
                'container_name' => 'different-container-name',
                'compose_project' => 'different-project',
                'compose_working_dir' => '/different/path',
                'compose_service' => 'app',
                'image' => 'mysql:8.0',
                'image_digest' => null,
            ]);

            $backup = Backup::factory()->create([
                'manifest' => [
                    'images' => [
                        [
                            'application_id' => null,
                            'container_name' => 'myproject-app-1',
                            'compose_project' => 'different-project',
                            'compose_working_dir' => '/different/path',
                            'compose_service' => 'app',
                            'image' => 'nginx:alpine',
                            'image_digest' => 'nginx@sha256:from-service',
                        ],
                    ],
                ],
            ]);

            $refs = BackupImageReferences::fromBackup($backup);
            $result = $refs->referenceFor($app);

            // Should match by compose_service only
            expect($result)->toBe('nginx@sha256:from-service');
        });

        it('returns empty string when no match found', function () {
            $app = Application::factory()->create([
                'server_id' => $this->server->id,
                'container_name' => 'unmatched',
                'compose_project' => 'unmatched',
                'compose_working_dir' => '/unmatched',
                'compose_service' => 'unmatched',
                'image' => null,
                'image_digest' => null,
            ]);

            $backup = Backup::factory()->create(['manifest' => ['images' => []]]);

            $refs = BackupImageReferences::fromBackup($backup);
            $result = $refs->referenceFor($app);

            expect($result)->toBe('');
        });
    });

    describe('serviceDigests()', function () {
        it('returns compose_service => digest for entries matching project/working dir', function () {
            $backup = Backup::factory()->create([
                'manifest' => [
                    'images' => [
                        [
                            'application_id' => $this->app1->id,
                            'container_name' => 'myproject-app-1',
                            'compose_project' => 'myproject',
                            'compose_working_dir' => '/home/user/myproject',
                            'compose_service' => 'app',
                            'image' => 'nginx:alpine',
                            'image_digest' => 'nginx@sha256:app-digest',
                        ],
                        [
                            'application_id' => $this->app2->id,
                            'container_name' => 'myproject-db-1',
                            'compose_project' => 'myproject',
                            'compose_working_dir' => '/home/user/myproject',
                            'compose_service' => 'db',
                            'image' => 'postgres:16',
                            'image_digest' => 'postgres@sha256:db-digest',
                        ],
                        [
                            'application_id' => null,
                            'container_name' => 'other-project-web-1',
                            'compose_project' => 'other-project',
                            'compose_working_dir' => '/home/user/other',
                            'compose_service' => 'web',
                            'image' => 'nginx:latest',
                            'image_digest' => 'nginx@sha256:other-digest',
                        ],
                    ],
                ],
            ]);

            $refs = BackupImageReferences::fromBackup($backup);
            $result = $refs->serviceDigests('myproject', '/home/user/myproject');

            expect($result)->toBeArray()
                ->and($result)->toHaveCount(2)
                ->and($result['app'])->toBe('nginx@sha256:app-digest')
                ->and($result['db'])->toBe('postgres@sha256:db-digest');
        });

        it('skips entries with empty/null digests', function () {
            $backup = Backup::factory()->create([
                'manifest' => [
                    'images' => [
                        [
                            'application_id' => $this->app1->id,
                            'container_name' => 'myproject-app-1',
                            'compose_project' => 'myproject',
                            'compose_working_dir' => '/home/user/myproject',
                            'compose_service' => 'app',
                            'image' => 'nginx:alpine',
                            'image_digest' => 'nginx@sha256:app-digest',
                        ],
                        [
                            'application_id' => $this->app2->id,
                            'container_name' => 'myproject-db-1',
                            'compose_project' => 'myproject',
                            'compose_working_dir' => '/home/user/myproject',
                            'compose_service' => 'db',
                            'image' => 'postgres:16',
                            'image_digest' => null,
                        ],
                        [
                            'application_id' => null,
                            'container_name' => 'myproject-cache-1',
                            'compose_project' => 'myproject',
                            'compose_working_dir' => '/home/user/myproject',
                            'compose_service' => 'cache',
                            'image' => 'redis:7',
                            'image_digest' => '',
                        ],
                    ],
                ],
            ]);

            $refs = BackupImageReferences::fromBackup($backup);
            $result = $refs->serviceDigests('myproject', '/home/user/myproject');

            expect($result)->toBeArray()
                ->and($result)->toHaveCount(1)
                ->and($result['app'])->toBe('nginx@sha256:app-digest');
        });

        it('returns empty array when no matching project/working dir', function () {
            $backup = Backup::factory()->create([
                'manifest' => [
                    'images' => [
                        [
                            'application_id' => null,
                            'container_name' => 'other-project-web-1',
                            'compose_project' => 'other-project',
                            'compose_working_dir' => '/home/user/other',
                            'compose_service' => 'web',
                            'image' => 'nginx:latest',
                            'image_digest' => 'nginx@sha256:other-digest',
                        ],
                    ],
                ],
            ]);

            $refs = BackupImageReferences::fromBackup($backup);
            $result = $refs->serviceDigests('myproject', '/home/user/myproject');

            expect($result)->toBe([]);
        });

        it('filters by project only when working dir is null', function () {
            $backup = Backup::factory()->create([
                'manifest' => [
                    'images' => [
                        [
                            'application_id' => null,
                            'container_name' => 'myproject-app-1',
                            'compose_project' => 'myproject',
                            'compose_working_dir' => null,
                            'compose_service' => 'app',
                            'image' => 'nginx:alpine',
                            'image_digest' => 'nginx@sha256:app-digest',
                        ],
                        [
                            'application_id' => null,
                            'container_name' => 'myproject-db-1',
                            'compose_project' => 'myproject',
                            'compose_working_dir' => '/home/user/myproject',
                            'compose_service' => 'db',
                            'image' => 'postgres:16',
                            'image_digest' => 'postgres@sha256:db-digest',
                        ],
                    ],
                ],
            ]);

            $refs = BackupImageReferences::fromBackup($backup);
            $result = $refs->serviceDigests('myproject', null);

            // Should match both since workingDir is null and both have project 'myproject'
            expect($result)->toBeArray()
                ->and($result)->toHaveCount(2);
        });
    });
});
