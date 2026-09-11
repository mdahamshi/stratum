<?php

use App\Jobs\CleanupOldBackupsJob;
use App\Jobs\CreateBackupJob;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        //
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );
    })
    ->withSchedule(function (Schedule $schedule): void {
        // Run every minute to check for due backup plans
        $schedule->job(new CreateBackupJob)->everyMinute();

        // Run daily at 03:30 to clean up old backups per retention policy
        $schedule->job(new CleanupOldBackupsJob)->dailyAt('03:30');
    })->create();
