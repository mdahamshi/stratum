<?php

use App\Enums\BackupStatus;
use App\Models\Backup;
use App\Services\Backup\BackupRunner;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\E2E\E2EFixture;
use Tests\Support\E2E\WireFixtures;

use function Tests\Support\E2E\shellWords;

uses(RefreshDatabase::class);

/**
 * Scenarios 1-5 and 15: the pipeline's success paths, end to end over a
 * realistic-wire ServerExecutor.
 *
 * Real production classes throughout — BackupRunner, ResticWrapper,
 * DatabaseDumpEngine, DatabaseContainerDetector, ResticJsonParser — and the real
 * QUEUED -> RUNNING -> COMPLETED row lifecycle. The only substitution is the
 * transport, which is the point: the wire payloads are docker's and restic's own
 * formats, so a parser that only tolerates a hand-rolled fixture fails here.
 */

/**
 * A finalized plan with one PERSISTENT path and a bind-mounted Postgres.
 *
 * @return array{0: E2EFixture, 1: Backup}
 */
function e2ePostgresHappyPath(): array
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

    return [$fixture, $fixture->queueBackup()];
}

it('S1 completes a backup and records the snapshot plus its database dumps in the manifest', function (): void {
    [$fixture, $queued] = e2ePostgresHappyPath();
    $staging = $fixture->stagingDirFor($queued);

    $backup = app(BackupRunner::class)->run($fixture->server, $fixture->destination, $fixture->plan, $queued);

    expect($backup->status)->toBe(BackupStatus::COMPLETED)
        ->and($backup->snapshot_id)->not->toBe('')
        ->and($backup->completed_at)->not->toBeNull()
        ->and($backup->started_at)->not->toBeNull();

    $manifest = $backup->manifest;

    // `files_new` and `bytes_added` ARE restic summary fields, so these carry
    // real values through the parser.
    expect($manifest['snapshot']['snapshot_id'])->toBe($backup->snapshot_id)
        ->and($manifest['snapshot']['files_new'])->toBe(4211)
        ->and($manifest['snapshot']['bytes_added'])->toBe(8_912_345_678)
        ->and($manifest['db_dumps'])->toHaveCount(1)
        ->and($manifest['db_dumps'][0]['status'])->toBe('ok')
        ->and($manifest['db_dumps'][0]['engine'])->toBe('postgres')
        ->and($manifest['db_dumps'][0]['dump_path'])->toBe("{$staging}/pg-main.dump");

    // The dump file restic claims to have snapshotted must be under a root the
    // snapshot actually lists — asserted positionally, because a `toContain`
    // substring check on a path is vacuous (`.ai/rules/general.md`).
    $dumpPath = $manifest['db_dumps'][0]['dump_path'];
    $roots = $manifest['snapshot_paths'];

    expect($roots)->toContain('/srv/jellyfin')
        ->and($roots)->toContain($staging);

    $root = collect($roots)->first(fn (string $r): bool => $dumpPath === $r || str_starts_with($dumpPath, $r.'/'));

    expect($root)->toBe($staging);
});

