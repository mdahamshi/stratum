<?php

use App\Enums\BackupStatus;
use App\Enums\DataNature;
use App\Enums\Policy;
use App\Enums\Tier;
use App\Exceptions\ConnectionException;
use App\Exceptions\PlanBlockedException;
use App\Models\Backup;
use App\Services\Backup\BackupRunner;
use App\Services\Backup\ResticWrapper;
use App\Services\PlanFinalization;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\Support\E2E\E2EFixture;
use Tests\Support\E2E\LaunchBehaviour;

use function Tests\Support\E2E\shellWords;

uses(RefreshDatabase::class);

/**
 * Scenarios 4, 6-9 and 13-14: what the pipeline does when the host misbehaves
 * or the plan is not runnable.
 *
 * The failure paths are where a wire harness earns its keep — a canned executor
 * that always answers 0 hides every distinct-exit-code branch, every poll
 * budget, and every "did we clean the sidecar up?" question. Each scenario here
 * scripts the host into exactly one misbehaviour and asserts all three
 * consequences: the exception the operator sees, the backup row that survives
 * it, and the container teardown that has to accompany it.
 *
 * BackupRunner re-throws after marking the row FAILED, so every failure scenario
 * asserts the row AND the throw — a scenario that only catches the exception
 * would pass even if the row were left RUNNING forever.
 *
 * Eight todo-marked scenarios document behaviour that is WRONG relative to
 * docs/build-order/phase-18-backup-pipeline-review.md. They are marked
 * ->todo('...') and each was captured red before the marker went on; the body
 * states the CORRECT behaviour, so when the defect is fixed the todo fails and
 * the scenario starts asserting what should happen.
 */

/**
 * A finalized plan with one PERSISTENT path and a bind-mounted Postgres.
 *
 * @param  bool  $queue  create the QUEUED row too; the non-finalized-plan
 *                       scenario needs the fixture WITHOUT one, because a
 *                       stray QUEUED row would trip the one-in-flight guard
 *                       before the finalized_at check it is here to test.
 * @return array{0: E2EFixture, 1: Backup|null}
 */
function e2ePostgresWithFailureArm(bool $queue = true): array
{
    $fixture = E2EFixture::make();
    $fixture->includePath('/srv/jellyfin');
    $fixture->includePath('/var/lib/postgresql/data');

    $fixture->wire->host->withContainer(
        'pg-main',
        'postgres:16-alpine',
        [
            'POSTGRES_USER' => 'jellyfin',
            'POSTGRES_DB' => 'jellyfin_prod',
            'POSTGRES_PASSWORD' => 'pg-secret-value',
            'PGDATA' => '/var/lib/postgresql/data/pgdata',
        ],
        [
            ['Source' => '/srv/jellyfin', 'Destination' => '/config'],
            ['Source' => '/var/lib/postgresql/data', 'Destination' => '/var/lib/postgresql/data'],
        ],
    );

    return [$fixture, $queue ? $fixture->queueBackup() : null];
}

/**
 * The staging directory must not survive a failed run — a half-written dump left
 * on the host is both a disk leak and a snapshot candidate on the next run.
 */
function expectStagingRemoved(E2EFixture $fixture, Backup $backup): void
{
    $staging = $fixture->stagingDirFor($backup);
    $parent = dirname($staging);

    expect($fixture->wire->commands())
        ->toContain("docker run --rm -v '{$parent}':'{$parent}' --entrypoint rm 'restic/restic:0.19.1' -rf '{$staging}'");
}

it('S4 fails the backup and keeps the reason when every detected database dump fails', function (): void {
    [$fixture, $queued] = e2ePostgresWithFailureArm();

    $fixture->wire->host->script(
        '/pg_dump/',
        LaunchBehaviour::exitsWithCode(1, "pg_dump: error: connection to server at \"127.0.0.1\", port 5432 failed: FATAL:  password authentication failed for user \"jellyfin\"\n"),
    );

    $thrown = null;
    try {
        app(BackupRunner::class)->run($fixture->server, $fixture->destination, $fixture->plan, $queued);
    } catch (Throwable $e) {
        $thrown = $e;
    }

    $backup = $queued->fresh();

    // The operator gets a reason, not a generic failure: the database's own error
    // text is the only thing that distinguishes a wrong password from a socket
    // that never opened.
    expect($thrown)->toBeInstanceOf(RuntimeException::class)
        ->and($backup->status)->toBe(BackupStatus::FAILED)
        ->and($backup->manifest['error'])->toContain('password authentication failed');

    // A failed dump must not be recorded as a captured artifact — the manifest
    // is the record of what actually made it into the repository.
    expect($backup->manifest)->not->toHaveKey('db_dumps');

    // And the snapshot must not have run at all: there is no point archiving the
    // data directory when the one thing that made the backup atomic is missing,
    // and a half-consistent snapshot is worse than none.
    expect($fixture->wire->countMatching('/restic\/restic:0.19.1 backup/'))->toBe(0);

    // The sidecar is gone either way.
    expect($fixture->wire->host->hasContainer('stratum-dump-pg-main'))->toBeFalse();

    expectStagingRemoved($fixture, $queued);
})->todo('B2E-16: BackupRunner throws the fixed string "All detected database dumps failed or were skipped" BEFORE building the manifest, so the per-database `reason` strings runDumps() just collected — including each sidecar\'s own stderr — are discarded and never reach the row');

