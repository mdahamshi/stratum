<?php

use App\Contracts\CommandResult;
use App\Contracts\ServerExecutor;
use App\Enums\BackupStatus;
use App\Enums\DataNature;
use App\Enums\Policy;
use App\Enums\Tier;
use App\Enums\VerificationRunKind;
use App\Enums\VerificationRunStatus;
use App\Models\Application;
use App\Models\Backup;
use App\Models\BackupPlan;
use App\Models\BackupPlanItem;
use App\Models\Classification;
use App\Models\RecoveryScore;
use App\Models\Report;
use App\Models\Server;
use App\Models\StorageItem;
use App\Models\User;
use App\Models\VerificationRun;
use App\Services\Reports\ReportSnapshotBuilder;
use App\Services\Verification\RecoveryScoreCalculator;
use App\Services\Verification\VerificationCadence;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Queue;
use Mockery;

beforeEach(function (): void {
    $this->user = User::factory()->create();
    $this->otherUser = User::factory()->create();
    $this->server = Server::factory()->create(['user_id' => $this->user->id]);
    $this->calculator = app(RecoveryScoreCalculator::class);
    $this->cadence = app(VerificationCadence::class);
    $this->builder = new ReportSnapshotBuilder($this->calculator, $this->cadence);
});

function createFullFixture(Server $server): void
{
    $application = Application::factory()->create(['server_id' => $server->id]);

    $persistentItem = StorageItem::factory()->forApplication($application, 'persistent_data', '/var/lib/persistent')->create([
        'host_path' => '/var/lib/persistent',
    ]);
    $persistentClassification = Classification::factory()->create([
        'storage_item_id' => $persistentItem->id,
        'data_nature' => DataNature::PERSISTENT,
        'tier' => Tier::EXPLICIT,
    ]);

    $derivedItem = StorageItem::factory()->forApplication($application, 'derived_data', '/var/lib/derived')->create([
        'host_path' => '/var/lib/derived',
    ]);
    $derivedClassification = Classification::factory()->create([
        'storage_item_id' => $derivedItem->id,
        'data_nature' => DataNature::DERIVED,
        'tier' => Tier::CONFIDENT,
    ]);

    $unresolvedItem = StorageItem::factory()->forApplication($application, 'unresolved_data', '/var/lib/unresolved')->create([
        'host_path' => '/var/lib/unresolved',
    ]);
    $unresolvedClassification = Classification::factory()->create([
        'storage_item_id' => $unresolvedItem->id,
        'data_nature' => DataNature::UNRESOLVED,
        'tier' => Tier::UNKNOWN,
    ]);

    $plan = BackupPlan::factory()->create([
        'server_id' => $server->id,
        'finalized_at' => now()->subDay(),
        'blocked_reason' => null,
    ]);

    BackupPlanItem::factory()->create([
        'plan_id' => $plan->id,
        'storage_item_id' => $persistentItem->id,
        'classification_id' => $persistentClassification->id,
        'policy' => Policy::REQUIRED,
    ]);

    BackupPlanItem::factory()->create([
        'plan_id' => $plan->id,
        'storage_item_id' => $derivedItem->id,
        'classification_id' => $derivedClassification->id,
        'policy' => Policy::EXCLUDE,
    ]);

    $backup = Backup::factory()->create([
        'server_id' => $server->id,
        'plan_id' => $plan->id,
        'status' => BackupStatus::COMPLETED,
        'completed_at' => now()->subHour(),
        'manifest' => [
            'db_dumps' => [['status' => 'ok']],
            'snapshot' => ['bytes_added' => 1024, 'total_bytes' => 2048],
            'snapshot_paths' => ['/var/lib/persistent'],
        ],
    ]);

    $restoreTest = VerificationRun::factory()->create([
        'server_id' => $server->id,
        'kind' => VerificationRunKind::RESTORE_TEST,
        'status' => VerificationRunStatus::PASSED,
        'started_at' => now()->subHour()->subMinutes(30),
        'completed_at' => now()->subHour(),
        'rto_seconds' => 1800,
    ]);

    RecoveryScore::factory()->create([
        'server_id' => $server->id,
        'verification_run_id' => $restoreTest->id,
        'backup_completed_score' => 20,
        'db_dump_integrity_score' => 20,
        'persistent_volumes_score' => 20,
        'derived_excluded_score' => 10,
        'restore_safety_score' => 10,
        'verified_restore_score' => 20,
        'staleness_capped' => false,
        'unknown_data_penalty' => 0,
        'total' => 100,
        'calculated_at' => now(),
    ]);
}