it('S1 asserts the exact command sequence for a run with one database', function (): void {
    [$fixture, $queued] = e2ePostgresHappyPath();
    $staging = $fixture->stagingDirFor($queued);
    $serverId = $fixture->server->id;
    $backupId = $queued->id;
    $sidecar = "stratum-dump-{$backupId}-pg-main";

    $backup = app(BackupRunner::class)->run($fixture->server, $fixture->destination, $fixture->plan, $queued);

    $commands = $fixture->wire->commands();

    // 0. Pre-create the dumps staging directory as the SSH user (docker creates
    //    nonexistent bind-mount sources as root, which broke the non-root compose
    //    mkdir and cleanup rm -rf). Routed through RootTree: uid/gid probes
    //    followed by the root-container preparation command.
    expect($commands[0])->toBe('id -u')
        ->and($commands[1])->toBe('id -g')
        ->and($commands[2])->toStartWith('docker run --rm')
        ->and($commands[2])->toContain('--entrypoint sh');

    // 1. Detection: the ID list first, then ONE inspect per line of JSON.
    //    Splitting the JSON on whitespace instead would fragment it (see the
    //    comment on BackupRunner::detectDatabases).
    expect($commands[3])->toBe('docker ps -q')
        ->and($commands[4])->toStartWith("docker inspect --format '{{json .}}' ")
        ->and($commands[4])->toEndWith(WireFixtures::containerId('app:pg-main'));

    // 2. The dump sidecar: named after the TARGET CONTAINER (not the image
    //    slug — two postgres containers share slug `postgres`), pre-cleaned,
    //    joined to the target's network namespace, and shell-quoting its
    //    credentials.
    $launch = $fixture->wire->only("/^docker run -d --name {$sidecar} /");

    expect($launch)->toBe(
        "docker run -d --name {$sidecar} --network container:".WireFixtures::containerId('app:pg-main')." -v '{$staging}':/dumps -e PGPASSWORD='pg-secret-value' postgres:16-alpine sh -c 'pg_dump -h 127.0.0.1 -U '\''jellyfin'\'' -d '\''jellyfin_prod'\'' -Fc -f /dumps/pg-main.dump'"
    );

    expect($commands)
        ->toContain("docker rm -f {$sidecar} 2>/dev/null || true")
        ->toContain("docker inspect --format '{{json .State}}' {$sidecar}")
        ->toContain("test -f '{$staging}/pg-main.dump' && echo OK")
        // The sidecar is torn down in `finally`, so no dump sidecar survives.
        ->toContain("docker rm -f {$sidecar} 2>/dev/null || true");

    // 3. restic: one sidecar for the backup, one for the snapshot listing, both
    //    tagged `--host 'stratum-<serverId>'` so per-host retention works.
    $restic = $fixture->wire->only('/restic\/restic:0.19.1 backup --json/');

    $composeStaging = "/var/tmp/stratum/{$serverId}/{$backupId}/compose";

    expect($restic)->toBe(
        "docker run -d --name stratum-restic-{$serverId}-{$backupId}"
        ." -e RESTIC_REPOSITORY='s3:https://s3.eu-central-1.amazonaws.com/stratum-backups/server-{$serverId}'"
        ." -e RESTIC_PASSWORD='restic-repo-password'"
        ." -e AWS_ACCESS_KEY_ID='AKIAIOSFODNN7EXAMPLE'"
        ." -e AWS_SECRET_ACCESS_KEY='wJalrXUtnFEMI/K7MDENG/bPxRfiCYEXAMPLEKEY'"
        ." -e AWS_DEFAULT_REGION='us-east-1'"
        ." -v '/srv/jellyfin':'/srv/jellyfin':ro"
        ." -v '/var/lib/postgresql/data':'/var/lib/postgresql/data':ro"
        ." -v '{$staging}':'{$staging}':ro"
        ." -v '{$composeStaging}':'{$composeStaging}':ro"
        ." restic/restic:0.19.1 backup --json --host 'stratum-{$serverId}'"
        ." '/srv/jellyfin' '/var/lib/postgresql/data' '{$staging}' '{$composeStaging}'"
    );

    // 4. The snapshot listing is asked for BY ID — an unfiltered `snapshots
    //    --json` returns every snapshot and parseSnapshotPaths reads [0],
    //    which would be the oldest (B2E-10).
    expect($fixture->wire->only('/restic\/restic:0.19.1 snapshots/'))
        ->toEndWith("restic/restic:0.19.1 snapshots --summary '{$backup->snapshot_id}' --json");

    // 5. The staging dir is removed, and only the run's own subdirectory.
    $runDir = "/var/tmp/stratum/{$serverId}/{$backupId}";
    expect($commands)
        ->toContain("docker run --rm -v '{$runDir}':'{$runDir}' --entrypoint rm 'restic/restic:0.19.1' -rf '{$staging}'")
        ->not->toContain("docker run --rm -v '/var/tmp/stratum':'/var/tmp/stratum' --entrypoint rm 'restic/restic:0.19.1' -rf '/var/tmp/stratum'");
});

