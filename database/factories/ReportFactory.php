<?php

namespace Database\Factories;

use App\Models\Report;
use App\Models\Server;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Report>
 */
class ReportFactory extends Factory
{
    protected $model = Report::class;

    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'server_id' => Server::factory(),
            'payload' => [
                'latest_backup' => [
                    'status' => 'completed',
                    'finished_at' => now()->subHour()->toIso8601String(),
                ],
                'db_dump' => [
                    'status' => 'verified',
                ],
                'coverage' => [
                    'persistent' => 2,
                    'derived' => 1,
                    'unresolved' => 0,
                ],
                'derived_exclusion' => [
                    'count' => 1,
                    'nature' => 'DERIVED',
                ],
                'latest_restore_test' => [
                    'status' => 'passed',
                    'finished_at' => now()->subHour()->toIso8601String(),
                    'rto_seconds' => 1800,
                ],
                'limitations' => [],
                'storage' => [
                    'backup_bytes' => 1024,
                    'transfer_bytes' => 2048,
                ],
            ],
            'payload_schema_version' => 1,
            'stratum_version' => null,
        ];
    }

    /**
     * Add a valid score section to the payload.
     */
    public function withScore(): static
    {
        return $this->state(fn (array $attributes) => [
            'payload' => array_merge($attributes['payload'] ?? [], [
                'score' => [
                    'total' => 100,
                    'components' => [
                        'backup' => 20,
                        'db_dump' => 20,
                        'persistent_volumes' => 20,
                        'derived_excluded' => 10,
                        'restore_safety' => 10,
                        'verified_restore' => 20,
                    ],
                    'staleness_capped' => false,
                    'unknown_data_penalty' => 0,
                ],
            ]),
        ]);
    }
}