it('S4 records the actual behaviour when every detected database dump fails', function (): void {
    [$fixture, $queued] = e2ePostgresWithFailureArm();

    $fixture->wire->host->script(
        '/pg_dump/',
        LaunchBehaviour::exitsWithCode(1, "pg_dump: error: connection to server at \"127.0.0.1\", port 5432 failed: FATAL:  password authentication failed for user \"jellyfin\"\n"),
    );

    $thrown = null;
    try {
        app(BackupRunner::class)->run($fixture->server, $fixture->destination, $fixture->plan, $queued);
    } catch (Throwable $e) {
        $thrown = $e;
    }

    // What actually survives: the row is FAILED and the staging dir is cleaned,
    // but the ONLY explanation is a fixed string. Note the real reason —
    // "password authentication failed for user jellyfin", and the database
    // itself — is in none of it.
    expect($thrown)->toBeInstanceOf(RuntimeException::class)
        ->and($queued->fresh()->status)->toBe(BackupStatus::FAILED)
        ->and($queued->fresh()->manifest['error'])->toBe('All detected database dumps failed or were skipped')
        ->not->toContain('password authentication failed')
        ->not->toContain('pg-main');
});

it('S6 initialises a fresh repository before the first backup', function (): void {
    [$fixture, $queued] = e2ePostgresWithFailureArm();

    // A repository that does not exist yet: `cat config` fails, exactly as restic
    // reports "no repository at the following location".
    $fixture->wire->host->script(
        '/restic\/\S+ cat config/',
        LaunchBehaviour::exitsWithCode(1, "Fatal: unable to open config file: stat: no such file or directory\nIs there a repository at the following location?\n"),
    );

    $backup = app(BackupRunner::class)->run($fixture->server, $fixture->destination, $fixture->plan, $queued);

    expect($backup->status)->toBe(BackupStatus::COMPLETED);

    $commands = $fixture->wire->commands();
    $probe = array_search($fixture->wire->only('/restic\/\S+ cat config/'), $commands, true);
    $init = array_search($fixture->wire->only('/restic\/restic:0.19.1 init/'), $commands, true);

    // The probe container must be torn down BEFORE init launches, or the two
    // would race for the same repo lock file.
    expect($probe)->toBeInt()->toBeLessThan($init)
        ->and($commands[$init - 1])->toMatch('/^docker rm -f stratum-restic-/');
});

it('S6 does not re-initialise a repository that already exists', function (): void {
    [$fixture, $queued] = e2ePostgresWithFailureArm();

    // `cat config` succeeds — the repository is already there — so the run must
    // NOT init: re-initialising re-keys the repo and orphans every snapshot the
    // operator's retention plan depends on.
    $fixture->wire->host->script(
        '/restic\/\S+ cat config/',
        LaunchBehaviour::exitsCleanly("repository 4a1f0c9b2d3e5f6a7b8c9d0e1f2a3b4c opened (version 2, compression level auto)\n"),
    );

    $backup = app(BackupRunner::class)->run($fixture->server, $fixture->destination, $fixture->plan, $queued);

    expect($backup->status)->toBe(BackupStatus::COMPLETED)
        ->and($fixture->wire->countMatching('/restic\/restic:0.19.1 init/'))->toBe(0);
});

it('S7 propagates a distinct error when the dump sidecar is OOM-killed', function (): void {
    [$fixture, $queued] = e2ePostgresWithFailureArm();

    $fixture->wire->host->script(
        '/pg_dump/',
        LaunchBehaviour::oomKilled("pg_dump: out of memory\n"),
    );

    $thrown = null;
    try {
        app(BackupRunner::class)->run($fixture->server, $fixture->destination, $fixture->plan, $queued);
    } catch (Throwable $e) {
        $thrown = $e;
    }

    // 137 = 128 + SIGKILL. An OOM kill is operationally distinct from a bad
    // password — it means the host is under memory pressure and every other
    // container on it is at risk — so it has to survive into the message.
    expect($thrown)->toBeInstanceOf(RuntimeException::class)
        ->and($queued->fresh()->status)->toBe(BackupStatus::FAILED)
        ->and($queued->fresh()->manifest['error'])->toContain('137')
        ->and($fixture->wire->host->hasContainer('stratum-dump-pg-main'))->toBeFalse();
})->todo('B2E-16 (same defect as S4): the dump sidecar exit code and its logs are collected into the per-dump result and then dropped on the floor by the all-failed throw, so an OOM kill is indistinguishable from any other dump failure in the operator-visible error');

