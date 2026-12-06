<?php

use App\Models\Application;
use App\Services\Verification\StackProjectResolver;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

it('wins with the first non-empty application compose_project and compose_working_dir', function (): void {
    $applications = collect([
        Application::factory()->make(['compose_project' => '', 'compose_working_dir' => '/srv/first']),
        Application::factory()->make(['compose_project' => 'my-app', 'compose_working_dir' => '/srv/my-app']),
    ]);

    $manifest = [
        ['project' => 'manifest-project', 'working_dir' => '/opt/manifest', 'files' => [], 'status' => 'ok'],
    ];

    expect((new StackProjectResolver)->resolve($applications, $manifest))
        ->toBe(['projectName' => 'my-app', 'workingDir' => '/srv/first']);
});

it('falls back to the first manifest project when applications lack compose_project', function (): void {
    $applications = collect([
        Application::factory()->make(['compose_project' => null, 'compose_working_dir' => null]),
        Application::factory()->make(['compose_project' => '', 'compose_working_dir' => '']),
    ]);

    $manifest = [
        ['project' => null, 'working_dir' => '/opt/null', 'files' => [], 'status' => 'ok'],
        ['project' => '', 'working_dir' => '/opt/empty', 'files' => [], 'status' => 'ok'],
        ['project' => 'unknown', 'working_dir' => '/opt/unknown-literal', 'files' => [], 'status' => 'ok'],
        ['project' => 'manifest-project', 'working_dir' => '/opt/manifest', 'files' => [], 'status' => 'ok'],
    ];

    expect((new StackProjectResolver)->resolve($applications, $manifest))
        ->toBe(['projectName' => 'manifest-project', 'workingDir' => '/opt/manifest']);
});

it('ignores a foreign project non-empty working dir once the subject project is known', function (): void {
    $applications = collect([
        Application::factory()->make(['compose_project' => 'subject-app', 'compose_working_dir' => '']),
    ]);

    $manifest = [
        ['project' => 'foreign', 'working_dir' => '/opt/foreign', 'files' => [], 'status' => 'ok'],
        ['project' => 'subject-app', 'working_dir' => '/opt/subject-app', 'files' => [], 'status' => 'ok'],
    ];

    expect((new StackProjectResolver)->resolve($applications, $manifest))
        ->toBe(['projectName' => 'subject-app', 'workingDir' => '/opt/subject-app']);
});

it('defaults to project with an empty working dir', function (): void {
    $applications = collect();

    $manifest = [
        ['project' => null, 'working_dir' => '/opt/foreign', 'files' => [], 'status' => 'ok'],
        ['project' => 'unknown', 'working_dir' => '/opt/also-foreign', 'files' => [], 'status' => 'ok'],
    ];

    expect((new StackProjectResolver)->resolve($applications, $manifest))
        ->toBe(['projectName' => 'project', 'workingDir' => '']);
});
