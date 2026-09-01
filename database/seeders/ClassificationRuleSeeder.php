<?php

namespace Database\Seeders;

use App\Models\ClassificationRule;
use Illuminate\Database\Seeder;

class ClassificationRuleSeeder extends Seeder
{
    /**
     * Seed the curated rule table from config/classification_rules.php.
     *
     * The config file is the canonical, version-controlled source of the
     * ~25-app rule table (classification-model.md §6); this seeder
     * materializes it into the database for queryable rule resolution.
     */
    public function run(): void
    {
        $rules = config('classification_rules');

        if (! is_array($rules)) {
            return;
        }

        foreach ($rules as $applicationSlug => $entries) {
            foreach ($entries as $entry) {
                ClassificationRule::updateOrCreate(
                    [
                        'application_slug' => $applicationSlug,
                        'path_pattern' => $entry['match'],
                    ],
                    [
                        'data_nature' => $entry['data_nature'],
                        'tier' => $entry['tier'],
                        'confidence' => $entry['confidence'],
                        'reason' => $entry['reason'],
                    ]
                );
            }
        }
    }
}
