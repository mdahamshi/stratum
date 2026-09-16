<?php

namespace Tests\Feature;

use App\Enums\AuditAction;
use App\Enums\AuditResult;
use App\Models\AuditLog;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\RateLimiter;
use Tests\TestCase;

class AuditSessionEventsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        // Clear rate limiter between tests
        RateLimiter::clear('login');
    }

    public function test_auth_login_creates_audit_log(): void
    {
        $user = User::factory()->create([
            'email' => 'test@example.com',
            'password' => bcrypt('password'),
        ]);

        $response = $this->post('/login', [
            'email' => 'test@example.com',
            'password' => 'password',
        ]);

        $response->assertRedirect('/dashboard');

        $this->assertDatabaseHas('audit_logs', [
            'action' => AuditAction::AUTH_LOGIN->value,
            'result' => AuditResult::SUCCESS->value,
            'resource_type' => 'App\Models\User',
            'resource_id' => $user->id,
            'resource_label' => 'test@example.com',
            'user_id' => $user->id,
        ]);

        $log = AuditLog::where('action', AuditAction::AUTH_LOGIN->value)->first();
        $this->assertEquals(['remember_me' => false], $log->context);
    }

    public function test_auth_login_with_remember_me_creates_audit_log(): void
    {
        $user = User::factory()->create([
            'email' => 'test2@example.com',
            'password' => bcrypt('password'),
        ]);

        $response = $this->post('/login', [
            'email' => 'test2@example.com',
            'password' => 'password',
            'remember' => true,
        ]);

        $response->assertRedirect('/dashboard');

        $this->assertDatabaseHas('audit_logs', [
            'action' => AuditAction::AUTH_LOGIN->value,
            'result' => AuditResult::SUCCESS->value,
            'resource_type' => 'App\Models\User',
            'resource_id' => $user->id,
            'resource_label' => 'test2@example.com',
            'user_id' => $user->id,
        ]);

        $log = AuditLog::where('action', AuditAction::AUTH_LOGIN->value)->where('resource_id', $user->id)->first();
        $this->assertEquals(['remember_me' => true], $log->context);
    }

    public function test_auth_logout_creates_audit_log(): void
    {
        $user = User::factory()->create([
            'email' => 'test3@example.com',
            'password' => bcrypt('password'),
        ]);

        $this->actingAs($user);

        $response = $this->post('/logout');

        $response->assertRedirect('/');

        $this->assertDatabaseHas('audit_logs', [
            'action' => AuditAction::AUTH_LOGOUT->value,
            'result' => AuditResult::SUCCESS->value,
            'resource_type' => 'App\Models\User',
            'resource_id' => $user->id,
            'resource_label' => 'test3@example.com',
            'user_id' => $user->id,
        ]);
    }

    public function test_auth_login_failed_creates_audit_log_with_attempted_email(): void
    {
        $user = User::factory()->create([
            'email' => 'test4@example.com',
            'password' => bcrypt('password'),
        ]);

        $response = $this->post('/login', [
            'email' => 'test4@example.com',
            'password' => 'wrong-password',
        ]);

        $response->assertSessionHasErrors();

        $this->assertDatabaseHas('audit_logs', [
            'action' => AuditAction::AUTH_LOGIN_FAILED->value,
            'result' => AuditResult::FAILURE->value,
            'resource_type' => 'App\Models\User',
            'resource_id' => null,
            'resource_label' => 'test4@example.com',
            'user_id' => null,
        ]);

        $log = AuditLog::where('action', AuditAction::AUTH_LOGIN_FAILED->value)->first();
        $this->assertArrayHasKey('email', $log->context);
        $this->assertEquals('test4@example.com', $log->context['email']);
    }

    public function test_auth_lockout_creates_audit_log(): void
    {
        $email = 'lockout-test-'.uniqid().'@example.com';
        $ip = '192.168.1.'.random_int(1, 254);

        // Make 6 failed login attempts (limit is 5/min)
        for ($i = 0; $i < 6; $i++) {
            $response = $this->withServerVariables(['REMOTE_ADDR' => $ip])
                ->post('/login', [
                    'email' => $email,
                    'password' => 'wrong-password',
                ]);

            // First 5 should fail with validation error, 6th should be 429
            if ($i < 5) {
                $response->assertSessionHasErrors();
            } else {
                $response->assertStatus(429);
            }
        }

        $this->assertDatabaseHas('audit_logs', [
            'action' => AuditAction::AUTH_LOCKOUT->value,
            'result' => AuditResult::FAILURE->value,
            'resource_type' => 'App\Models\User',
            'resource_id' => null,
        ]);

        $log = AuditLog::where('action', AuditAction::AUTH_LOCKOUT->value)->first();
        $this->assertArrayHasKey('email', $log->context);
        $this->assertEquals($email, $log->context['email']);
    }
}
