<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('document_types')) {
            Schema::create('document_types', function (Blueprint $table): void {
                if (DB::getDriverName() === 'pgsql') {
                    $table->integer('document_type_id')->generatedAs()->primary();
                } else {
                    $table->increments('document_type_id');
                }

                $table->string('name');
                $table->string('category')->nullable();
                $table->text('description')->nullable();
                $table->boolean('requires_expiry')->default(false);
                $table->boolean('is_active')->default(true);
            });
        }

        if (! Schema::hasTable('document_requirements')) {
            Schema::create('document_requirements', function (Blueprint $table): void {
                if (DB::getDriverName() === 'pgsql') {
                    $table->integer('requirement_id')->generatedAs()->primary();
                } else {
                    $table->increments('requirement_id');
                }

                $table->unsignedInteger('job_type_id');
                $table->unsignedInteger('document_type_id');
                $table->boolean('is_required')->default(true);

                $table->unique(['job_type_id', 'document_type_id']);

                $table->foreign('job_type_id')
                    ->references('job_type_id')
                    ->on('job_types');

                $table->foreign('document_type_id')
                    ->references('document_type_id')
                    ->on('document_types');
            });
        }

        if (DB::getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE public.document_types ENABLE ROW LEVEL SECURITY');
            DB::statement('ALTER TABLE public.document_requirements ENABLE ROW LEVEL SECURITY');
        }
    }

    public function down(): void
    {
        throw new LogicException(
            'Migration Module 4 bersifat forward-only agar tabel Supabase tidak terhapus.'
        );
    }
};
