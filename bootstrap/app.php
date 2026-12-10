<?php

use App\Http\Middleware\DispatchLockoutEvent;
use App\Jobs\CleanupOldBackupsJob;
use App\Jobs\CollectStorageMeasurementsJob;
use App\Jobs\CreateBackupJob;
use App\Jobs\CreateIntegrityVerificationRunsJob;
use App\Jobs\CreateRestoreTestVerificationRunsJob;
use App\Jobs\RecordDailyMetricsJob;
use App\Jobs\SweepRestoreTreesJob;
use App\Jobs\SweepScratchRetentionJob;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Session\TokenMismatchException;
use Symfony\Component\HttpKernel\Exception\HttpException;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->alias([
            'dispatch.lockout' => DispatchLockoutEvent::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );

        $exceptions->render(function (TokenMismatchException|HttpException $e, Request $request) {
            // Laravel converts TokenMismatchException to a 419 HttpException
            // before renderables run, so both shapes are matched here.
            if ($e instanceof HttpException && $e->getStatusCode() !== 419) {
                return null;
            }

            if ($request->expectsJson() || $request->hasHeader('X-Livewire')) {
                return null;
            }

            return redirect()->route('login')->with(
                'status',
                __('Your session has expired. Please log in again.'),
            );
        });
    })
    ->withSchedule(function (Schedule $schedule): void {
        // Run every minute to check for due backup plans
        $schedule->job(new CreateBackupJob)->everyMinute()->withoutOverlapping();

        // Run hourly to check for due integrity verification runs
        $schedule->job(new CreateIntegrityVerificationRunsJob)->hourly();

        // Run hourly to collect storage measurements and evaluate alerts
        $schedule->job(new CollectStorageMeasurementsJob)->hourly();

        // Run daily at 04:00 to check for due restore test verification runs
        $schedule->job(new CreateRestoreTestVerificationRunsJob)->dailyAt('04:00');

        // Run daily at 05:00 to record daily metric snapshots
        $schedule->job(new RecordDailyMetricsJob)->dailyAt('05:00');

        // Run daily at 03:30 to clean up old backups per retention policy
        $schedule->job(new CleanupOldBackupsJob)->dailyAt('03:30')->withoutOverlapping();

        // Run daily at 03:45 to sweep expired restore target trees
        $schedule->job(new SweepRestoreTreesJob)->dailyAt('03:45');

        // Run daily at 03:50 to sweep expired scratch restore-test trees
        $schedule->job(new SweepScratchRetentionJob)->dailyAt('03:50');
    })->create();