it('S2 detects a database among several running containers and ignores the non-database ones', function (): void {
    $fixture = E2EFixture::make();
    $fixture->includePath('/srv/jellyfin');
    $fixture->wire->host
        ->withContainer('jellyfin', 'lscr.io/linuxserver/jellyfin:latest', [], [
            ['Source' => '/srv/jellyfin', 'Destination' => '/config'],
        ])
        ->withContainer('nginx-proxy', 'nginx:alpine')
        ->withContainer('immich-server', 'ghcr.io/immich-app/immich-server:release', [], [
            ['Source' => '/srv/immich', 'Destination' => '/usr/src/app/upload'],
        ])
        ->withContainer('mysql-writer', 'mysql:8.0', [
            'MYSQL_DATABASE' => 'immich',
            'MYSQL_USER' => 'immich',
            'MYSQL_PASSWORD' => 'mysql-secret-value',
        ]);

    $queued = $fixture->queueBackup();

    $backup = app(BackupRunner::class)->run($fixture->server, $fixture->destination, $fixture->plan, $queued);

    expect($backup->status)->toBe(BackupStatus::COMPLETED);

    $dumps = $backup->manifest['db_dumps'];

    expect($dumps)->toHaveCount(1)
        ->and($dumps[0]['engine'])->toBe('mysql')
        ->and($dumps[0]['status'])->toBe('ok');

    // Detection is IMAGE-driven: only the `mysql:8.0` container was dumped.
    // `jellyfin`, `nginx-proxy` and `immich-server` contribute no dump, and only
    // the mysql sidecar was ever launched.
    expect($fixture->wire->countMatching('/^docker run -d --name stratum-dump-/'))->toBe(1)
        ->and($fixture->wire->only('/^docker run -d --name stratum-dump-/'))->toEndWith("> /dumps/mysql-writer.dump'");

    // The engine and image slug travel in the manifest so an operator can see
    // WHY a container was treated as a database.
    expect($dumps[0]['slug'])->toBe('mysql');
});

it('S2 edge: a container NAMED like a database is not treated as one when its image is not', function (): void {
    $fixture = E2EFixture::make();
    $fixture->includePath('/srv/photos');
    $fixture->wire->host->withContainer(
        'postgres-backup-runner',
        'nginx:alpine',
        ['POSTGRES_PASSWORD' => 'looks-credible-but-is-not-a-database'],
        [['Source' => '/srv/photos', 'Destination' => '/data']],
    );

    $queued = $fixture->queueBackup();

    $backup = app(BackupRunner::class)->run($fixture->server, $fixture->destination, $fixture->plan, $queued);

    // The name is the decoy: detection keys on the IMAGE slug. A name-driven
    // implementation would have launched a pg_dump sidecar against nginx and
    // recorded a failed dump.
    expect($backup->status)->toBe(BackupStatus::COMPLETED)
        ->and($backup->manifest['db_dumps'])->toBe([])
        ->and($fixture->wire->countMatching('/^docker run -d --name stratum-dump-/'))->toBe(0)
        ->and($fixture->wire->countMatching('/pg_dump|mysqldump/'))->toBe(0);
});

it('S2 spec-ambiguity edge: an image whose slug merely STARTS with a db name is treated as that database', function (): void {
    $fixture = E2EFixture::make();
    $fixture->includePath('/srv/photos');
    $fixture->wire->host->withContainer(
        'photo-exporter',
        'ghcr.io/acme/postgres-runner:1.2.0',
        ['POSTGRES_PASSWORD' => 'a-writer-service-password'],
        [['Source' => '/srv/photos', 'Destination' => '/out']],
    );

    $queued = $fixture->queueBackup();

    $backup = app(BackupRunner::class)->run($fixture->server, $fixture->destination, $fixture->plan, $queued);

    // Documented as an ambiguity, not a defect: detectEngine() is the declared
    // single source of truth and it matches on the slug PREFIX, so a service
    // image called postgres-runner resolves to the postgres engine. Recorded
    // here so the review can decide the rule rather than the test deciding it.
    expect($backup->manifest['db_dumps'][0]['engine'])->toBe('postgres')
        ->and($fixture->wire->only('/^docker run -d --name stratum-dump-/'))
        ->toEndWith("sh -c 'pg_dump -h 127.0.0.1 -U '\''postgres'\'' -d '\''photo-exporter'\'' -Fc -f /dumps/photo-exporter.dump'");
});

