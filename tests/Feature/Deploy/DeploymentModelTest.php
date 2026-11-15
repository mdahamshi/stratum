<?php

namespace Tests\Feature\Deploy;

use App\Enums\DeploymentPhase;
use App\Enums\DeploymentStatus;
use App\Models\Deployment;
use App\Models\Restore;
use App\Support\Database\EnumCheckConstraints;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class DeploymentModelTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Check if a CHECK constraint exists on a table.
     */
    private function constraintExists(string $table, string $constraint): bool
    {
        $driver = DB::connection()->getDriverName();

        if ($driver === 'pgsql') {
            $row = DB::selectOne(
                'select exists (select 1 from pg_constraint where conname = ? and conrelid = ?::regclass) as constraint_exists',
                [$constraint, $table],
            );

            return (bool) ($row->constraint_exists ?? false);
        }

        $row = DB::selectOne(
            'select exists (select 1 from information_schema.TABLE_CONSTRAINTS where TABLE_SCHEMA = ? and TABLE_NAME = ? and CONSTRAINT_NAME = ?) as constraint_exists',
            [DB::connection()->getDatabaseName(), $table, $constraint],
        );

        return (bool) ($row->constraint_exists ?? false);
    }

    public function test_default_status_is_pending_from_schema_default(): void
    {
        $restore = Restore::factory()->create();

        // Create a deployment WITHOUT setting status - relies on DB schema default
        $deployment = Deployment::create([
            'restore_id' => $restore->id,
            'project' => 'test-schema-default',
        ]);

        // Refresh from database to get the actual stored value
        $deployment->refresh();

        // Assert the database default 'pending' was applied
        $this->assertEquals('pending', $deployment->status->value);
        $this->assertInstanceOf(DeploymentStatus::class, $deployment->status);
        $this->assertEquals(DeploymentStatus::PENDING, $deployment->status);
    }

    public function test_factory_default_status_is_pending(): void
    {
        $restore = Restore::factory()->create();

        $deployment = Deployment::factory()->create([
            'restore_id' => $restore->id,
        ]);

        $this->assertInstanceOf(DeploymentStatus::class, $deployment->status);
        $this->assertEquals(DeploymentStatus::PENDING, $deployment->status);
        $this->assertEquals('pending', $deployment->status->value);
    }

    public function test_status_and_phase_cast_to_enums(): void
    {
        $restore = Restore::factory()->create();

        $deployment = Deployment::factory()->create([
            'restore_id' => $restore->id,
            'status' => DeploymentStatus::RUNNING,
            'phase' => DeploymentPhase::VOLUMES,
        ]);

        $this->assertInstanceOf(DeploymentStatus::class, $deployment->status);
        $this->assertEquals(DeploymentStatus::RUNNING, $deployment->status);

        $this->assertInstanceOf(DeploymentPhase::class, $deployment->phase);
        $this->assertEquals(DeploymentPhase::VOLUMES, $deployment->phase);

        // Test all status cases can be cast
        foreach (DeploymentStatus::cases() as $status) {
            $d = Deployment::factory()->create([
                'restore_id' => $restore->id,
                'status' => $status,
                'project' => 'test-'.$status->value,
            ]);
            $this->assertInstanceOf(DeploymentStatus::class, $d->status);
            $this->assertEquals($status, $d->status);
        }

        // Test all phase cases can be cast
        foreach (DeploymentPhase::cases() as $phase) {
            $d = Deployment::factory()->create([
                'restore_id' => $restore->id,
                'phase' => $phase,
                'project' => 'test-'.$phase->value,
            ]);
            $this->assertInstanceOf(DeploymentPhase::class, $d->phase);
            $this->assertEquals($phase, $d->phase);
        }
    }

    public function test_deploy_after_restore_defaults_false_and_casts_to_bool(): void
    {
        $restore = Restore::factory()->create();

        $this->assertFalse($restore->deploy_after_restore);
        $this->assertIsBool($restore->deploy_after_restore);

        $restoreWithTrue = Restore::factory()->create([
            'deploy_after_restore' => true,
        ]);

        $this->assertTrue($restoreWithTrue->deploy_after_restore);
        $this->assertIsBool($restoreWithTrue->deploy_after_restore);
    }

    public function test_duplicate_restore_id_project_throws(): void
    {
        $restore = Restore::factory()->create();

        Deployment::factory()->create([
            'restore_id' => $restore->id,
            'project' => 'my-project',
        ]);

        $this->expectException(QueryException::class);
        // SQLite uses 'UNIQUE constraint failed', PostgreSQL uses 'duplicate key value violates unique constraint'
        Deployment::factory()->create([
            'restore_id' => $restore->id,
            'project' => 'my-project',
        ]);
    }

    public function test_deleting_restore_cascades_deployment_rows(): void
    {
        $restore = Restore::factory()->create();

        $deployment1 = Deployment::factory()->create([
            'restore_id' => $restore->id,
            'project' => 'project-1',
        ]);

        $deployment2 = Deployment::factory()->create([
            'restore_id' => $restore->id,
            'project' => 'project-2',
        ]);

        $this->assertDatabaseHas('deployments', ['id' => $deployment1->id]);
        $this->assertDatabaseHas('deployments', ['id' => $deployment2->id]);

        $restore->delete();

        $this->assertDatabaseMissing('deployments', ['id' => $deployment1->id]);
        $this->assertDatabaseMissing('deployments', ['id' => $deployment2->id]);
    }

    public function test_check_constraints_exist_after_migration(): void
    {
        $driver = DB::connection()->getDriverName();

        if ($driver === 'sqlite') {
            $this->markTestSkipped('SQLite does not enforce CHECK constraints');
        }

        // Assert the named check constraints exist after migration runs
        $this->assertTrue(
            $this->constraintExists('deployments', EnumCheckConstraints::constraintName('deployments', 'status')),
            'chk_deployments_status constraint should exist'
        );

        $this->assertTrue(
            $this->constraintExists('deployments', EnumCheckConstraints::constraintName('deployments', 'phase')),
            'chk_deployments_phase constraint should exist'
        );
    }

    public function test_check_constraints_reject_invalid_status(): void
    {
        $restore = Restore::factory()->create();

        $driver = DB::connection()->getDriverName();

        if ($driver === 'sqlite') {
            // SQLite doesn't enforce CHECK constraints by default in some configurations
            $this->markTestSkipped('SQLite does not enforce CHECK constraints');
        }

        // Test at database level to bypass model enum casting
        expect(fn () => DB::insert('insert into deployments (restore_id, project, status) values (?, ?, ?)', [
            $restore->id,
            'test-bogus-status',
            'bogus',
        ]))->toThrow(QueryException::class);
    }

    public function test_check_constraints_reject_invalid_phase(): void
    {
        $restore = Restore::factory()->create();

        $driver = DB::connection()->getDriverName();

        if ($driver === 'sqlite') {
            // SQLite doesn't enforce CHECK constraints by default in some configurations
            $this->markTestSkipped('SQLite does not enforce CHECK constraints');
        }

        // Test at database level to bypass model enum casting
        expect(fn () => DB::insert('insert into deployments (restore_id, project, phase) values (?, ?, ?)', [
            $restore->id,
            'test-bogus-phase',
            'bogus',
        ]))->toThrow(QueryException::class);
    }

    public function test_factory_creates_valid_rows(): void
    {
        $restore = Restore::factory()->create();

        $deployment = Deployment::factory()->create([
            'restore_id' => $restore->id,
        ]);

        $this->assertNotNull($deployment->id);
        $this->assertNotNull($deployment->restore_id);
        $this->assertEquals($restore->id, $deployment->restore_id);
        $this->assertNotEmpty($deployment->project);
        $this->assertInstanceOf(DeploymentStatus::class, $deployment->status);
        $this->assertEquals(DeploymentStatus::PENDING, $deployment->status);
        $this->assertNull($deployment->phase);
        $this->assertNull($deployment->deploy_path);
        $this->assertNull($deployment->error);
        $this->assertNull($deployment->log_tail);
        $this->assertNull($deployment->started_at);
        $this->assertNull($deployment->completed_at);
        $this->assertNotNull($deployment->created_at);
        $this->assertNotNull($deployment->updated_at);
    }

    public function test_skipped_status_persists_without_check_constraint_violation(): void
    {
        $restore = Restore::factory()->create();

        $driver = DB::connection()->getDriverName();

        if ($driver === 'sqlite') {
            $this->markTestSkipped('SQLite does not enforce CHECK constraints');
        }

        // Create a deployment with SKIPPED status directly via DB to test constraint
        $deployment = Deployment::factory()->create([
            'restore_id' => $restore->id,
            'project' => 'test-skipped',
            'status' => DeploymentStatus::SKIPPED,
            'error' => 'Already running: postgresql-x',
            'completed_at' => now(),
        ]);

        $this->assertInstanceOf(DeploymentStatus::class, $deployment->status);
        $this->assertEquals(DeploymentStatus::SKIPPED, $deployment->status);
        $this->assertEquals('skipped', $deployment->status->value);
        $this->assertEquals('Already running: postgresql-x', $deployment->error);
        $this->assertNotNull($deployment->completed_at);
    }

    public function test_restore_deployments_relationship_works(): void
    {
        $restore = Restore::factory()->create();

        $deployment1 = Deployment::factory()->create([
            'restore_id' => $restore->id,
            'project' => 'project-1',
        ]);

        $deployment2 = Deployment::factory()->create([
            'restore_id' => $restore->id,
            'project' => 'project-2',
        ]);

        $deployments = $restore->deployments;

        $this->assertCount(2, $deployments);
        $this->assertEquals($deployment1->id, $deployments[0]->id);
        $this->assertEquals($deployment2->id, $deployments[1]->id);
    }
}