it('S7 propagates a distinct error when the SSH channel dies mid-launch', function (): void {
    [$fixture, $queued] = e2ePostgresWithFailureArm();

    // The transport dies on the dump sidecar's launch, so there is no container
    // to poll, no logs to read and nothing to remove.
    $fixture->wire->host->script('/pg_dump/', LaunchBehaviour::launchDisconnects());

    $thrown = null;
    try {
        app(BackupRunner::class)->run($fixture->server, $fixture->destination, $fixture->plan, $queued);
    } catch (Throwable $e) {
        $thrown = $e;
    }

    expect($thrown)->toBeInstanceOf(ConnectionException::class)
        ->and($queued->fresh()->status)->toBe(BackupStatus::FAILED);

    // The password must not ride out inside the transport error: the exception
    // text is stored verbatim in the manifest and shown in the UI.
    expect($queued->fresh()->manifest['error'])
        ->toContain('SSH connection closed')
        ->not->toContain('pg-secret-value');

    expectStagingRemoved($fixture, $queued);
});

it('S7 treats a remote command killed by a signal as a failure', function (): void {
    [$fixture, $queued] = e2ePostgresWithFailureArm();

    // Killed by a signal mid-command: phpseclib never receives an exit-status
    // message, so SshConnection::exec() records -1 with empty stderr. Recording
    // that as success would persist whatever partial output arrived as fact.
    $fixture->wire->host->script(
        '/restic\/restic:0.19.1 backup/',
        LaunchBehaviour::launchKilledBySignal(),
    );

    $thrown = null;
    try {
        app(BackupRunner::class)->run($fixture->server, $fixture->destination, $fixture->plan, $queued);
    } catch (Throwable $e) {
        $thrown = $e;
    }

    expect($thrown)->toBeInstanceOf(RuntimeException::class)
        ->and($thrown->getMessage())->toContain('Failed to launch restic container')
        ->and($queued->fresh()->status)->toBe(BackupStatus::FAILED)
        // NOT COMPLETED, and no snapshot recorded from the truncated output.
        ->and($queued->fresh()->snapshot_id)->toBeNull()
        // The manifest is the queued placeholder's, still holding a null snapshot
        // slot: nothing was parsed out of the truncated output.
        ->and($queued->fresh()->manifest['snapshot'])->toBeNull();
});

it('S8 fails on a non-zero restic exit and force-removes the sidecar', function (): void {
    [$fixture, $queued] = e2ePostgresWithFailureArm();

    $fixture->wire->host->script(
        '/restic\/restic:0.19.1 backup/',
        LaunchBehaviour::exitsWithCode(3, "Fatal: wrong password or no key found\n"),
    );

    $thrown = null;
    try {
        app(BackupRunner::class)->run($fixture->server, $fixture->destination, $fixture->plan, $queued);
    } catch (Throwable $e) {
        $thrown = $e;
    }

    // Exit code 3 is restic's "wrong password" — a credential problem the
    // operator can act on, so it must survive into the error, not be flattened
    // into "backup failed".
    expect($thrown)->toBeInstanceOf(RuntimeException::class)
        ->and($queued->fresh()->status)->toBe(BackupStatus::FAILED)
        ->and($queued->fresh()->manifest['error'])
        ->toContain('wrong password or no key found')
        ->toContain('exit code 3')
        // Removed, not left behind: a failed restic container still holds its
        // image layer and any repository cache it was writing.
        ->and($fixture->wire->host->hasContainer('stratum-restic-1-1'))->toBeFalse();

    expectStagingRemoved($fixture, $queued);
});

it('S8 kills a sidecar that outlives the poll budget', function (): void {
    [$fixture, $queued] = e2ePostgresWithFailureArm();

    // A hung sidecar: reports running forever, so only the budget can end it.
    // 5s gives the pg_dump phase enough headroom so it cannot eat the restic
    // kill budget — the sidecar still never exits, so the timeout fires at restic.
    config(['backup.max_run_seconds' => 5]);
    $fixture->wire->host->script('/restic\/restic:0.19.1 backup/', LaunchBehaviour::neverExits());

    $thrown = null;
    try {
        app(BackupRunner::class)->run($fixture->server, $fixture->destination, $fixture->plan, $queued);
    } catch (Throwable $e) {
        $thrown = $e;
    }

    expect($thrown)->toBeInstanceOf(RuntimeException::class)
        ->and($queued->fresh()->status)->toBe(BackupStatus::FAILED)
        ->and($queued->fresh()->manifest['error'])->toContain('timed out after max run time');

    // A hung container is KILLED, not politely removed — and killed by name, so
    // the scenario pins WHICH of the two teardown commands the budget uses.
    expect($fixture->wire->countMatching('/^docker kill /'))->toBe(1)
        ->and($fixture->wire->host->hasContainer('stratum-restic-1-1'))->toBeFalse();
});

