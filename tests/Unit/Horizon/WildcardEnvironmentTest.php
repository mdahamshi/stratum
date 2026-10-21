<?php

use Illuminate\Support\Str;
use Laravel\Horizon\ProvisioningPlan;
use Tests\TestCase;

uses(TestCase::class);

beforeEach(function (): void {
    // Ensure Horizon config is loaded with our '*' environment
    config(['horizon' => require base_path('config/horizon.php')]);
});

it('has the wildcard environment key in config', function (): void {
    $environments = config('horizon.environments');

    expect($environments)->toHaveKey('*')
        ->and($environments['*'])->toHaveKeys([
            'supervisor-1', 'discovery', 'backup', 'restore', 'cleanup', 'verification',
        ]);
});

it('provisions the wildcard environment for unknown APP_ENV via ProvisioningPlan', function (): void {
    $plan = ProvisioningPlan::get('test-master');

    expect($plan->hasEnvironment('*'))->toBeTrue();
});

it('returns correct connection and queue for wildcard supervisor-1', function (): void {
    $plan = ProvisioningPlan::get('test-master');
    $options = $plan->optionsFor('*', 'supervisor-1');

    expect($options)->not->toBeNull()
        ->and($options->connection)->toBe('redis')
        ->and($options->queue)->toBe('default');
});

it('returns correct connection and queue for wildcard discovery supervisor', function (): void {
    $plan = ProvisioningPlan::get('test-master');
    $options = $plan->optionsFor('*', 'discovery');

    expect($options)->not->toBeNull()
        ->and($options->connection)->toBe('redis-long')
        ->and($options->queue)->toBe('discovery');
});

it('returns correct connection and queue for wildcard backup supervisor', function (): void {
    $plan = ProvisioningPlan::get('test-master');
    $options = $plan->optionsFor('*', 'backup');

    expect($options)->not->toBeNull()
        ->and($options->connection)->toBe('redis-long')
        ->and($options->queue)->toBe('backup');
});

it('returns correct connection and queue for wildcard restore supervisor', function (): void {
    $plan = ProvisioningPlan::get('test-master');
    $options = $plan->optionsFor('*', 'restore');

    expect($options)->not->toBeNull()
        ->and($options->connection)->toBe('redis-long')
        ->and($options->queue)->toBe('restore');
});

it('returns correct connection and queue for wildcard cleanup supervisor', function (): void {
    $plan = ProvisioningPlan::get('test-master');
    $options = $plan->optionsFor('*', 'cleanup');

    expect($options)->not->toBeNull()
        ->and($options->connection)->toBe('redis-long')
        ->and($options->queue)->toBe('cleanup');
});

it('returns correct connection and queue for wildcard verification supervisor', function (): void {
    $plan = ProvisioningPlan::get('test-master');
    $options = $plan->optionsFor('*', 'verification');

    expect($options)->not->toBeNull()
        ->and($options->connection)->toBe('redis-long')
        ->and($options->queue)->toBe('verification');
});

it('wildcard matches unknown environments like development, staging, testing', function (): void {
    $environments = config('horizon.environments');
    $unknownEnvs = ['development', 'staging', 'testing', 'ci', 'preview'];

    foreach ($unknownEnvs as $env) {
        $matched = collect($environments)->first(function ($_, $name) use ($env) {
            return Str::is($name, $env);
        });

        expect($matched)->not->toBeNull("environment '{$env}' should match a key")
            ->and(array_keys($matched)[0] ?? null)->toBe('supervisor-1', "first matched key for '{$env}' should be '*'");
    }
});

it('wildcard is the last key in environments so production and local match first', function (): void {
    $environments = config('horizon.environments');
    $keys = array_keys($environments);

    expect($keys)->toContain('production')
        ->and($keys)->toContain('local')
        ->and($keys)->toContain('*')
        ->and(end($keys))->toBe('*', "wildcard '*' must be the last key");
});

it('wildcard supervisors have correct local-like option values', function (): void {
    $plan = ProvisioningPlan::get('test-master');

    $supervisor1 = $plan->optionsFor('*', 'supervisor-1');
    expect($supervisor1->maxProcesses)->toBe(3)
        ->and($supervisor1->balance)->toBe('auto')
        ->and($supervisor1->autoScalingStrategy)->toBe('time')
        ->and($supervisor1->timeout)->toBe(60)
        ->and($supervisor1->maxTries)->toBe(1)
        ->and($supervisor1->memory)->toBe(128)
        ->and($supervisor1->nice)->toBe(0)
        ->and($supervisor1->maxTime)->toBe(0)
        ->and($supervisor1->maxJobs)->toBe(0);

    $discovery = $plan->optionsFor('*', 'discovery');
    expect($discovery->maxProcesses)->toBe(3)
        ->and($discovery->balance)->toBe('auto')
        ->and($discovery->autoScalingStrategy)->toBe('time')
        ->and($discovery->timeout)->toBe(7200)
        ->and($discovery->maxTries)->toBe(1)
        ->and($discovery->memory)->toBe(128)
        ->and($discovery->nice)->toBe(0)
        ->and($discovery->maxTime)->toBe(0)
        ->and($discovery->maxJobs)->toBe(0);

    $backup = $plan->optionsFor('*', 'backup');
    expect($backup->maxProcesses)->toBe(3)
        ->and($backup->timeout)->toBe(7200);

    $restore = $plan->optionsFor('*', 'restore');
    expect($restore->maxProcesses)->toBe(3)
        ->and($restore->timeout)->toBe(7200);

    $cleanup = $plan->optionsFor('*', 'cleanup');
    expect($cleanup->maxProcesses)->toBe(3)
        ->and($cleanup->timeout)->toBe(7200);

    $verification = $plan->optionsFor('*', 'verification');
    expect($verification->maxProcesses)->toBe(3)
        ->and($verification->timeout)->toBe(7200);
});
