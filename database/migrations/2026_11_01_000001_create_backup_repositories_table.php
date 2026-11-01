<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('backup_repositories', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('backup_destination_id')->index()->constrained('backup_destinations')->cascadeOnDelete();
            $table->foreignId('server_id')->index()->constrained()->cascadeOnDelete();
            $table->string('path', 1024);
            $table->text('repository_password');
            $table->unsignedInteger('keep_daily')->default(7);
            $table->unsignedInteger('keep_weekly')->default(4);
            $table->unsignedInteger('keep_monthly')->default(12);
            $table->timestamp('initialized_at')->nullable();
            $table->timestamp('last_checked_at')->nullable();
            $table->string('last_check_status')->nullable();
            $table->timestamps();

            $table->unique(['backup_destination_id', 'server_id']);
        });

        Schema::table('backups', function (Blueprint $table): void {
            $table->foreignId('repository_id')->nullable()->index()->after('plan_id')->constrained('backup_repositories')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('backups', function (Blueprint $table): void {
            $table->dropForeign(['repository_id']);
            $table->dropColumn('repository_id');
        });

        Schema::dropIfExists('backup_repositories');
    }
};