it('S9 marks the backup failed when restic cannot start at all', function (): void {
    [$fixture, $queued] = e2ePostgresWithFailureArm();

    $fixture->wire->host->script(
        '/restic\/restic:0.19.1 backup/',
        LaunchBehaviour::launchFails("Unable to find image 'restic/restic:0.19.1' locally\ndocker: Error response from daemon: pull access denied.\n"),
    );

    $thrown = null;
    try {
        app(BackupRunner::class)->run($fixture->server, $fixture->destination, $fixture->plan, $queued);
    } catch (Throwable $e) {
        $thrown = $e;
    }

    expect($thrown)->toBeInstanceOf(RuntimeException::class)
        ->and($queued->fresh()->status)->toBe(BackupStatus::FAILED)
        // Docker's own stderr is the diagnosis here — the image is missing and no
        // amount of retrying will fix it.
        ->and($queued->fresh()->manifest['error'])->toContain('pull access denied')
        // Nothing of THIS container to clean up — it never existed. The `cat
        // config` probe's own rm is a different container and not in scope.
        ->and($fixture->wire->commands())->not->toContain(fn (string $command): bool => (bool) preg_match('/^docker (?:rm -f|kill) stratum-restic-1-1 /', $command));
});

it('S9 retries a transient docker inspect failure instead of killing a live restic container', function (): void {
    [$fixture, $queued] = e2ePostgresWithFailureArm();

    // The first poll of a LIVE restic container reads as a daemon error — the
    // socket was momentarily unavailable — and the run carries on. This is an
    // ordinary, recoverable condition on a busy host.
    $fixture->wire->host->script(
        '/restic\/restic:0.19.1 backup/',
        LaunchBehaviour::exitsAfterInspectFailures(1),
    );

    $backup = app(BackupRunner::class)->run($fixture->server, $fixture->destination, $fixture->plan, $queued);

    // CORRECT BEHAVIOUR: a blip on one poll is retried and the run completes.
    expect($backup->status)->toBe(BackupStatus::COMPLETED)
        // And a live container is never force-removed out from under a run that
        // is still going — which is what the snapshot_id it returns proves.
        ->and($backup->snapshot_id)->not->toBeNull();
})->todo('B2E-9: pollContainer() never checks CommandResult::failed(), so a docker inspect that failed with a daemon error and EMPTY stdout parses as running=false; the poll then ends the run (observed red: "Restic backup failed with exit code 1"), and a container that is still running gets force-removed rather than polled again');

it('S13 refuses to run a plan that was never finalized', function (): void {
    [$fixture] = e2ePostgresWithFailureArm(queue: false);

    $fixture->plan->update(['finalized_at' => null, 'blocked_reason' => 'Plan has unresolved items']);

    // No QUEUED row yet: this scenario is about the finalized_at guard, and a
    // queued row would be adopted and marked FAILED by the catch block, which
    // is a different assertion.
    $thrown = null;
    try {
        app(BackupRunner::class)->run($fixture->server, $fixture->destination, $fixture->plan);
    } catch (Throwable $e) {
        $thrown = $e;
    }

    expect($thrown)->toBeInstanceOf(InvalidArgumentException::class)
        ->and($thrown->getMessage())->toContain('is not finalized');

    // Refused BEFORE the wire, and before a row exists: a plan with unresolved
    // items must never reach a host, because the whole point of finalization is
    // that the include/exclude set was reviewed by a human.
    expect($fixture->wire->commands())->toBe([])
        ->and(Backup::where('server_id', $fixture->server->id)->count())->toBe(0);
});

it('S13 refuses to finalize a plan that still contains an ASK item', function (): void {
    $fixture = E2EFixture::make();
    $fixture->includePath('/srv/jellyfin');
    $fixture->askPath('/srv/unclassified');
    $fixture->plan->update(['finalized_at' => null]);

    expect(fn () => app(PlanFinalization::class)->finalize($fixture->plan))
        ->toThrow(PlanBlockedException::class);

    // Refused AND recorded: blocked_reason is the durable output of this
    // refusal, because the operator has to be able to see WHY on the plan screen.
    expect($fixture->plan->fresh()->finalized_at)->toBeNull()
        ->and($fixture->plan->fresh()->blocked_reason)->not->toBeNull()
        ->and($fixture->plan->fresh()->blocked_reason)->toContain('/srv/unclassified');
});

it('S13 ignores a crafted finalize attempt from a Livewire request', function (): void {
    $fixture = E2EFixture::make();
    $fixture->includePath('/srv/jellyfin');
    $fixture->askPath('/srv/unclassified');
    $fixture->plan->update(['finalized_at' => null, 'blocked_reason' => 'Plan has unresolved items']);

    $this->actingAs($fixture->user);

    // The client names the field itself, so it can name one that is NOT on the
    // whitelist. updatePlanSchedule must return without touching the plan.
    Livewire::test('pages::servers.plan', ['server' => $fixture->server])
        ->call('updatePlanSchedule', $fixture->plan->id, 'finalized_at', now()->toDateTimeString())
        ->assertOk();

    expect($fixture->plan->fresh()->finalized_at)->toBeNull();

    // Same for the other two fields a crafted call would reach for.
    Livewire::test('pages::servers.plan', ['server' => $fixture->server])
        ->call('updatePlanSchedule', $fixture->plan->id, 'blocked_reason', null)
        ->assertOk();

    expect($fixture->plan->fresh()->blocked_reason)->not->toBeNull();
});

