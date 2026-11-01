<?php

namespace Tests\Support\E2E;

use App\Enums\BackupStatus;
use App\Enums\DataNature;
use App\Enums\Policy;
use App\Enums\Tier;
use App\Models\Backup;
use App\Models\BackupDestination;
use App\Models\BackupPlan;
use App\Models\BackupPlanItem;
use App\Models\BackupRepository;
use App\Models\Classification;
use App\Models\Server;
use App\Models\StorageItem;
use App\Models\User;

/**
 * The domain half of a scenario: the rows a real dispatch would have created.
 *
 * A QUEUED backup row is created explicitly rather than left to BackupRunner so
 * the scenario knows its ID up front — which is what makes the staging directory
 * ({staging_dir}/{serverId}/{backupId}/dumps) assertable as a concrete path
 * instead of a shape.
 */
final class E2EFixture
{
    public readonly User $user;

    public readonly Server $server;

    public readonly BackupDestination $destination;

    public readonly BackupPlan $plan;

    public readonly RealisticWireExecutor $wire;

    private function __construct()
    {
        $this->wire = (new RealisticWireExecutor)->bind();

        // One millisecond between polls instead of the 5s production default:
        // the timeline, not the sleep, is what these scenarios assert, and the
        // production poll budget is exercised on its own terms where it matters.
        config(['backup.poll_interval_ms' => 1]);

        $this->user = User::factory()->create();
        $this->server = Server::factory()->create(['user_id' => $this->user->id]);
        $this->destination = BackupDestination::factory()->create([
            'user_id' => $this->user->id,
            'driver' => 's3',
            'endpoint' => 'https://s3.eu-central-1.amazonaws.com',
            'bucket' => 'stratum-backups',
            'access_key' => 'AKIAIOSFODNN7EXAMPLE',
            'secret_key' => 'wJalrXUtnFEMI/K7MDENG/bPxRfiCYEXAMPLEKEY',
            'repository' => '',
            'repository_password' => 'restic-repo-password',
            'region' => null,
        ]);
        $this->server->update(['preferred_backup_destination_id' => $this->destination->id]);

        $this->repository = BackupRepository::create([
            'backup_destination_id' => $this->destination->id,
            'server_id' => $this->server->id,
            'path' => 'server-'.$this->server->id,
            'repository_password' => 'restic-repo-password',
            'keep_daily' => 7,
            'keep_weekly' => 4,
            'keep_monthly' => 12,
        ]);

        $this->plan = BackupPlan::factory()->create([
            'server_id' => $this->server->id,
            'finalized_at' => now()->subDay(),
            'blocked_reason' => null,
            'schedule_enabled' => true,
            'schedule_cron' => '0 2 * * *',
            'schedule_timezone' => null,
        ]);
    }

    public static function make(): self
    {
        return new self;
    }

    /**
     * An INCLUDED plan item for a host path, with the classification that
     * produced its policy (PERSISTENT/CONFIDENT -> REQUIRED by backup-model §1).
     */
    public function includePath(
        string $hostPath,
        DataNature $nature = DataNature::PERSISTENT,
        Tier $tier = Tier::CONFIDENT,
        ?Policy $policy = null,
    ): BackupPlanItem {
        return $this->item($hostPath, $nature, $tier, $policy ?? Policy::REQUIRED, true);
    }

    /** An EXCLUDED plan item — the derived-data arm of the score. */
    public function excludePath(string $hostPath): BackupPlanItem
    {
        return $this->item($hostPath, DataNature::DERIVED, Tier::CONFIDENT, Policy::EXCLUDE, false);
    }

    /** An ASK item — the reason a plan cannot be finalized (backup-model §1). */
    public function askPath(string $hostPath): BackupPlanItem
    {
        return $this->item($hostPath, DataNature::UNRESOLVED, Tier::UNKNOWN, Policy::ASK, false);
    }

    public function item(
        string $hostPath,
        DataNature $nature,
        Tier $tier,
        Policy $policy,
        bool $included,
    ): BackupPlanItem {
        $classification = Classification::factory()->create([
            'data_nature' => $nature,
            'tier' => $tier,
        ]);

        $storageItem = StorageItem::factory()->create([
            'server_id' => $this->server->id,
            'name' => basename($hostPath),
            'mount_path' => $hostPath,
            'host_path' => $hostPath,
        ]);

        return BackupPlanItem::factory()->create([
            'plan_id' => $this->plan->id,
            'storage_item_id' => $storageItem->id,
            'classification_id' => $classification->id,
            'policy' => $policy,
            'included' => $included,
        ]);
    }

    /**
     * The QUEUED row a dispatch site creates before handing off to
     * RunBackupPlanJob. Adoption of this exact row is part of the pipeline the
     * scenarios assert, so the runner is handed it rather than creating its own.
     */
    public function queueBackup(array $overrides = []): Backup
    {
        return Backup::create(array_merge([
            'server_id' => $this->server->id,
            'plan_id' => $this->plan->id,
            'destination_id' => $this->destination->id,
            'repository_id' => $this->repository->id,
            'status' => BackupStatus::QUEUED,
            'manifest' => ['db_dumps' => [], 'snapshot' => null],
        ], $overrides));
    }

    /** The staging directory BackupRunner will build for a run, derived not guessed. */
    public function stagingDirFor(Backup $backup): string
    {
        return config('backup.staging_dir')."/{$this->server->id}/{$backup->id}/dumps";
    }

    /** The restore base directory the fresh-location rule (architecture rule 9) builds under. */
    public function restoreBaseDir(): string
    {
        return config('restore.base_dir');
    }
}
