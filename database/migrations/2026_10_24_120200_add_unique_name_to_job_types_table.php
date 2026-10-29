<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasIndex('job_types', ['name'], 'unique')) {
            Schema::table('job_types', function (Blueprint $table) {
                $table->unique('name');
            });
        }
    }

    public function down(): void
    {
        throw new LogicException('Index baseline Capstone tidak boleh dihapus melalui rollback.');
    }
};