it('S13 finalizes through the UI only when the schedule itself is legal', function (): void {
    $fixture = E2EFixture::make();
    $fixture->includePath('/srv/jellyfin');

    $this->actingAs($fixture->user);

    // An invalid cron is rejected before it is written — otherwise the plan ends
    // up schedule_enabled with a cron nothing can parse.
    Livewire::test('pages::servers.plan', ['server' => $fixture->server])
        ->call('updatePlanSchedule', $fixture->plan->id, 'schedule_cron', 'not a cron')
        ->assertHasErrors('plan.schedule_cron');

    expect($fixture->plan->fresh()->schedule_cron)->toBe('0 2 * * *');
});

it('S14 does not silently drop a REQUIRED plan item whose host path is unknown', function (): void {
    [$fixture, $queued] = e2ePostgresWithFailureArm();

    // A REQUIRED item whose storage item never resolved a host path. Filtering
    // it out of the snapshot argv means the backup reports success while quietly
    // omitting data an operator was told was included.
    $orphan = $fixture->item(
        '/srv/unmounted-volume',
        DataNature::PERSISTENT,
        Tier::CONFIDENT,
        Policy::REQUIRED,
        true,
    );
    $orphan->storageItem->update(['host_path' => null]);

    $thrown = null;
    try {
        app(BackupRunner::class)->run($fixture->server, $fixture->destination, $fixture->plan, $queued);
    } catch (Throwable $e) {
        $thrown = $e;
    }

    // CORRECT BEHAVIOUR: refuse the run rather than under-report it.
    expect($thrown)->not->toBeNull()
        ->and($thrown->getMessage())->toContain('/srv/unmounted-volume')
        ->and($queued->fresh()->status)->toBe(BackupStatus::FAILED);
})->todo('P2-1: BackupRunner::getIncludedPaths() filters null host_paths out of the restic argv, so a REQUIRED item whose storage item has no resolved host_path is silently omitted and the run then reports COMPLETED');

it('S14 records the actual behaviour when a REQUIRED item has no host path', function (): void {
    [$fixture, $queued] = e2ePostgresWithFailureArm();

    $orphan = $fixture->item(
        '/srv/unmounted-volume',
        DataNature::PERSISTENT,
        Tier::CONFIDENT,
        Policy::REQUIRED,
        true,
    );
    $orphan->storageItem->update(['host_path' => null]);

    $backup = app(BackupRunner::class)->run($fixture->server, $fixture->destination, $fixture->plan, $queued);

    $argv = shellWords($fixture->wire->only('/restic\/restic:0.19.1 backup/'));

    // The observable behaviour the todo above is about: the run SUCCEEDS and the
    // missing path appears neither in what was archived nor in the manifest.
    expect($backup->status)->toBe(BackupStatus::COMPLETED)
        ->and(collect($argv)->contains(fn (string $word): bool => str_contains($word, 'unmounted-volume')))->toBeFalse()
        ->and(collect($backup->manifest['snapshot_paths'])->contains(fn (string $path): bool => str_contains($path, 'unmounted-volume')))->toBeFalse()
        // The path that WAS resolvable is still archived, so the scenario is
        // about the omission and not about the run doing nothing.
        ->and(collect($argv)->contains('/srv/jellyfin'))->toBeTrue();
});

it('B2E-17 records restic file and byte totals under the names restic actually uses', function (): void {
    [$fixture, $queued] = e2ePostgresWithFailureArm();

    $backup = app(BackupRunner::class)->run($fixture->server, $fixture->destination, $fixture->plan, $queued);

    // CORRECT BEHAVIOUR: the manifest's totals come from the run, not from zero.
    expect($backup->manifest['snapshot']['total_files'])->toBe(4211)
        ->and($backup->manifest['snapshot']['total_bytes'])->toBe(8_912_345_678);
})->todo('B2E-17: restic\'s summary message calls these total_files_processed/total_bytes_processed; ResticJsonParser::parseResticSummary() reads total_files/total_bytes, so every run records total_files=0 and total_bytes=0 in the manifest');

