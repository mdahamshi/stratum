<?php

namespace Tests\Feature;

use App\Enums\AuditAction;
use App\Enums\AuditResult;
use App\Models\User;
use App\Services\AuditLogger;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AuditLoggerTest extends TestCase
{
    use RefreshDatabase;

    public function test_record_persists_all_roadmap_fields_plus_context(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);

        $auditLogger = app(AuditLogger::class);
        $log = $auditLogger->record(
            AuditAction::SERVER_CREATE,
            AuditResult::SUCCESS,
            'App\Models\Server',
            42,
            'test-server',
            ['initiated_by' => 'web-ui', 'server_id' => 42]
        );

        $this->assertDatabaseHas('audit_logs', [
            'id' => $log->id,
            'user_id' => $user->id,
            'action' => AuditAction::SERVER_CREATE->value,
            'resource_type' => 'App\Models\Server',
            'resource_id' => 42,
            'resource_label' => 'test-server',
            'result' => AuditResult::SUCCESS->value,
            // PostgreSQL JSON comparison requires casting; verify context via model instead
        ]);
        $this->assertEquals(['initiated_by' => 'web-ui', 'server_id' => 42], $log->context);
        $this->assertNotNull($log->ip_address);
        $this->assertNotNull($log->created_at);
    }

    public function test_user_defaults_from_auth_when_not_provided(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);

        $auditLogger = app(AuditLogger::class);
        $log = $auditLogger->record(
            AuditAction::SERVER_CREATE,
            AuditResult::SUCCESS
        );

        $this->assertEquals($user->id, $log->user_id);
    }

    public function test_ip_resolves_from_request(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);

        $request = request();
        $request->server->set('REMOTE_ADDR', '192.168.1.100');

        $auditLogger = app(AuditLogger::class);
        $log = $auditLogger->record(
            AuditAction::AUTH_LOGIN,
            AuditResult::SUCCESS
        );

        $this->assertEquals('192.168.1.100', $log->ip_address);
    }

    public function test_nullable_user_works_for_failed_login_shape(): void
    {
        // No actingAs - simulating a failed login where no user is authenticated
        $auditLogger = app(AuditLogger::class);
        $log = $auditLogger->record(
            AuditAction::AUTH_LOGIN_FAILED,
            AuditResult::FAILURE,
            'App\Models\User',
            null,
            'attacker@example.com',
            ['reason' => 'invalid_credentials', 'attempted_email' => 'attacker@example.com']
        );

        $this->assertNull($log->user_id);
        $this->assertEquals(AuditAction::AUTH_LOGIN_FAILED, $log->action);
        $this->assertEquals(AuditResult::FAILURE, $log->result);
        $this->assertEquals('App\Models\User', $log->resource_type);
        $this->assertNull($log->resource_id);
        $this->assertEquals('attacker@example.com', $log->resource_label);
        $this->assertEquals(['reason' => 'invalid_credentials', 'attempted_email' => 'attacker@example.com'], $log->context);
        $this->assertNotNull($log->created_at);
    }
}
