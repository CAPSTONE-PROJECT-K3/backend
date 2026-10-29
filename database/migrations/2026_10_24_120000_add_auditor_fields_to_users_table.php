<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('phone', 20)->nullable()->after('email');
            $table->string('role')->default('contractor')->after('password');
            $table->boolean('is_active')->default(true)->after('role');
            $table->unsignedBigInteger('contractor_id')->nullable()->after('is_active');
            $table->index('role');
            $table->index('contractor_id');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropIndex('users_role_index');
            $table->dropIndex('users_contractor_id_index');
            $table->dropColumn([
                'phone',
                'role',
                'is_active',
                'contractor_id',
            ]);
        });
    }
};
