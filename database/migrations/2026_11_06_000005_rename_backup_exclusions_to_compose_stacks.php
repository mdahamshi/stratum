<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Rename the table
        Schema::rename('backup_exclusions', 'compose_stacks');

        // Add the name_override column, make excluded_at nullable, and update indexes
        Schema::table('compose_stacks', function (Blueprint $table) {
            // Add name_override column
            $table->string('name_override')->nullable()->after('compose_working_dir');

            // Make excluded_at nullable (it was required before, but now we allow null for named stacks that aren't excluded)
            $table->timestamp('excluded_at')->nullable()->change();

            // Drop the old unique index
            $table->dropUnique('idx_backup_exclusions_server_stack');

            // Re-add as new named index
            $table->unique(
                ['server_id', 'compose_project', 'compose_working_dir'],
                'idx_compose_stacks_server_stack'
            );

            // Add nullable unique index on (server_id, name_override)
            $table->unique(
                ['server_id', 'name_override'],
                'idx_compose_stacks_server_name'
            );
        });
    }

    public function down(): void
    {
        // Remove rows that the old schema cannot represent (name-only stacks)
        DB::table('compose_stacks')->whereNull('excluded_at')->delete();

        // Reverse: drop indexes, drop column, rename table back
        Schema::table('compose_stacks', function (Blueprint $table) {
            $table->dropUnique('idx_compose_stacks_server_stack');
            $table->dropUnique('idx_compose_stacks_server_name');
            $table->dropColumn('name_override');
            // Restore excluded_at as non-nullable
            $table->timestamp('excluded_at')->nullable(false)->change();
        });

        Schema::rename('compose_stacks', 'backup_exclusions');

        // Restore the old index
        Schema::table('backup_exclusions', function (Blueprint $table) {
            $table->unique(
                ['server_id', 'compose_project', 'compose_working_dir'],
                'idx_backup_exclusions_server_stack'
            );
        });
    }
};
