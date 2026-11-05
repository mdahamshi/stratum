<?php

use App\Models\Application;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('applications', function (Blueprint $table) {
            $table->string('compose_service')->nullable();
            $table->unsignedInteger('compose_container_number')->nullable();
            $table->string('identity_key')->nullable();
        });

        // Backfill from existing metadata['labels']
        $applications = Application::all();

        foreach ($applications as $application) {
            $labels = is_array($application->metadata ?? null)
                ? ($application->metadata['labels'] ?? [])
                : [];

            if (! is_array($labels)) {
                $labels = [];
            }

            $composeService = $labels['com.docker.compose.service'] ?? null;
            $composeContainerNumber = $labels['com.docker.compose.container-number'] ?? null;
            $identityKey = $labels['com.stratum.application'] ?? null;

            $application->compose_service = $composeService;
            $application->compose_container_number = $composeContainerNumber !== null
                ? (int) $composeContainerNumber
                : null;
            $application->identity_key = $identityKey;
            $application->save();
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('applications', function (Blueprint $table) {
            $table->dropColumn(['compose_service', 'compose_container_number', 'identity_key']);
        });
    }
};