function createMinimalFixture(Server $server): void
{
    // No RecoveryScore row - tests omission of score key
}

describe('ReportSnapshotBuilder', function (): void {
    it('allowlist key-set: payload top-level and nested key sets equal the contract exactly', function (): void {
        createFullFixture($this->server);

        $report = $this->builder->build($this->server);

        $payload = $report->payload;

        // Top-level keys must match exactly
        $expectedTopLevel = [
            'score',
            'latest_backup',
            'db_dump',
            'coverage',
            'derived_exclusion',
            'latest_restore_test',
            'limitations',
            'storage',
        ];
        expect(array_keys($payload))->toEqual($expectedTopLevel);

        // Score nested keys
        $expectedScoreKeys = [
            'total',
            'components',
            'staleness_capped',
            'unknown_data_penalty',
        ];
        expect(array_keys($payload['score']))->toEqual($expectedScoreKeys);

        // Components nested keys
        $expectedComponentKeys = [
            'backup',
            'db_dump',
            'persistent_volumes',
            'derived_excluded',
            'restore_safety',
            'verified_restore',
        ];
        expect(array_keys($payload['score']['components']))->toEqual($expectedComponentKeys);

        // Latest backup keys
        expect(array_keys($payload['latest_backup']))->toEqual(['status', 'finished_at']);

        // DB dump keys (only status per contract)
        expect(array_keys($payload['db_dump']))->toEqual(['status']);

        // Coverage keys
        expect(array_keys($payload['coverage']))->toEqual(['persistent', 'derived', 'unresolved']);

        // Derived exclusion keys
        expect(array_keys($payload['derived_exclusion']))->toEqual(['count', 'nature']);

        // Latest restore test keys
        expect(array_keys($payload['latest_restore_test']))->toEqual(['status', 'finished_at', 'rto_seconds']);

        // Limitations is array
        expect($payload['limitations'])->toBeArray();

        // Storage keys (only measured ones present: backup_bytes, transfer_bytes)
        $storageKeys = array_keys($payload['storage']);
        expect(array_diff($storageKeys, ['backup_bytes', 'transfer_bytes']))->toBeEmpty();
    });

    it('measured-only: with no backup/verification rows the corresponding keys are absent, and json_encode contains no identifiers', function (): void {
        createMinimalFixture($this->server);

        $report = $this->builder->build($this->server);

        $payload = $report->payload;

        // Keys that should be omitted when no data
        expect($payload)->not->toHaveKey('latest_backup');
        expect($payload)->not->toHaveKey('db_dump');
        expect($payload)->not->toHaveKey('latest_restore_test');
        expect($payload)->not->toHaveKey('derived_exclusion');

        // Score should be omitted entirely when no RecoveryScore row exists
        expect($payload)->not->toHaveKey('score');

        // Coverage should exist with zero counts
        expect($payload['coverage']['persistent'])->toBe(0);
        expect($payload['coverage']['derived'])->toBe(0);
        expect($payload['coverage']['unresolved'])->toBe(0);

        // JSON should not contain any identifying data
        $json = json_encode($payload);
        expect($json)->not->toContain($this->server->name);
        expect($json)->not->toContain($this->server->hostname);
        expect($json)->not->toMatch('/\d{1,3}\.\d{1,3}\.\d{1,3}\.\d{1,3}/'); // No IP-like
        expect($json)->not->toMatch('/\/[a-zA-Z0-9_\-\/]+/'); // No path-like
    });

    it('snapshot consistency: later backup + score recalculation leaves first report payload byte-identical; second build creates second row', function (): void {
        createFullFixture($this->server);

        $firstReport = $this->builder->build($this->server);
        $firstPayload = $firstReport->payload;
        $firstReportId = $firstReport->id;

        // Create a newer backup and recovery score
        $newerBackup = Backup::factory()->create([
            'server_id' => $this->server->id,
            'status' => BackupStatus::COMPLETED,
            'completed_at' => now()->addHour(),
            'manifest' => [
                'db_dumps' => [['status' => 'ok']],
                'snapshot' => ['bytes_added' => 2048, 'total_bytes' => 4096],
                'snapshot_paths' => ['/var/lib/new-data'],
            ],
        ]);

        RecoveryScore::factory()->create([
            'server_id' => $this->server->id,
            'total' => 95,
            'backup_completed_score' => 20,
            'db_dump_integrity_score' => 20,
            'persistent_volumes_score' => 20,
            'derived_excluded_score' => 10,
            'restore_safety_score' => 10,
            'verified_restore_score' => 15,
            'staleness_capped' => false,
            'unknown_data_penalty' => 0,
            'calculated_at' => now()->addHour(),
        ]);

        // First report's payload should be byte-identical
        $firstReport->refresh();
        expect($firstReport->payload)->toEqual($firstPayload);

        // Second build creates a new row
        $secondReport = $this->builder->build($this->server);
        expect($secondReport->id)->not->toBe($firstReportId);
        expect($secondReport->payload)->not->toEqual($firstPayload);
        expect(Report::query()->where('server_id', $this->server->id)->count())->toBe(2);
    });

    it('no side effects: ServerExecutor fake records zero invocations and no queued jobs exist after build', function (): void {
        Queue::fake();

        // Bind a ServerExecutor fake that records all invocations
        $executed = [];
        $executor = Mockery::mock(ServerExecutor::class);
        $executor->shouldReceive('execute')
            ->andReturnUsing(function ($server, $command) use (&$executed): CommandResult {
                $executed[] = $command;

                return new CommandResult(0, '');
            });
        $executor->shouldReceive('disconnect')->zeroOrMoreTimes();
        app()->instance(ServerExecutor::class, $executor);

        createMinimalFixture($this->server);

        $report = $this->builder->build($this->server);

        // Assert no ServerExecutor calls were made
        expect($executed)->toBeEmpty();

        // Assert no jobs were pushed
        Queue::assertNothingPushed();

        // Assert report was created
        expect($report)->toBeInstanceOf(Report::class);
        expect($report->server_id)->toBe($this->server->id);
    });

    it('authorization: ReportPolicy allows the owning user and denies another user for the same Report instance', function (): void {
        createFullFixture($this->server);

        $report = $this->builder->build($this->server);

        // Owner can view
        expect(Gate::forUser($this->user)->allows('view', $report))->toBeTrue();

        // Other user cannot view
        expect(Gate::forUser($this->otherUser)->denies('view', $report))->toBeTrue();

        // Owner can update/delete
        expect(Gate::forUser($this->user)->allows('update', $report))->toBeTrue();
        expect(Gate::forUser($this->user)->allows('delete', $report))->toBeTrue();

        // Other user cannot update/delete
        expect(Gate::forUser($this->otherUser)->denies('update', $report))->toBeTrue();
        expect(Gate::forUser($this->otherUser)->denies('delete', $report))->toBeTrue();
    });

    it('stratum_version: null when config is null, populated when set', function (): void {
        createMinimalFixture($this->server);

        // Config is null by default
        Config::set('stratum.version', null);
        $reportNull = $this->builder->build($this->server);
        expect($reportNull->stratum_version)->toBeNull();

        // Config is set
        Config::set('stratum.version', '1.2.3');
        $reportSet = $this->builder->build($this->server);
        expect($reportSet->stratum_version)->toBe('1.2.3');
    });
});