it('B2E-7 skips one unreachable database instead of aborting the whole run', function (): void {
    $fixture = E2EFixture::make();
    $fixture->includePath('/srv/nextcloud');
    $fixture->includePath('/srv/jellyfin');

    // TWO containers: one Postgres we can dump, one MySQL we cannot.
    $fixture->wire->host->withContainer(
        'pg-main',
        'postgres:16-alpine',
        ['POSTGRES_USER' => 'nextcloud', 'POSTGRES_DB' => 'nextcloud', 'POSTGRES_PASSWORD' => 'pg-secret'],
        [['Source' => '/srv/nextcloud', 'Destination' => '/var/www/html']],
    );
    $fixture->wire->host->withContainer(
        'mysql-main',
        'mysql:8.0',
        ['MYSQL_DATABASE' => 'nextcloud'],
        [['Source' => '/srv/jellyfin', 'Destination' => '/config']],
    );

    $queued = $fixture->queueBackup();

    // CORRECT BEHAVIOUR: one unreachable database is recorded as a skipped dump,
    // the reachable one is still captured, and the run completes.
    $backup = app(BackupRunner::class)->run($fixture->server, $fixture->destination, $fixture->plan, $queued);

    expect($backup->status)->toBe(BackupStatus::COMPLETED)
        ->and($fixture->wire->countMatching('/pg_dump/'))->toBe(1)
        ->and($fixture->wire->countMatching('/mysqldump/'))->toBe(0);
})->todo('B2E-7: DatabaseContainerDetector::deriveMysqlCredentials() reads $env[\'MYSQL_ROOT_PASSWORD\'] with no ?? guard on line 226 (the line above it uses one), so a MySQL container without MYSQL_USER and without MYSQL_ROOT_PASSWORD — the ordinary MYSQL_RANDOM_ROOT_PASSWORD / secret-file deployment — raises ErrorException: Undefined array key and aborts the entire run, taking the other databases\' backups with it');

it('B2E-7 records the actual behaviour when one detected database has no credentials', function (): void {
    $fixture = E2EFixture::make();
    $fixture->includePath('/srv/nextcloud');

    $fixture->wire->host->withContainer(
        'mysql-main',
        'mysql:8.0',
        ['MYSQL_DATABASE' => 'nextcloud'],
        [['Source' => '/srv/nextcloud', 'Destination' => '/var/www/html']],
    );

    $queued = $fixture->queueBackup();

    $thrown = null;
    try {
        app(BackupRunner::class)->run($fixture->server, $fixture->destination, $fixture->plan, $queued);
    } catch (Throwable $e) {
        $thrown = $e;
    }

    // Not a `skipped` dump entry and not a database-level failure — a PHP-level
    // error escaping the detector, which then fails the whole run.
    expect($thrown)->toBeInstanceOf(ErrorException::class)
        ->and($thrown->getMessage())->toContain('MYSQL_ROOT_PASSWORD')
        ->and($queued->fresh()->status)->toBe(BackupStatus::FAILED)
        ->and($fixture->wire->countMatching('/mysqldump/'))->toBe(0);
});

it('B2E-8 resolves a docker-secret style *_FILE credential indirection', function (): void {
    $fixture = E2EFixture::make();
    $fixture->includePath('/srv/nextcloud');

    // The documented docker pattern: the secret lives in a file on the host and
    // the container only learns its path. This is how the official images are
    // configured under Swarm and Compose secrets.
    $fixture->wire->host->withContainer(
        'mysql-main',
        'mysql:8.0',
        ['MYSQL_DATABASE' => 'nextcloud', 'MYSQL_ROOT_PASSWORD_FILE' => '/run/secrets/mysql_root_password'],
        [['Source' => '/srv/nextcloud', 'Destination' => '/var/www/html']],
    );

    $queued = $fixture->queueBackup();
    $backup = app(BackupRunner::class)->run($fixture->server, $fixture->destination, $fixture->plan, $queued);

    // CORRECT BEHAVIOUR: the indirection resolves and the dump runs.
    expect($backup->status)->toBe(BackupStatus::COMPLETED)
        ->and($fixture->wire->countMatching('/mysqldump/'))->toBe(1);
})->todo('B2E-8: the detector reads only POSTGRES_PASSWORD / MYSQL_ROOT_PASSWORD and has no *_FILE indirection, so a Swarm/Compose-secrets deployment is undetectable as a backup target. Masked today by B2E-7 (the unguarded read on the same env array throws first) — fix B2E-7 first or this scenario will still be red');

it('B2E-10 does not let snapshotPaths() fall back to the whole repository on an empty snapshot id', function (): void {
    $fixture = E2EFixture::make();

    // Two snapshots in a repository that has been running for weeks. An
    // unfiltered `snapshots` query returns BOTH, oldest first.
    $fixture->wire->host->recordSnapshot('1111111111111111111111111111111111111111111111111111111111111111', ['/srv/old-app']);
    $fixture->wire->host->recordSnapshot('2222222222222222222222222222222222222222222222222222222222222222', ['/srv/new-app']);

    $paths = app(ResticWrapper::class)->snapshotPaths(
        $fixture->server,
        '',
        ['RESTIC_REPOSITORY' => 's3:https://s3.eu-central-1.amazonaws.com/stratum-backups'],
    );

    // CORRECT BEHAVIOUR: an empty id is refused rather than answered with every
    // snapshot ever taken, which would attribute one run's paths to another.
    expect($paths)->toBe(['/srv/new-app']);
})->todo('B2E-10: ResticWrapper::snapshotPaths() passes an empty snapshot id straight into `restic snapshots  --json`, so an unparseable or missing snapshot id silently returns the OLDEST snapshot\'s paths (the array restic returns is oldest-first and the parser reads [0]) — a run then records another run\'s path set in manifest.snapshot_paths');

