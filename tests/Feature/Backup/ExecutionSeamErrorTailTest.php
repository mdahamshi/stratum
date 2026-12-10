<?php

use App\Contracts\CommandResult;
use App\Contracts\ServerExecutor;
use App\Enums\BackupStatus;
use App\Enums\RestoreStatus;
use App\Jobs\RunRestoreJob;
use App\Models\Backup;
use App\Models\Server;
use App\Services\AuditLogger;
use App\Services\Backup\BackupRunner;
use App\Services\Backup\ComposeStagingEngine;
use App\Services\Backup\DatabaseDumpEngine;
use App\Services\Backup\ResticRepository;
use App\Services\Backup\ResticWrapper;
use App\Services\Restore\RestoreRunner;
use App\Services\Restore\StaleInFlightRestoreReaper;
use Illuminate\Support\Facades\Log;

/**
 * Leak regression for AUD-08-03 / AUD-08-05: the two sinks that used to persist
 * a raw remote `stderr` / throwable message now run through
 * ResticJsonParser::tailErrorOutput() (the same seam BackupRunner:199 and
 * RestoreRunner:176 already use).
 *
 * Mirrors the 16a CredentialLeakRegressionTest pattern: a canary credential rides
 * inside the remote/exception text and must never survive verbatim into the row
 * the UI renders, while the surrounding command text stays legible.
 */
const EXECUTION_SEAM_CANARY = 'EXECSEAM-c4f1e2';

/**
 * Backup-path executor double: answers discovery + a successful dump/integrity
 * sidecar, with the sidecar launch optionally failing with the supplied stderr.
 *
 * @param  list<string>  $executed
 * @param  array{dump_launch_stderr?: string, integrity_launch_stderr?: string}  $overrides
 */
function executionSeamBackupExecutor(array &$executed, array $overrides = []): ServerExecutor
{
    $dumpStderr = $overrides['dump_launch_stderr'] ?? null;
    $integrityStderr = $overrides['integrity_launch_stderr'] ?? null;

    $inspect = '{"Id":"a1b2c3d4e5f6","Name":"/postgres","Config":{"Image":"postgres:16",'
        .'"Labels":{},"Env":["POSTGRES_USER=postgres","POSTGRES_DB=test","POSTGRES_PASSWORD=pg-secret"]},'
        .'"HostConfig":{"NetworkMode":"bridge"}}';

    $executor = Mockery::mock(ServerExecutor::class);

    $executor->shouldReceive('execute')
        ->andReturnUsing(function ($srv, $command) use (&$executed, $inspect, $dumpStderr, $integrityStderr): CommandResult {
            $executed[] = $command;

            if ($command === 'docker ps -q') {
                return new CommandResult(0, "a1b2c3d4e5f6\n");
            }

            if (str_contains($command, "docker inspect --format '{{json .State}}'")) {
                return new CommandResult(0, '{"Running":false,"ExitCode":0}');
            }

            if (str_starts_with($command, "docker inspect --format '{{json .}}'")) {
                return new CommandResult(0, $inspect);
            }

            if (str_starts_with($command, 'test -f ') || str_starts_with($command, 'test -s ')) {
                return new CommandResult(0, "OK\n");
            }

            // chmod 0600 on the dump file (engine locks it down right after the dump)
            if (isDumpChmodCommand($command)) {
                return new CommandResult(0, '');
            }

            if (str_starts_with($command, 'docker run -d')) {
                if ($integrityStderr !== null && str_contains($command, 'pg_restore')) {
                    return new CommandResult(1, '', $integrityStderr);
                }

                if ($dumpStderr !== null && str_contains($command, 'pg_dump')) {
                    return new CommandResult(1, '', $dumpStderr);
                }

                return new CommandResult(0, 'sidecar-container-id');
            }

            if (str_starts_with($command, 'docker rm -f') || str_starts_with($command, 'rm -rf')) {
                return new CommandResult(0, '');
            }

            // dumps staging dir mkdir (pre-create before dump containers)
            if (str_starts_with($command, 'mkdir -p ') && str_contains($command, '/dumps')) {
                return new CommandResult(0, '');
            }

            if ($command === 'id -u') {
                return new CommandResult(0, "1000\n");
            }

            if ($command === 'id -g') {
                return new CommandResult(0, "1000\n");
            }

            if (str_contains($command, '--entrypoint sh')) {
                return new CommandResult(0, '');
            }

            throw new RuntimeException("Unexpected command: {$command}");
        });

    $executor->shouldReceive('disconnect')
        ->zeroOrMoreTimes()
        ->with(Mockery::type(Server::class));

    return $executor;
}

/**
 * Run the backup with a failing sidecar and return the reason persisted into
 * `backups.manifest.db_dumps[0].reason`.
 */