it('S3 gives two same-image database containers separate dump files that never overwrite each other', function (): void {
    $fixture = E2EFixture::make();
    $fixture->includePath('/srv/jellyfin');

    // Both are `postgres:16-alpine`, so their image slug — the obvious
    // identity — is identical for both.
    $fixture->wire->host
        ->withContainer('pg-main', 'postgres:16-alpine', [
            'POSTGRES_DB' => 'jellyfin',
            'POSTGRES_PASSWORD' => 'main-password',
        ])
        ->withContainer('pg-analytics', 'postgres:16-alpine', [
            'POSTGRES_DB' => 'analytics',
            'POSTGRES_PASSWORD' => 'analytics-password',
        ]);

    $queued = $fixture->queueBackup();

    $backup = app(BackupRunner::class)->run($fixture->server, $fixture->destination, $fixture->plan, $queued);

    expect($backup->status)->toBe(BackupStatus::COMPLETED);

    $dumps = $backup->manifest['db_dumps'];

    expect($dumps)->toHaveCount(2);

    $paths = collect($dumps)->pluck('dump_path')->all();

    // Distinct files, distinct sidecar names, both present in one snapshot.
    expect($paths)->toHaveCount(2)
        ->and(array_unique($paths))->toHaveCount(2);

    expect($fixture->wire->find('/^docker run -d --name stratum-dump-/'))->toHaveCount(2);

    // The shared slug is the trap: keying dumps by it would collide both
    // sidecars onto one name, and the second pre-clean `docker rm -f` would
    // kill the first sidecar mid-dump.
    expect(collect($dumps)->pluck('slug')->unique()->all())->toBe(['postgres']);

    // Each sidecar's staging file is verified under its OWN name — set
    // equality, because discovery order is not what this scenario is about and
    // an index-based assertion would couple it to docker's return order.
    $probed = collect($fixture->wire->find('/^test -f /'))
        ->map(fn (string $command): string => basename(shellWords($command)[2]))
        ->sort()
        ->values()
        ->all();

    expect($fixture->wire->find('/^test -f /'))->toHaveCount(2)
        ->and($probed)->toBe(['pg-analytics.dump', 'pg-main.dump']);
});

it('S5 quotes database credentials so shell metacharacters cannot execute', function (): void {
    $fixture = E2EFixture::make();
    $fixture->includePath('/srv/app');

    // A password carrying a space, a command separator, a command substitution
    // and a glob. Unquoted, `sh -c` would run `rm -rf /`.
    $nasty = 'pa ss; rm -rf / ; echo $(whoami) `id` *';

    $fixture->wire->host->withContainer('pg-main', 'postgres:16-alpine', [
        'POSTGRES_USER' => 'app user',
        'POSTGRES_DB' => 'app db',
        'POSTGRES_PASSWORD' => $nasty,
    ]);

    $queued = $fixture->queueBackup();

    $backup = app(BackupRunner::class)->run($fixture->server, $fixture->destination, $fixture->plan, $queued);

    expect($backup->status)->toBe(BackupStatus::COMPLETED);

    $launch = $fixture->wire->only('/^docker run -d --name stratum-dump-/');

    // Single-quoted, so the value is one shell word. `;`, `$( )`, backticks and
    // the glob are inert.
    expect($launch)
        ->toContain("-e PGPASSWORD='{$nasty}'")
        ->toContain("-U '\''app user'\''")
        ->toContain("-d '\''app db'\''");

    // The load-bearing check, in two passes because there are two shells.
    //
    // Pass 1 — the SSH shell: the credential must be ONE argv word, so `;`,
    // `$( )`, backticks and the glob are data rather than syntax. A substring
    // assertion would pass even if the value could break out of its quotes.
    $outer = shellWords($launch);
    $credentials = array_values(array_filter(
        $outer,
        fn (string $word): bool => str_starts_with($word, 'PGPASSWORD='),
    ));

    expect($credentials)->toBe(["PGPASSWORD={$nasty}"]);

    // Pass 2 — the shell `sh -c` re-runs on the script, so the database name and
    // user with a space in them must ALSO survive one word there.
    $script = end($outer);
    $inner = shellWords($script);

    expect($script)->toStartWith('pg_dump ')
        ->and(array_search('-U', $inner, true))->toBe(3)
        ->and($inner[4])->toBe('app user')
        ->and($inner[5])->toBe('-d')
        ->and($inner[6])->toBe('app db')
        ->and($inner[7])->toBe('-Fc');

    // And the run only ever issued the shell commands the pipeline
    // issues — nothing injected its way onto the wire.
    $shellShaped = array_values(array_filter(
        $fixture->wire->commands(),
        fn (string $command): bool => ! str_starts_with($command, 'docker '),
    ));

    // This scenario has NO compose apps. The dumps staging dir is pre-created
    // via RootTree (id -u, id -g, then a docker run), then compose staging
    // creates the base mkdir -p (no project mkdir). Cleanup runs for both
    // staging and compose dirs via RootTree (docker run --entrypoint rm, not
    // shell rm -rf, so they are filtered out as docker commands). The engine
    // locks the finished dump down with chmod 0600 right after the dump, then
    // verifies it with test -f.
    expect($shellShaped)->toHaveCount(5)
        ->and(collect($shellShaped)->filter(fn (string $c) => str_starts_with($c, 'id -')))->toHaveCount(2)
        ->and(collect($shellShaped)->filter(fn (string $c) => str_starts_with($c, 'mkdir -p ')))->toHaveCount(1)
        ->and(collect($shellShaped)->filter(fn (string $c) => str_starts_with($c, 'chmod 0600 ')))->toHaveCount(1)
        ->and(collect($shellShaped)->filter(fn (string $c) => str_starts_with($c, 'test -f ')))->toHaveCount(1)
        ->and(collect($shellShaped)->filter(fn (string $c) => str_starts_with($c, 'rm -rf ')))->toHaveCount(0);
});

