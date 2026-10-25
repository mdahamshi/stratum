<?php

use App\Support\Database\EnumCheckConstraints;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('backups', function (Blueprint $table): void {
            $table->string('trigger')->nullable()->after('status');
            $table->unsignedBigInteger('triggered_by')->nullable()->after('trigger');
            $table->foreign('triggered_by')->references('id')->on('users')->nullOnDelete();
        });

        EnumCheckConstraints::add('backups');
    }

    public function down(): void
    {
        EnumCheckConstraints::drop('backups', 'trigger');

        Schema::table('backups', function (Blueprint $table): void {
            $table->dropForeign(['triggered_by']);
            $table->dropColumn(['trigger', 'triggered_by']);
        });
    }
};
