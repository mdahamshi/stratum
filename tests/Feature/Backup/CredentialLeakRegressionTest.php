<?php

use App\Contracts\CommandResult;
use App\Contracts\ServerExecutor;
use App\Enums\AuditAction;
use App\Enums\BackupStatus;
use App\Enums\RestoreStatus;
use App\Enums\VerificationRunStatus;
use App\Exceptions\ConnectionException;
use App\Exceptions\TimeoutException;
use App\Jobs\RunBackupPlanJob;
use App\Models\AuditLog;
use App\Models\Backup;
use App\Models\BackupDestination;
use App\Models\Server;
use App\Services\AuditLogger;
use App\Services\Backup\BackupRunner;
use App\Services\Backup\ComposeStagingEngine;
use App\Services\Backup\DatabaseDumpEngine;
use App\Services\Backup\ResticRepository;
use App\Services\Backup\ResticWrapper;
use App\Services\Restore\RestoreRunner;
use App\Services\Restore\RestoreTreeRetention;
use App\Services\Shared\RootTree;
use App\Services\Verification\RecoveryScoreCalculator;
use App\Services\Verification\RestoreSafetyChecker;
use App\Services\Verification\RestoreTestRunner;
use App\Services\Verification\RestoreTestSubjectSelector;
use App\Services\Verification\ScratchRetentionSweeper;
use App\Services\Verification\VerificationCadence;
use App\Support\CommandRedactor;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;

/**
 * Leak regression: an SSH failure mid-container-launch must never carry a
 * credential into anything that gets persisted or logged.
 *
 * ADR 0001 decision 4 — redaction happens at the SOURCE seam
 * (SshConnection::exec()), because a secondary scrubber at manifest-write time
 * cannot know which messages embed secrets and only manufactures false
 * confidence. The seam itself is pinned by tests/Unit/SshConnectionTest.php
 * (real SshConnection + mocked phpseclib); this file covers everything DOWNSTREAM
 * of the seam: Backup.manifest, Restore.error, VerificationRun.results, the
 * job log, and the job-outcome AuditLog row (16l) — every sink a run's error
 * string reaches.
 *
 * The double below stands in for the layer BELOW the seam only: it throws
 * exactly what SshConnection::exec() throws on a phpseclib timeout/close, built
 * from the command through the same redactor the seam uses. Everything above it
 * (BackupRunner, RestoreRunner, RestoreTestRunner, RunBackupPlanJob) is real
 * production code.
 */
const LEAK_CANARY = 'LEAKCANARY-7f3a91';

/**
 * Replace a destination's credentials with canary values so any leak is
 * greppable in a failed assertion. Persisted, because the restore/verification
 * paths re-read the destination from the DB via $backup->destination.
 */
function leakCanaryCredentials(BackupDestination $destination): BackupDestination
{
    $destination->update([
        'access_key' => LEAK_CANARY.'-aws-key',
        'secret_key' => LEAK_CANARY.'-aws-secret',
    ]);

    return $destination->fresh();
}

