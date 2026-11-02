<?php

use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        $rows = DB::table('backup_destinations')->get();

        foreach ($rows as $row) {
            $updates = [];

            foreach (['access_key', 'secret_key', 'repository_password'] as $column) {
                if (! property_exists($row, $column)) {
                    continue;
                }
                $value = $row->$column;
                if ($value !== null) {
                    try {
                        Crypt::decryptString($value);
                    } catch (DecryptException) {
                        $updates[$column] = Crypt::encryptString($value);
                    }
                }
            }

            if (! empty($updates)) {
                DB::table('backup_destinations')
                    ->where('id', $row->id)
                    ->update($updates);
            }
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        $rows = DB::table('backup_destinations')->get();

        foreach ($rows as $row) {
            $updates = [];

            foreach (['access_key', 'secret_key', 'repository_password'] as $column) {
                if (! property_exists($row, $column)) {
                    continue;
                }
                $value = $row->$column;
                if ($value !== null) {
                    try {
                        $updates[$column] = Crypt::decryptString($value);
                    } catch (DecryptException) {
                        // Already plaintext, nothing to do
                    }
                }
            }

            if (! empty($updates)) {
                DB::table('backup_destinations')
                    ->where('id', $row->id)
                    ->update($updates);
            }
        }
    }
};
