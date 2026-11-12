<?php

use App\Services\Verification\ManifestComposeScope;
use Tests\TestCase;

uses(TestCase::class);

it('skips entry when project does not match', function (): void {
    $scoper = new ManifestComposeScope;
    $manifestComposeFiles = [
        [
            'project' => 'subject',
            'working_dir' => '/opt/subject',
            'files' => ['/opt/subject/docker-compose.yml'],
            'status' => 'ok',
        ],
        [
            'project' => 'foreign',
            'working_dir' => '/opt/foreign',
            'files' => ['/opt/foreign/docker-compose.yml'],
            'status' => 'ok',
        ],
    ];

    $result = $scoper->scope($manifestComposeFiles, 'subject', '/opt/subject');

    expect($result)->toHaveCount(1)
        ->and($result[0]['project'])->toBe('subject');
});

it('skips entry when working dir does not match and subject working dir is not empty', function (): void {
    $scoper = new ManifestComposeScope;
    $manifestComposeFiles = [
        [
            'project' => 'subject',
            'working_dir' => '/opt/subject',
            'files' => ['/opt/subject/docker-compose.yml'],
            'status' => 'ok',
        ],
        [
            'project' => 'subject',
            'working_dir' => '/opt/other',
            'files' => ['/opt/other/docker-compose.yml'],
            'status' => 'ok',
        ],
    ];

    $result = $scoper->scope($manifestComposeFiles, 'subject', '/opt/subject');

    expect($result)->toHaveCount(1)
        ->and($result[0]['working_dir'])->toBe('/opt/subject');
});

it('accepts all project entries when subject working dir is empty', function (): void {
    $scoper = new ManifestComposeScope;
    $manifestComposeFiles = [
        [
            'project' => 'subject',
            'working_dir' => '/opt/subject',
            'files' => ['/opt/subject/docker-compose.yml'],
            'status' => 'ok',
        ],
        [
            'project' => 'subject',
            'working_dir' => '/opt/other',
            'files' => ['/opt/other/docker-compose.yml'],
            'status' => 'ok',
        ],
    ];

    $result = $scoper->scope($manifestComposeFiles, 'subject', '');

    expect($result)->toHaveCount(2);
});

it('normalizes null and empty project/working_dir as equal in entries', function (): void {
    $scoper = new ManifestComposeScope;
    $manifestComposeFiles = [
        // Entry with project='subject', working_dir=null (normalized to '')
        [
            'project' => 'subject',
            'working_dir' => null,
            'files' => ['/opt/subject/docker-compose.yml'],
            'status' => 'ok',
        ],
        // Entry with project='subject', working_dir='' (empty string)
        [
            'project' => 'subject',
            'working_dir' => '',
            'files' => ['/opt/subject/docker-compose.yml'],
            'status' => 'ok',
        ],
        // Entry with project=null (normalized to ''), but subject is 'subject' - won't match
        [
            'project' => null,
            'working_dir' => '/opt/subject',
            'files' => ['/opt/subject/docker-compose.yml'],
            'status' => 'ok',
        ],
    ];

    // Subject working dir is '/opt/subject', so only entries with working_dir matching that will pass
    $result = $scoper->scope($manifestComposeFiles, 'subject', '/opt/subject');

    // First two entries have project='subject' but working_dir null/'' which don't match '/opt/subject'
    expect($result)->toHaveCount(0);

    // Now test with empty subject working dir - should accept all project entries regardless of entry working_dir
    $result2 = $scoper->scope($manifestComposeFiles, 'subject', '');

    expect($result2)->toHaveCount(2); // First two entries match project='subject', third has project=null
});

it('skips entries with status failed', function (): void {
    $scoper = new ManifestComposeScope;
    $manifestComposeFiles = [
        [
            'project' => 'subject',
            'working_dir' => '/opt/subject',
            'files' => ['/opt/subject/docker-compose.yml'],
            'status' => 'ok',
        ],
        [
            'project' => 'subject',
            'working_dir' => '/opt/subject',
            'files' => ['/opt/subject/docker-compose.yml'],
            'status' => 'failed',
        ],
    ];

    $result = $scoper->scope($manifestComposeFiles, 'subject', '/opt/subject');

    expect($result)->toHaveCount(1)
        ->and($result[0]['status'])->toBe('ok');
});

it('returns the first matching failed entry reason, skipping a matching non-failed entry', function (): void {
    $scoper = new ManifestComposeScope;
    $manifestComposeFiles = [
        [
            'project' => 'subject',
            'working_dir' => '/opt/subject',
            'files' => ['/opt/subject/docker-compose.yml'],
            'status' => 'ok',
        ],
        [
            'project' => 'subject',
            'working_dir' => '/opt/subject',
            'files' => ['/opt/subject/docker-compose.yml'],
            'status' => 'failed',
            'reason' => 'boom',
        ],
    ];

    $result = $scoper->failedCaptureReason($manifestComposeFiles, 'subject', '/opt/subject');

    expect($result)->toBe('boom');
});

it('returns null when the only matching failed entry has no usable reason', function (): void {
    $scoper = new ManifestComposeScope;

    $base = [
        'project' => 'subject',
        'working_dir' => '/opt/subject',
        'files' => [],
        'status' => 'failed',
    ];

    expect($scoper->failedCaptureReason([$base], 'subject', '/opt/subject'))->toBeNull();

    expect($scoper->failedCaptureReason([array_merge($base, ['reason' => 42])], 'subject', '/opt/subject'))->toBeNull();

    expect($scoper->failedCaptureReason([array_merge($base, ['reason' => ''])], 'subject', '/opt/subject'))->toBeNull();
});

it('mirrors scope working-dir semantics for failed entries', function (): void {
    $scoper = new ManifestComposeScope;

    $failedEntry = [
        'project' => 'subject',
        'working_dir' => '/opt/other',
        'files' => [],
        'status' => 'failed',
        'reason' => 'nope',
    ];

    expect($scoper->failedCaptureReason([$failedEntry], 'subject', ''))->toBe('nope');

    $nullWd = array_merge($failedEntry, ['working_dir' => null]);
    expect($scoper->failedCaptureReason([$nullWd], 'subject', '/opt/subject'))->toBeNull();

    $emptyWd = array_merge($failedEntry, ['working_dir' => '']);
    expect($scoper->failedCaptureReason([$emptyWd], 'subject', '/opt/subject'))->toBeNull();

    expect($scoper->failedCaptureReason([$failedEntry], 'subject', '/opt/subject'))->toBeNull();
});

it('returns the first matching failed entry reason among several', function (): void {
    $scoper = new ManifestComposeScope;
    $manifestComposeFiles = [
        [
            'project' => 'subject',
            'working_dir' => '/opt/subject',
            'files' => [],
            'status' => 'failed',
            'reason' => 'first',
        ],
        [
            'project' => 'subject',
            'working_dir' => '/opt/subject',
            'files' => [],
            'status' => 'failed',
            'reason' => 'second',
        ],
    ];

    $result = $scoper->failedCaptureReason($manifestComposeFiles, 'subject', '/opt/subject');

    expect($result)->toBe('first');
});
