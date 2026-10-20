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
                'score' => [
                    'total' => 0,
                    'components' => [
                        'backup' => 0,
                        'db_dump' => null,
                        'persistent_volumes' => 0,
                        'derived_excluded' => 0,
                        'restore_safety' => null,
                        'verified_restore' => 0,
                    ],
                    'staleness_capped' => false,
                    'unknown_data_penalty' => 0,
                ],
                'coverage' => [
                    'persistent' => 0,
                    'derived' => 0,
                    'unresolved' => 0,
                ],
                'limitations' => [],
                'storage' => [],
            ],
            'payload_schema_version' => 1,
            'stratum_version' => null,
        ];
    }
}