it('S5 edge: a password containing a single quote is escaped, not terminated', function (): void {
    $fixture = E2EFixture::make();
    $fixture->includePath('/srv/app');

    $nasty = "o'brien; rm -rf /";

    $fixture->wire->host->withContainer('pg-main', 'postgres:16-alpine', [
        'POSTGRES_PASSWORD' => $nasty,
    ]);

    $queued = $fixture->queueBackup();

    $backup = app(BackupRunner::class)->run($fixture->server, $fixture->destination, $fixture->plan, $queued);

    expect($backup->status)->toBe(BackupStatus::COMPLETED);

    // `'` becomes `'\''`: close, escaped quote, reopen. A naive `str_replace`
    // or a double-quote wrapper would leave the value able to break out.
    expect($fixture->wire->only('/^docker run -d --name stratum-dump-/'))
        ->toContain("-e PGPASSWORD='o'\''brien; rm -rf /'");
});

it('S15 refuses a plan whose included paths nest inside one another, naming both', function (): void {
    $fixture = E2EFixture::make();
    $fixture->includePath('/srv/jellyfin');
    $fixture->includePath('/srv/jellyfin/cache');

    $queued = $fixture->queueBackup();

    expect(fn () => app(BackupRunner::class)->run($fixture->server, $fixture->destination, $fixture->plan, $queued))
        ->toThrow(LogicException::class, 'Included path /srv/jellyfin/cache is a path-boundary descendant of included path /srv/jellyfin');

    // Rejected BEFORE the wire: a nested-path plan must not have snapshotted
    // the parent twice, which is the harm the guard exists to prevent.
    expect($fixture->wire->countMatching('/restic\/restic:0.19.1 backup/'))->toBe(0)
        ->and($queued->fresh()->status)->toBe(BackupStatus::FAILED);
});

it('S15 refuses two plan items pointing at the same host path', function (): void {
    $fixture = E2EFixture::make();
    $fixture->includePath('/srv/jellyfin');
    $fixture->includePath('/srv/jellyfin');

    expect(fn () => app(BackupRunner::class)->run($fixture->server, $fixture->destination, $fixture->plan))
        ->toThrow(LogicException::class, '/srv/jellyfin is a path-boundary descendant of included path /srv/jellyfin');
});

it('S15 edge: sibling paths sharing a string prefix are both snapshotted', function (): void {
    $fixture = E2EFixture::make();
    $fixture->includePath('/data');
    $fixture->includePath('/database');

    $queued = $fixture->queueBackup();

    $backup = app(BackupRunner::class)->run($fixture->server, $fixture->destination, $fixture->plan, $queued);

    expect($backup->status)->toBe(BackupStatus::COMPLETED);

    // Anchored, not substring: `/data` appears in the argv, and `/database`
    // does NOT contain `/data` — a substring assertion here would pass for the
    // wrong reason.
    $launch = $fixture->wire->only('/restic\/restic:0.19.1 backup --json/');

    $composeStaging = "/var/tmp/stratum/{$fixture->server->id}/{$queued->id}/compose";

    expect($launch)->toEndWith(
        "backup --json --host 'stratum-{$fixture->server->id}' '/data' '/database' '".$fixture->stagingDirFor($queued)."' '{$composeStaging}'"
    );
});