function runBackupAndReadDumpReason(array $overrides): string
{
    config(['backup.poll_interval_ms' => 10, 'backup.max_run_seconds' => 10]);

    [$server, $destination, $plan] = createBackupTestFixtures();

    $executed = [];
    $executor = executionSeamBackupExecutor($executed, $overrides);

    $runner = new BackupRunner(
        $executor,
        new ResticRepository,
        new DatabaseDumpEngine($executor),
        new ComposeStagingEngine($executor),
        new ResticWrapper($executor),
        app(AuditLogger::class),
    );

    try {
        $runner->run($server, $destination, $plan);
        test()->fail('Expected the all-dumps-failed guard to abort the run');
    } catch (RuntimeException $e) {
        expect($e->getMessage())->toBe('All detected database dumps failed or were skipped');
    }

    $backup = Backup::where('server_id', $server->id)->latest()->firstOrFail();

    expect($backup->status)->toBe(BackupStatus::FAILED);

    return $backup->manifest['db_dumps'][0]['reason'];
}

it('scrubs credential-bearing stderr before it reaches backups.manifest.db_dumps[].reason', function (): void {
    $stderr = "docker run -d --name stratum-dump-1-postgres -e PGPASSWORD='".EXECUTION_SEAM_CANARY."-pg-pw'"
        ." postgres:16-alpine sh -c 'pg_dump -h 127.0.0.1 -U postgres -d test'\n"
        .'docker: Error response from daemon: invalid reference format';

    $reason = runBackupAndReadDumpReason(['dump_launch_stderr' => $stderr]);

    expect($reason)->not->toContain(EXECUTION_SEAM_CANARY)
        ->and($reason)->toContain('Failed to launch dump container:')
        ->and($reason)->toContain('-e PGPASSWORD=***')
        ->and($reason)->not->toMatch('/PGPASSWORD=(?!\*\*\*)/')
        // Redaction must not cost the debugging signal.
        ->and($reason)->toContain('invalid reference format');
});

it('scrubs credential-bearing stderr from the pg_restore sidecar launch reason', function (): void {
    $stderr = "docker run -d --name stratum-integrity-1 -e PGPASSWORD='".EXECUTION_SEAM_CANARY."-pg-pw'"
        ." postgres:16-alpine sh -c 'pg_restore --list /dumps/postgres.dump'\n"
        .'docker: Error response from daemon: no such image';

    $reason = runBackupAndReadDumpReason(['integrity_launch_stderr' => $stderr]);

    expect($reason)->toContain('Failed to launch pg_restore sidecar:')
        ->and($reason)->not->toContain(EXECUTION_SEAM_CANARY)
        ->and($reason)->toContain('-e PGPASSWORD=***')
        ->and($reason)->not->toMatch('/PGPASSWORD=(?!\*\*\*)/')
        ->and($reason)->toContain('no such image');
});

it('truncates an over-long stderr instead of persisting it whole', function (): void {
    // The canary sits at the head, more than one 4KB tail away from the end, so
    // only truncation can remove it — redaction alone would keep it verbatim.
    $stderr = EXECUTION_SEAM_CANARY.' leading daemon noise'.str_repeat(' x', 6000).' trailing cause';

    $reason = runBackupAndReadDumpReason(['dump_launch_stderr' => $stderr]);

    expect($reason)->not->toContain(EXECUTION_SEAM_CANARY)
        ->and($reason)->toContain('...')
        ->and($reason)->toContain('trailing cause');
});

it('scrubs the throwable fallback before it reaches restores.error', function (): void {
    Log::spy();

    [, , , $restore] = createRestorableFixtures();
    $restore->update(['error' => null]);

    $message = 'restic restore failed: SSH command timed out: docker run -d --name stratum-restic-1'
        ." -e RESTIC_PASSWORD='".EXECUTION_SEAM_CANARY."-pw' restic/restic restore --target /tmp";

    $runner = Mockery::mock(RestoreRunner::class);
    $runner->shouldReceive('run')->once()->andThrow(new RuntimeException($message));

    $reaper = Mockery::mock(StaleInFlightRestoreReaper::class);
    $reaper->shouldReceive('reap')->once()->andReturn(0);

    try {
        (new RunRestoreJob($restore->id))->handle($runner, $reaper);
        test()->fail('Expected the throwable to propagate');
    } catch (RuntimeException) {
        // expected
    }

    $restore->refresh();

    expect($restore->status)->toBe(RestoreStatus::FAILED)
        ->and($restore->error)->not->toContain(EXECUTION_SEAM_CANARY)
        ->and($restore->error)->toContain('-e RESTIC_PASSWORD=***')
        ->and($restore->error)->not->toMatch('/RESTIC_PASSWORD=(?!\*\*\*)/')
        // The surrounding command stays legible.
        ->and($restore->error)->toContain('restic/restic restore');
});

it('keeps a short, legitimate throwable message legible in restores.error', function (): void {
    Log::spy();

    [, , , $restore] = createRestorableFixtures();
    $restore->update(['error' => null]);

    $runner = Mockery::mock(RestoreRunner::class);
    $runner->shouldReceive('run')->once()->andThrow(new RuntimeException('adoption rejected: restore is not queued'));

    $reaper = Mockery::mock(StaleInFlightRestoreReaper::class);
    $reaper->shouldReceive('reap')->once()->andReturn(0);

    try {
        (new RunRestoreJob($restore->id))->handle($runner, $reaper);
        test()->fail('Expected the throwable to propagate');
    } catch (RuntimeException) {
        // expected
    }

    expect($restore->fresh()->error)->toBe('adoption rejected: restore is not queued');
});
