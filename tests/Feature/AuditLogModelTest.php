<?php

namespace Tests\Feature;

use App\Enums\AuditAction;
use App\Enums\AuditResult;
use App\Models\AuditLog;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class AuditLogModelTest extends TestCase
{
    use RefreshDatabase;

    public function test_migration_creates_audit_logs_table_with_all_columns_and_indexes(): void
    {
        // Check columns exist by creating a record
        $auditLog = AuditLog::factory()->create();

        $this->assertDatabaseHas('audit_logs', [
            'id' => $auditLog->id,
            'user_id' => $auditLog->user_id,
            'action' => $auditLog->action->value,
            'resource_type' => $auditLog->resource_type,
            'resource_id' => $auditLog->resource_id,
            'resource_label' => $auditLog->resource_label,
            'ip_address' => $auditLog->ip_address,
            'result' => $auditLog->result->value,
        ]);

        // Verify columns exist using Laravel's Schema facade (PostgreSQL compatible)
        $columns = Schema::getColumnListing('audit_logs');
        $this->assertContains('user_id', $columns);
        $this->assertContains('action', $columns);
        $this->assertContains('resource_type', $columns);
        $this->assertContains('resource_id', $columns);
        $this->assertContains('resource_label', $columns);
        $this->assertContains('ip_address', $columns);
        $this->assertContains('result', $columns);
        $this->assertContains('context', $columns);
        $this->assertContains('created_at', $columns);
        $this->assertNotContains('updated_at', $columns);

        // Verify indexes exist by querying pg_indexes (PostgreSQL)
        $indexes = collect(\DB::select("
            SELECT indexname
            FROM pg_indexes
            WHERE tablename = 'audit_logs'
        "))->pluck('indexname')->toArray();

        $this->assertContains('audit_logs_user_id_created_at_index', $indexes);
        $this->assertContains('audit_logs_action_index', $indexes);
        $this->assertContains('audit_logs_created_at_index', $indexes);
    }

    public function test_enum_casts_work_for_action_and_result(): void
    {
        $auditLog = AuditLog::factory()->create([
            'action' => AuditAction::SERVER_CREATE,
            'result' => AuditResult::SUCCESS,
        ]);

        $this->assertInstanceOf(AuditAction::class, $auditLog->action);
        $this->assertInstanceOf(AuditResult::class, $auditLog->result);
        $this->assertEquals(AuditAction::SERVER_CREATE, $auditLog->action);
        $this->assertEquals(AuditResult::SUCCESS, $auditLog->result);
        $this->assertEquals('server.create', $auditLog->action->value);
        $this->assertEquals('success', $auditLog->result->value);

        // Test all action cases can be cast
        foreach (AuditAction::cases() as $action) {
            $log = AuditLog::factory()->create(['action' => $action, 'result' => AuditResult::SUCCESS]);
            $this->assertInstanceOf(AuditAction::class, $log->action);
            $this->assertEquals($action, $log->action);
        }

        // Test all result cases can be cast
        foreach (AuditResult::cases() as $result) {
            $log = AuditLog::factory()->create(['action' => AuditAction::SERVER_CREATE, 'result' => $result]);
            $this->assertInstanceOf(AuditResult::class, $log->result);
            $this->assertEquals($result, $log->result);
        }
    }

    public function test_factory_creates_valid_rows_with_all_required_fields(): void
    {
        $auditLog = AuditLog::factory()->create();

        $this->assertNotNull($auditLog->id, 'id is null');
        $this->assertNotNull($auditLog->user_id, 'user_id is null');
        $this->assertInstanceOf(AuditAction::class, $auditLog->action);
        $this->assertEquals(AuditAction::SERVER_CREATE, $auditLog->action);
        $this->assertNotEmpty($auditLog->resource_type);
        $this->assertEquals('App\Models\Server', $auditLog->resource_type);
        $this->assertNotNull($auditLog->resource_id, 'resource_id is null');
        $this->assertEquals(1, $auditLog->resource_id);
        $this->assertNotEmpty($auditLog->resource_label);
        $this->assertEquals('prod-server-01', $auditLog->resource_label);
        $this->assertNotNull($auditLog->ip_address, 'ip_address is null');
        $this->assertInstanceOf(AuditResult::class, $auditLog->result);
        $this->assertEquals(AuditResult::SUCCESS, $auditLog->result);
        $this->assertIsArray($auditLog->context);
        $this->assertArrayHasKey('initiated_by', $auditLog->context);
        $this->assertNotNull($auditLog->created_at, 'created_at is null');
    }

    public function test_factory_states_create_specific_audit_logs(): void
    {
        $loginLog = AuditLog::factory()->login()->create();
        $this->assertEquals(AuditAction::AUTH_LOGIN, $loginLog->action);
        $this->assertEquals(AuditResult::SUCCESS, $loginLog->result);
        $this->assertEquals('App\Models\User', $loginLog->resource_type);

        $failedLoginLog = AuditLog::factory()->loginFailed()->create();
        $this->assertEquals(AuditAction::AUTH_LOGIN_FAILED, $failedLoginLog->action);
        $this->assertEquals(AuditResult::FAILURE, $failedLoginLog->result);
        $this->assertNull($failedLoginLog->user_id);

        $lockoutLog = AuditLog::factory()->lockout()->create();
        $this->assertEquals(AuditAction::AUTH_LOCKOUT, $lockoutLog->action);
        $this->assertEquals(AuditResult::FAILURE, $lockoutLog->result);
        $this->assertNull($lockoutLog->user_id);

        $serverCreateLog = AuditLog::factory()->serverAction(AuditAction::SERVER_CREATE)->create();
        $this->assertEquals(AuditAction::SERVER_CREATE, $serverCreateLog->action);
        $this->assertEquals('App\Models\Server', $serverCreateLog->resource_type);

        $planLog = AuditLog::factory()->planAction()->create();
        $this->assertEquals(AuditAction::PLAN_FINALIZE, $planLog->action);
        $this->assertEquals('App\Models\BackupPlan', $planLog->resource_type);

        $restoreLog = AuditLog::factory()->restore()->create();
        $this->assertEquals(AuditAction::RESTORE_CREATE, $restoreLog->action);
        $this->assertEquals('App\Models\Restore', $restoreLog->resource_type);

        $advisoryLog = AuditLog::factory()->advisoryAction(AuditAction::ADVISORY_CONFIRM_RUN)->create();
        $this->assertEquals(AuditAction::ADVISORY_CONFIRM_RUN, $advisoryLog->action);
        $this->assertEquals('App\Models\DiskLayoutAdvisory', $advisoryLog->resource_type);

        $migrationLog = AuditLog::factory()->migration()->create();
        $this->assertEquals(AuditAction::MIGRATION_RUN, $migrationLog->action);
        $this->assertEquals('App\Models\Migration', $migrationLog->resource_type);

        $verificationLog = AuditLog::factory()->verification()->create();
        $this->assertEquals(AuditAction::VERIFICATION_RUN_NOW, $verificationLog->action);
        $this->assertEquals('App\Models\VerificationRun', $verificationLog->resource_type);
    }

    public function test_audit_action_covers_all_agreed_cases(): void
    {
        $expectedActions = [
            'server.create',
            'server.update',
            'server.delete',
            'ssh_key.generate',
            'ssh_key.revoke',
            'destination.create',
            'destination.update',
            'destination.delete',
            'plan.finalize',
            // Job-outcome events (16l) — recorded by the runner that wrote the
            // terminal status, distinct from the request-side event above.
            'backup.run',
            'restore.create',
            'restore.run',
            'migration.run',
            'verification.run_now',
            'verification.run',
            'advisory.confirm_run',
            'advisory.regenerate',
            'report.generated',
            'report.deleted',
            'report.exported',
            'recovery_kit.download',
            'application.rename',
            'application.dismiss',
            'backup_exclusion.exclude',
            'backup_exclusion.include',
            'repository.purge',
            'repository.delete',
            'repository.password_reveal',
            'repository.retention_update',
            'auth.login',
            'auth.logout',
            'auth.login_failed',
            'auth.lockout',
            'stack.rename',
        ];

        $actualActions = array_map(fn (AuditAction $a) => $a->value, AuditAction::cases());

        $this->assertCount(34, AuditAction::cases());
        $this->assertEqualsCanonicalizing($expectedActions, $actualActions);
    }

    public function test_audit_result_covers_success_and_failure(): void
    {
        $expectedResults = ['success', 'failure'];
        $actualResults = array_map(fn (AuditResult $r) => $r->value, AuditResult::cases());

        $this->assertCount(2, AuditResult::cases());
        $this->assertEqualsCanonicalizing($expectedResults, $actualResults);
    }

    public function test_user_id_is_nullable_for_failed_logins(): void
    {
        $auditLog = AuditLog::factory()->loginFailed()->create();

        $this->assertNull($auditLog->user_id);
        $this->assertEquals(AuditAction::AUTH_LOGIN_FAILED, $auditLog->action);
    }

    public function test_model_has_no_updated_at_timestamp(): void
    {
        $auditLog = AuditLog::factory()->create();
        $originalCreatedAt = $auditLog->created_at;

        // Models without timestamps shouldn't have updated_at
        $this->assertArrayNotHasKey('updated_at', $auditLog->getAttributes());
        $this->assertFalse($auditLog->usesTimestamps());
    }

    public function test_resource_label_is_snapshot_not_foreign_key(): void
    {
        $auditLog = AuditLog::factory()->create([
            'resource_label' => 'deleted-server-name',
            'resource_id' => 999,
        ]);

        // resource_label is a snapshot, not a FK - it should persist even if resource is deleted
        $this->assertEquals('deleted-server-name', $auditLog->resource_label);
        $this->assertEquals(999, $auditLog->resource_id);
    }

    public function test_user_relationship_works(): void
    {
        $user = User::factory()->create();
        $auditLog = AuditLog::factory()->create(['user_id' => $user->id]);

        $this->assertInstanceOf(User::class, $auditLog->user);
        $this->assertEquals($user->id, $auditLog->user->id);
    }

    public function test_user_relationship_returns_null_when_user_id_is_null(): void
    {
        $auditLog = AuditLog::factory()->loginFailed()->create();

        $this->assertNull($auditLog->user);
    }
}