it('S15 records a failed dump when the postgres integrity check sidecar exits non-zero', function (): void {
    $fixture = E2EFixture::make();
    $fixture->includePath('/srv/jellyfin');

    $fixture->wire->host->withContainer(
        'pg-main',
        'postgres:16-alpine',
        ['POSTGRES_USER' => 'jellyfin', 'POSTGRES_DB' => 'jellyfin_prod', 'POSTGRES_PASSWORD' => 'pg-secret'],
        [['Source' => '/srv/jellyfin', 'Destination' => '/config']],
    );

    // Script the main pg_dump sidecar to exit cleanly (dump file created)
    $fixture->wire->host->script(
        '/pg_dump/',
        LaunchBehaviour::exitsCleanly(),
    );

    // Script the postgres integrity-check sidecar to exit non-zero
    // (corrupt/truncated archive). The command pattern matches the
    // dynamically-generated pg_restore --list sidecar launch.
    $fixture->wire->host->script(
        '/stratum-integrity-/',
        LaunchBehaviour::exitsWithCode(1, 'pg_restore: error: could not read from archive format'),
    );

    $queued = $fixture->queueBackup();
    $thrown = null;
    try {
        app(BackupRunner::class)->run($fixture->server, $fixture->destination, $fixture->plan, $queued);
    } catch (Throwable $e) {
        $thrown = $e;
    }

    $backup = $queued->fresh();

    // The dump is recorded as failed with an integrity-check reason,
    // and the all-dumps-failed error path is triggered.
    $postgresDump = collect($backup->manifest['db_dumps'])->firstWhere('slug', 'postgres');
    expect($thrown)->toBeInstanceOf(RuntimeException::class)
        ->and($backup->status)->toBe(BackupStatus::FAILED)
        ->and($backup->manifest['error'])->toBe('All detected database dumps failed or were skipped')
        // The per-dump reason is discarded by the all-failed throw, but the
        // manifest db_dumps entry retains the failure detail. Slug is the image slug (postgres).
        ->and($postgresDump['status'])->toBe('failed')
        ->and($postgresDump['reason'])->toContain('Dump integrity check failed');

    // Sidecar cleanup.
    expect($fixture->wire->host->hasContainer('stratum-dump-pg-main'))->toBeFalse();
    expect($fixture->wire->host->hasContainerStartingWith('stratum-integrity-'))->toBeFalse();
});

it('S16 records ok when postgres dump passes integrity check', function (): void {
    $fixture = E2EFixture::make();
    $fixture->includePath('/srv/jellyfin');

    $queued = $fixture->queueBackup();

    $fixture->wire->host->withContainer(
        'pg-main',
        'postgres:16-alpine',
        ['POSTGRES_USER' => 'jellyfin', 'POSTGRES_DB' => 'jellyfin_prod', 'POSTGRES_PASSWORD' => 'pg-secret'],
        [['Source' => '/srv/jellyfin', 'Destination' => '/config']],
    );

    // Script the main pg_dump sidecar to exit cleanly
    $fixture->wire->host->script(
        '/pg_dump/',
        LaunchBehaviour::exitsCleanly(),
    );

    // Script the postgres integrity-check sidecar to exit 0 (valid archive)
    $fixture->wire->host->script(
        '/stratum-integrity-/',
        LaunchBehaviour::exitsCleanly(),
    );

    $backup = app(BackupRunner::class)->run($fixture->server, $fixture->destination, $fixture->plan, $queued);

    // The dump is recorded as ok with its dump_path in the manifest.
    // Slug is the image slug (postgres).
    $postgresDump = collect($backup->manifest['db_dumps'])->firstWhere('slug', 'postgres');
    expect($backup->status)->toBe(BackupStatus::COMPLETED)
        ->and($postgresDump['status'])->toBe('ok')
        ->and(array_key_exists('dump_path', $postgresDump))->toBeTrue();

    // Sidecar cleanup.
    expect($fixture->wire->host->hasContainer('stratum-dump-pg-main'))->toBeFalse();
    expect($fixture->wire->host->hasContainerStartingWith('stratum-integrity-'))->toBeFalse();
});