function leakCanaryExecutor(array &$executed, array $overrides = []): ServerExecutor
{
    $config = array_merge([
        'docker_ps' => '',
        'docker_inspect' => '',
        'failure' => 'timeout',
    ], $overrides);

    $executor = Mockery::mock(ServerExecutor::class);

    $executor->shouldReceive('execute')
        ->andReturnUsing(function ($srv, $command) use ($config, &$executed): CommandResult {
            $executed[] = $command;

            if (str_starts_with($command, 'docker ps -q')) {
                return new CommandResult(0, $config['docker_ps']);
            }

            if (str_starts_with($command, "docker inspect --format '{{json .}}'")) {
                return new CommandResult(0, $config['docker_inspect']);
            }

            if (str_contains($command, 'docker rm -f') || str_contains($command, 'rm -rf') || str_contains($command, 'docker kill') || str_starts_with($command, 'mkdir -p ')) {
                return new CommandResult(0, '');
            }

            // Scratch tree housekeeping: the free-space probe and the retention
            // sweep run before the launch whose command carries the canary.
            if (str_contains($command, 'df -Pk')) {
                return new CommandResult(0, "Filesystem     1024-blocks     Used Available Capacity Mounted on\n/dev/sda2         103081248  20481264 104857600      22% /\n");
            }

            if (str_starts_with($command, 'find ')) {
                return new CommandResult(0, '');
            }

            // The channel dies on the first container launch — exactly where
            // restic/dump credentials ride in the command string.
            if (str_starts_with($command, 'docker run -d')) {
                $message = 'SSH '.($config['failure'] === 'closed' ? 'connection closed during command' : 'command timed out')
                    .': '.CommandRedactor::redact($command);

                throw $config['failure'] === 'closed'
                    ? new ConnectionException($message)
                    : new TimeoutException($message);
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
 * Assert a persisted payload carries the mask for every credential key, never a
 * value. The trailing `not->toMatch('/KEY=(?!\*\*\*)/')` is the load-bearing
 * one: it fails if the key is ever followed by anything but the mask, which a
 * bare "the value is absent" check cannot distinguish from "the key vanished".
 */
function expectOnlyMaskedCredentials(string $payload, array $keys): void
{
    expect($payload)->not->toContain(LEAK_CANARY);

    foreach ($keys as $key) {
        expect($payload)->toContain("-e {$key}=***")
            ->and($payload)->not->toMatch('/'.preg_quote($key, '/').'=(?!\*\*\*)/');
    }
}

it('keeps restic + S3 credentials out of Backup.manifest when the channel times out mid-launch', function (): void {
    config(['backup.poll_interval_ms' => 10, 'backup.max_run_seconds' => 10]);

    [$server, $destination, $plan] = createBackupTestFixtures();
    $destination = leakCanaryCredentials($destination);

    $executed = [];
    $executor = leakCanaryExecutor($executed);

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
        $this->fail('Expected the SSH timeout to abort the run');
    } catch (TimeoutException) {
        // expected
    }

    $backup = Backup::where('server_id', $server->id)
        ->latest()
        ->firstOrFail();

    expect($backup->status)->toBe(BackupStatus::FAILED);

    // Whole manifest, not just manifest['error'] — the payload is what ships.
    expectOnlyMaskedCredentials(
        json_encode($backup->manifest) ?: '',
        ['RESTIC_PASSWORD', 'AWS_ACCESS_KEY_ID', 'AWS_SECRET_ACCESS_KEY'],
    );

    // 16l: the job-outcome audit row carries that same error string, so it
    // inherits the redaction rather than re-introducing the leak.
    $auditError = AuditLog::where('action', AuditAction::BACKUP_RUN)->sole()->context['error'];
    expectOnlyMaskedCredentials($auditError, ['RESTIC_PASSWORD', 'AWS_ACCESS_KEY_ID', 'AWS_SECRET_ACCESS_KEY']);

    // The command stays legible — redaction must not cost the debugging signal.
    expect($backup->manifest['error'])->toContain('restic/restic')
        ->and($backup->manifest['error'])->toContain('SSH command timed out:');
});

it('keeps the PostgreSQL dump password out of Backup.manifest when the dump launch fails', function (): void {
    config(['backup.poll_interval_ms' => 10, 'backup.max_run_seconds' => 10]);

    [$server, $destination, $plan] = createBackupTestFixtures();
    $destination = leakCanaryCredentials($destination);

    $executed = [];
    $executor = leakCanaryExecutor($executed, [
        'docker_ps' => "a1b2c3d4e5f6\n",
        'docker_inspect' => <<<'JSON'
{"Id":"a1b2c3d4e5f6","Name":"/postgres","Config":{"Hostname":"postgres","Image":"postgres:16","Labels":{},"Env":["POSTGRES_USER=postgres","POSTGRES_DB=test","POSTGRES_PASSWORD=LEAKCANARY-7f3a91-pg-pw"],"HostConfig":{"NetworkMode":"bridge"}}}
JSON,
        // A ConnectionException (not TimeoutException) is what actually escapes
        // DatabaseDumpEngine::runSingleDump — it only catches the timeout — so
        // the pg_dump command message is the one that reaches manifest['error'].
        'failure' => 'closed',
    ]);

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
        $this->fail('Expected the SSH connection to fail the run');
    } catch (ConnectionException) {
        // expected
    }

    $backup = Backup::where('server_id', $server->id)
        ->latest()
        ->firstOrFail();

    expect($backup->status)->toBe(BackupStatus::FAILED);

    expectOnlyMaskedCredentials(json_encode($backup->manifest) ?: '', ['PGPASSWORD']);

    // 16l: the audit row is a second sink for the same message.
    expectOnlyMaskedCredentials(
        AuditLog::where('action', AuditAction::BACKUP_RUN)->sole()->context['error'],
        ['PGPASSWORD'],
    );

    expect($backup->manifest['error'])->toContain('pg_dump')
        ->and($backup->manifest['error'])->toContain('SSH connection closed during command:');
});

it('keeps credentials out of Restore.error when the channel dies during a restore run', function (): void {
    config(['backup.poll_interval_ms' => 10, 'backup.max_run_seconds' => 10]);

    [$server, $destination, $backup, $restore] = createRestorableFixtures();
    leakCanaryCredentials($destination);

    $executed = [];
    $executor = leakCanaryExecutor($executed);

    $fakeRootTree = new RootTree($executor);

    $runner = new RestoreRunner($executor, new ResticRepository, new ResticWrapper($executor), new RestoreTreeRetention($executor, $fakeRootTree), app(AuditLogger::class));

    try {
        $runner->run($restore);
        $this->fail('Expected the SSH timeout to abort the restore');
    } catch (TimeoutException) {
        // expected
    }

    $restore->refresh();

    expect($restore->status)->toBe(RestoreStatus::FAILED);

    expectOnlyMaskedCredentials(
        $restore->error ?? '',
        ['RESTIC_PASSWORD', 'AWS_SECRET_ACCESS_KEY'],
    );

    // 16l: Restore.error's twin in the audit trail.
    expectOnlyMaskedCredentials(
        AuditLog::where('action', AuditAction::RESTORE_RUN)->sole()->context['error'],
        ['RESTIC_PASSWORD', 'AWS_SECRET_ACCESS_KEY'],
    );
});

it('keeps credentials out of VerificationRun.results when a verified restore test dies mid-launch', function (): void {
    config([
        'backup.poll_interval_ms' => 10,
        'verification.poll_interval_ms' => 10,
    ]);

    [$server, $destination, $backup, $application, $run] = createRestoreTestFixtures();
    leakCanaryCredentials($destination);

    $executed = [];
    $executor = leakCanaryExecutor($executed);

    $fakeRootTree = new RootTree($executor);

    $runner = new RestoreTestRunner(
        $executor,
        new ResticRepository,
        new ResticWrapper($executor),
        new RestoreSafetyChecker,
        new ScratchRetentionSweeper($executor, $fakeRootTree),
        new RestoreTreeRetention($executor, $fakeRootTree),
        app(AuditLogger::class),
        new RecoveryScoreCalculator(app(VerificationCadence::class)),
        new RestoreTestSubjectSelector,
        rootTree: $fakeRootTree,
    );

    runShippedRestoreTest($runner, $run);

    $run->refresh();

    expect($run->status)->toBe(VerificationRunStatus::FAILED);

    expectOnlyMaskedCredentials(
        json_encode($run->results) ?: '',
        ['RESTIC_PASSWORD', 'AWS_SECRET_ACCESS_KEY'],
    );

    // 16l: VerificationRun.results' twin in the audit trail.
    expectOnlyMaskedCredentials(
        AuditLog::where('action', AuditAction::VERIFICATION_RUN)->sole()->context['error'],
        ['RESTIC_PASSWORD', 'AWS_SECRET_ACCESS_KEY'],
    );

    expect($run->results['error'])->toContain('SSH command timed out:');
});

it('keeps credentials out of the backup failure log written by the job', function (): void {
    config(['backup.poll_interval_ms' => 10, 'backup.max_run_seconds' => 10]);
    Notification::fake();
    Log::spy();

    [$server, $destination, $plan] = createBackupTestFixtures();
    $destination = leakCanaryCredentials($destination);

    $queued = Backup::factory()->create([
        'server_id' => $server->id,
        'plan_id' => $plan->id,
        'repository_id' => backup_repository_for($server, $destination)->id,
        'status' => BackupStatus::QUEUED,
        'started_at' => null,
        'completed_at' => null,
    ]);

    $executed = [];
    $executor = leakCanaryExecutor($executed);

    $runner = new BackupRunner(
        $executor,
        new ResticRepository,
        new DatabaseDumpEngine($executor),
        new ComposeStagingEngine($executor),
        new ResticWrapper($executor),
        app(AuditLogger::class),
    );

    try {
        (new RunBackupPlanJob($plan->id, $destination->id, $queued->id))->handle($runner);
        $this->fail('Expected the SSH timeout to abort the run');
    } catch (TimeoutException) {
        // expected — the job rethrows after recording the failure
    }

    $contexts = [];
    Log::shouldHaveReceived('error')->withArgs(function (string $message, array $context) use (&$contexts): bool {
        if ($message === 'Backup run failed') {
            $contexts[] = $context;
        }

        return true;
    });

    expect($contexts)->not->toBeEmpty();

    expectOnlyMaskedCredentials(
        json_encode($contexts) ?: '',
        ['RESTIC_PASSWORD', 'AWS_SECRET_ACCESS_KEY'],
    );

    // 16l: the audit row the same run wrote alongside that log line.
    expectOnlyMaskedCredentials(
        AuditLog::where('action', AuditAction::BACKUP_RUN)->sole()->context['error'],
        ['RESTIC_PASSWORD', 'AWS_SECRET_ACCESS_KEY'],
    );
});
