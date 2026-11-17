<?php

use App\Jobs\CleanupOldBackupsJob;
use App\Jobs\CreateBackupJob;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

it('pins withoutOverlapping on the two contention-prone backup jobs', function (): void {
    Artisan::call('schedule:list');

    $schedule = app(Schedule::class);
    $events = collect($schedule->events());

    $byDescription = $events->keyBy(fn ($event) => $event->description);

    expect($byDescription->get(CreateBackupJob::class)->withoutOverlapping)->toBeTrue();
    expect($byDescription->get(CleanupOldBackupsJob::class)->withoutOverlapping)->toBeTrue();
});

it('does not add withoutOverlapping to any other scheduled entry', function (): void {
    Artisan::call('schedule:list');

    $schedule = app(Schedule::class);
    $events = collect($schedule->events());

    $others = $events->reject(fn ($event) => in_array($event->description, [CreateBackupJob::class, CleanupOldBackupsJob::class], true));

    foreach ($others as $event) {
        expect($event->withoutOverlapping)->toBeFalse();
    }
});
