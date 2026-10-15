<?php

use App\Providers\AppServiceProvider;
use App\Services\Restore\ControlPlaneResticBrowser;
use App\Services\Restore\ResticProcessRunner;
use App\Services\Restore\SnapshotBrowser;
use App\Services\Restore\SymfonyResticProcessRunner;
use App\Services\Restore\TargetHostResticBrowser;
use Illuminate\Foundation\Application;

uses()->group('restore');

it('binds SnapshotBrowser: control_plane resolves ControlPlaneResticBrowser', function (): void {
    $app = new Application;
    $app->singleton('config', function () {
        return new class
        {
            public function get(string $key, $default = null)
            {
                if ($key === 'restore.browse_runtime') {
                    return 'control_plane';
                }

                return $default;
            }
        };
    });
    $app->singleton(ResticProcessRunner::class, SymfonyResticProcessRunner::class);
    $app->instance('path', __DIR__.'/../../../');
    $app->instance('path.base', __DIR__.'/../../../');
    $app->instance('path.config', __DIR__.'/../../../config');

    $provider = new AppServiceProvider($app);
    $provider->register();

    $browser = $app->make(SnapshotBrowser::class);
    expect($browser)->toBeInstanceOf(ControlPlaneResticBrowser::class);
});

it('binds SnapshotBrowser: target resolves TargetHostResticBrowser', function (): void {
    $app = new Application;
    $app->singleton('config', function () {
        return new class
        {
            public function get(string $key, $default = null)
            {
                if ($key === 'restore.browse_runtime') {
                    return 'target';
                }

                return $default;
            }
        };
    });
    $app->singleton('App\Contracts\ServerExecutor', function () {
        return Mockery::mock('App\Contracts\ServerExecutor');
    });
    $app->instance('path', __DIR__.'/../../../');
    $app->instance('path.base', __DIR__.'/../../../');
    $app->instance('path.config', __DIR__.'/../../../config');

    $provider = new AppServiceProvider($app);
    $provider->register();

    $browser = $app->make(SnapshotBrowser::class);
    expect($browser)->toBeInstanceOf(TargetHostResticBrowser::class);
});

it('binds SnapshotBrowser: unknown value resolves ControlPlaneResticBrowser (fall-through)', function (): void {
    $app = new Application;
    $app->singleton('config', function () {
        return new class
        {
            public function get(string $key, $default = null)
            {
                if ($key === 'restore.browse_runtime') {
                    return 'unknown_junk_value';
                }

                return $default;
            }
        };
    });
    $app->singleton(ResticProcessRunner::class, SymfonyResticProcessRunner::class);
    $app->instance('path', __DIR__.'/../../../');
    $app->instance('path.base', __DIR__.'/../../../');
    $app->instance('path.config', __DIR__.'/../../../config');

    $provider = new AppServiceProvider($app);
    $provider->register();

    $browser = $app->make(SnapshotBrowser::class);
    expect($browser)->toBeInstanceOf(ControlPlaneResticBrowser::class);
});

it('binds SnapshotBrowser: empty string resolves ControlPlaneResticBrowser (fall-through)', function (): void {
    $app = new Application;
    $app->singleton('config', function () {
        return new class
        {
            public function get(string $key, $default = null)
            {
                if ($key === 'restore.browse_runtime') {
                    return '';
                }

                return $default;
            }
        };
    });
    $app->singleton(ResticProcessRunner::class, SymfonyResticProcessRunner::class);
    $app->instance('path', __DIR__.'/../../../');
    $app->instance('path.base', __DIR__.'/../../../');
    $app->instance('path.config', __DIR__.'/../../../config');

    $provider = new AppServiceProvider($app);
    $provider->register();

    $browser = $app->make(SnapshotBrowser::class);
    expect($browser)->toBeInstanceOf(ControlPlaneResticBrowser::class);
});
