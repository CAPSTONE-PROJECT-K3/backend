<?php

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
        if (Schema::hasTable('job_types')) {
            return;
        }

        Schema::create('job_types', function (Blueprint $table) {
            $table->increments('job_type_id');
            $table->string('name');
            $table->text('description')->nullable();
            $table->boolean('is_active')->default(true);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        throw new LogicException('Baseline Capstone tidak dapat di-rollback karena dapat menghapus tabel yang sudah ada.');
    }
};
