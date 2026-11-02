<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        if (DB::table('users')->selectRaw('LOWER(email)')
            ->groupByRaw('LOWER(email)')->havingRaw('COUNT(*) > 1')->exists()) {
            throw new RuntimeException('Ada email pengguna yang duplikat tanpa membedakan huruf besar/kecil. Selesaikan duplikat sebelum menjalankan migrasi ini; data pengguna tidak diubah.');
        }

        DB::statement('CREATE UNIQUE INDEX IF NOT EXISTS users_email_lower_unique ON users (LOWER(email))');
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        DB::statement('DROP INDEX IF EXISTS users_email_lower_unique');
    }
};
