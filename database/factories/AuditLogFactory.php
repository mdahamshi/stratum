<?php

namespace Database\Factories;

use App\Enums\AuditAction;
use App\Enums\AuditResult;
use App\Models\AuditLog;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<AuditLog>
 */
class AuditLogFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'action' => AuditAction::SERVER_CREATE,
            'resource_type' => 'App\Models\Server',
            'resource_id' => 1,
            'resource_label' => 'prod-server-01',
            'ip_address' => fake()->ipv4(),
            'result' => AuditResult::SUCCESS,
            'context' => [
                'initiated_by' => 'web-ui',
                'server_id' => 1,
            ],
            'created_at' => now(),
        ];
    }

    /**
     * Create a login audit log.
     */
    public function login(): static
    {
        return $this->state(fn (array $attributes) => [
            'action' => AuditAction::AUTH_LOGIN,
            'resource_type' => 'App\Models\User',
            'resource_id' => $attributes['user_id'] ?? 1,
            'resource_label' => 'user@example.com',
            'result' => AuditResult::SUCCESS,
            'context' => [
                'remember_me' => true,
            ],
        ]);
    }

    /**
     * Create a failed login audit log.
     */
    public function loginFailed(): static
    {
        return $this->state(fn (array $attributes) => [
            'user_id' => null,
            'action' => AuditAction::AUTH_LOGIN_FAILED,
            'resource_type' => 'App\Models\User',
            'resource_id' => null,
            'resource_label' => 'user@example.com',
            'result' => AuditResult::FAILURE,
            'context' => [
                'reason' => 'invalid_credentials',
            ],
        ]);
    }

    /**
     * Create a lockout audit log.
     */
    public function lockout(): static
    {
        return $this->state(fn (array $attributes) => [
            'user_id' => null,
            'action' => AuditAction::AUTH_LOCKOUT,
            'resource_type' => 'App\Models\User',
            'resource_id' => $attributes['resource_id'] ?? 1,
            'resource_label' => 'user@example.com',
            'result' => AuditResult::FAILURE,
            'context' => [
                'attempts' => 5,
                'lockout_minutes' => 15,
            ],
        ]);
    }

    /**
     * Create a server action audit log.
     */
    public function serverAction(AuditAction $action): static
    {
        return $this->state(fn (array $attributes) => [
            'action' => $action,
            'resource_type' => 'App\Models\Server',
            'resource_id' => $attributes['resource_id'] ?? 1,
            'resource_label' => 'prod-server-01',
            'result' => AuditResult::SUCCESS,
            'context' => [
                'server_id' => $attributes['resource_id'] ?? 1,
            ],
        ]);
    }

    /**
     * Create a destination action audit log.
     */
    public function destinationAction(AuditAction $action): static
    {
        return $this->state(fn (array $attributes) => [
            'action' => $action,
            'resource_type' => 'App\Models\BackupDestination',
            'resource_id' => $attributes['resource_id'] ?? 1,
            'resource_label' => 'offsite-backup',
            'result' => AuditResult::SUCCESS,
            'context' => [
                'destination_id' => $attributes['resource_id'] ?? 1,
            ],
        ]);
    }

    /**
     * Create a plan action audit log.
     */
    public function planAction(): static
    {
        return $this->state(fn (array $attributes) => [
            'action' => AuditAction::PLAN_FINALIZE,
            'resource_type' => 'App\Models\BackupPlan',
            'resource_id' => $attributes['resource_id'] ?? 1,
            'resource_label' => 'daily-backup-plan',
            'result' => AuditResult::SUCCESS,
            'context' => [
                'plan_id' => $attributes['resource_id'] ?? 1,
                'items_count' => 5,
            ],
        ]);
    }

    /**
     * Create a restore audit log.
     */
    public function restore(): static
    {
        return $this->state(fn (array $attributes) => [
            'action' => AuditAction::RESTORE_CREATE,
            'resource_type' => 'App\Models\Restore',
            'resource_id' => $attributes['resource_id'] ?? 1,
            'resource_label' => 'restore-2026-09-15-001',
            'result' => AuditResult::SUCCESS,
            'context' => [
                'restore_id' => $attributes['resource_id'] ?? 1,
                'storage_item_id' => 1,
            ],
        ]);
    }

    /**
     * Create an advisory action audit log.
     */
    public function advisoryAction(AuditAction $action): static
    {
        return $this->state(fn (array $attributes) => [
            'action' => $action,
            'resource_type' => 'App\Models\DiskLayoutAdvisory',
            'resource_id' => $attributes['resource_id'] ?? 1,
            'resource_label' => 'advisory-prod-server-01',
            'result' => AuditResult::SUCCESS,
            'context' => [
                'advisory_id' => $attributes['resource_id'] ?? 1,
                'server_id' => 1,
            ],
        ]);
    }

    /**
     * Create a migration run audit log.
     */
    public function migration(): static
    {
        return $this->state(fn (array $attributes) => [
            'action' => AuditAction::MIGRATION_RUN,
            'resource_type' => 'App\Models\Migration',
            'resource_id' => $attributes['resource_id'] ?? 1,
            'resource_label' => 'migration-2026-09-15-001',
            'result' => AuditResult::SUCCESS,
            'context' => [
                'migration_id' => $attributes['resource_id'] ?? 1,
            ],
        ]);
    }

    /**
     * Create a verification run audit log.
     */
    public function verification(): static
    {
        return $this->state(fn (array $attributes) => [
            'action' => AuditAction::VERIFICATION_RUN_NOW,
            'resource_type' => 'App\Models\VerificationRun',
            'resource_id' => $attributes['resource_id'] ?? 1,
            'resource_label' => 'verification-2026-09-15-001',
            'result' => AuditResult::SUCCESS,
            'context' => [
                'verification_id' => $attributes['resource_id'] ?? 1,
                'kind' => 'full',
            ],
        ]);
    }
}