it('S17 records a failed mysql/mariadb dump when the dump file is zero-byte', function (): void {
    $fixture = E2EFixture::make();
    $fixture->includePath('/srv/jellyfin');

    // MySQL container that produces a zero-byte dump (e.g. empty database)
    $fixture->wire->host->withContainer(
        'mysql-main',
        'mysql:8.0',
        ['MYSQL_DATABASE' => 'jellyfin', 'MYSQL_ROOT_PASSWORD' => 'root-secret'],
        [['Source' => '/srv/jellyfin', 'Destination' => '/config']],
    );

    // Also add a postgres container that will dump successfully, so the run
    // completes and we can inspect the per-dump manifest entry.
    $fixture->wire->host->withContainer(
        'pg-main',
        'postgres:16-alpine',
        ['POSTGRES_USER' => 'jellyfin', 'POSTGRES_DB' => 'jellyfin_prod', 'POSTGRES_PASSWORD' => 'pg-secret'],
        [['Source' => '/srv/jellyfin', 'Destination' => '/config']],
    );

    // The main mysqldump sidecar exits 0 but the dump file is empty.
    // WireHost will model this by having the target path exist as an
    // empty string in the files array, so test -f passes but test -s fails.
    $fixture->wire->host->script(
        '/mysqldump/',
        LaunchBehaviour::exitsCleanly(),
    );

    // pg_dump sidecar exits cleanly (default behaviour).
    $fixture->wire->host->script(
        '/pg_dump/',
        LaunchBehaviour::exitsCleanly(),
    );

    // Postgres integrity check sidecar exits cleanly (default behaviour).
    $fixture->wire->host->script(
        '/stratum-integrity-/',
        LaunchBehaviour::exitsCleanly(),
    );

    $queued = $fixture->queueBackup();

    // Derive the dump file path the same way the engine does:
    //   {staging_dir}/{server_id}/{backup_id}/dumps/{safe_container_name}.dump
    $dumpPath = config('backup.staging_dir')."/{$fixture->server->id}/{$queued->id}/dumps/mysql-main.dump";

    // Mark the dump file as empty (zero-byte) so that test -f passes but
    // test -s (file non-empty check) fails, driving the integrity check failure.
    $fixture->wire->host->markFileAsEmpty($dumpPath);

    $backup = app(BackupRunner::class)->run($fixture->server, $fixture->destination, $fixture->plan, $queued);

    // The run completes because the postgres dump succeeds. The mysql dump
    // is recorded as failed with an integrity-check reason in the manifest.
    // Slug is the image slug (mysql).
    $mysqlDump = collect($backup->manifest['db_dumps'])->firstWhere('slug', 'mysql');
    $postgresDump = collect($backup->manifest['db_dumps'])->firstWhere('slug', 'postgres');
    expect($backup->status)->toBe(BackupStatus::COMPLETED)
        ->and($mysqlDump['status'])->toBe('failed')
        ->and($mysqlDump['reason'])->toContain('Dump integrity check failed')
        // Postgres dump should be ok.
        ->and($postgresDump['status'])->toBe('ok');

    // Sidecar cleanup.
    expect($fixture->wire->host->hasContainer('stratum-dump-mysql-main'))->toBeFalse();
    expect($fixture->wire->host->hasContainer('stratum-dump-pg-main'))->toBeFalse();
});

it('S18 records ok when mysql dump is non-empty', function (): void {
    $fixture = E2EFixture::make();
    $fixture->includePath('/srv/jellyfin');

    // MySQL container with data that produces a non-empty dump
    $fixture->wire->host->withContainer(
        'mysql-main',
        'mysql:8.0',
        ['MYSQL_DATABASE' => 'jellyfin', 'MYSQL_ROOT_PASSWORD' => 'root-secret'],
        [['Source' => '/srv/jellyfin', 'Destination' => '/config']],
    );

    // Script the main mysqldump sidecar to exit cleanly
    $fixture->wire->host->script(
        '/mysqldump/',
        LaunchBehaviour::exitsCleanly(),
    );

    // Ensure the dump file path is marked as existing (non-empty)
    // so test -f passes and test -s also passes.
    $queued = $fixture->queueBackup();

    $backup = app(BackupRunner::class)->run($fixture->server, $fixture->destination, $fixture->plan, $queued);

    // The mysql dump is recorded as ok with its dump_path.
    // Slug is the image slug (mysql).
    $mysqlDump = collect($backup->manifest['db_dumps'])->firstWhere('slug', 'mysql');
    expect($backup->status)->toBe(BackupStatus::COMPLETED)
        ->and($mysqlDump['status'])->toBe('ok')
        ->and(array_key_exists('dump_path', $mysqlDump))->toBeTrue();

    // Sidecar cleanup.
    expect($fixture->wire->host->hasContainer('stratum-dump-mysql-main'))->toBeFalse();
});

it('B2E-10 records the actual behaviour when the snapshot id is empty', function (): void {
    $fixture = E2EFixture::make();

    $fixture->wire->host->recordSnapshot('1111111111111111111111111111111111111111111111111111111111111111', ['/srv/old-app']);
    $fixture->wire->host->recordSnapshot('2222222222222222222222222222222222222222222222222222222222222222', ['/srv/new-app']);

    $paths = app(ResticWrapper::class)->snapshotPaths(
        $fixture->server,
        '',
        ['RESTIC_REPOSITORY' => 's3:https://s3.eu-central-1.amazonaws.com/stratum-backups'],
    );

    // The query really was unfiltered...
    expect($fixture->wire->only('/restic\/restic:0.19.1 snapshots/'))->toContain("snapshots --summary '' --json")
        // ...and the answer is the OLDEST snapshot's paths, silently.
        ->and($paths)->toBe(['/srv/old-app']);
});
