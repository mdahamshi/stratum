<?php

namespace Database\Factories;

use App\Enums\DataNature;
use App\Enums\Tier;
use App\Models\ClassificationRule;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ClassificationRule>
 */
class ClassificationRuleFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'application_slug' => 'jellyfin',
            'path_pattern' => '/cache*',
            'data_nature' => DataNature::DERIVED,
            'tier' => Tier::CONFIDENT,
            'confidence' => 98,
            'reason' => 'Known Jellyfin transcode/cache path',
        ];
    }

    /**
     * Build a rule matching a persistent application data path.
     */
    public function persistent(): static
    {
        return $this->state(fn (array $attributes) => [
            'path_pattern' => '/config',
            'data_nature' => DataNature::PERSISTENT,
            'confidence' => 99,
            'reason' => 'Primary application data directory',
        ]);
    }
}
