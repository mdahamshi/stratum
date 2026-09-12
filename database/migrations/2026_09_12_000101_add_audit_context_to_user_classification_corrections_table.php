<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('user_classification_corrections', function (Blueprint $table) {
            $table->unsignedBigInteger('size_bytes')->nullable()->after('original_tier');
            $table->string('mount_type')->nullable()->after('size_bytes');
            $table->string('host_os')->nullable()->after('mount_type');
            $table->string('host_application')->nullable()->after('host_os');
        });
    }

    public function down(): void
    {
        Schema::table('user_classification_corrections', function (Blueprint $table) {
            $table->dropColumn(['size_bytes', 'mount_type', 'host_os', 'host_application']);
        });
    }
};
