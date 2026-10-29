<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumns('users', ['user_id', 'role_id', 'password_hash', 'phone', 'is_active', 'contractor_id'])) {
            throw new LogicException('Struktur users harus mengikuti baseline Supabase: user_id, role_id, password_hash.');
        }
    }

    public function down(): void
    {
        throw new LogicException('Kolom identitas Capstone tidak boleh dihapus melalui rollback.');
    }
};
