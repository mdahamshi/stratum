<?php

use App\Jobs\CleanupOldBackupsJob;
use App\Jobs\CreateBackupJob;
use App\Jobs\CreateIntegrityVerificationRunsJob;
use App\Jobs\CreateRestoreTestVerificationRunsJob;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

it('registers the verification jobs on the scheduler', function (): void {
    $this->artisan('schedule:list')
        ->expectsOutputToContain(CreateIntegrityVerificationRunsJob::class)
        ->expectsOutputToContain(CreateRestoreTestVerificationRunsJob::class)
        ->expectsOutputToContain(CreateBackupJob::class)
        ->expectsOutputToContain(CleanupOldBackupsJob::class)
        ->assertSuccessful();
});
