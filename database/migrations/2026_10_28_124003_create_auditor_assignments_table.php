<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        if (Schema::hasTable('auditor_assignments')) {
            return;
        }

        Schema::create('auditor_assignments', function (Blueprint $table) {
            $table->increments('assignment_id');

            $table->unsignedInteger('submission_id');

            $table->unsignedInteger('auditor_id');
            $table->foreign('auditor_id')->references('user_id')->on('users');

            $table->timestampTz('assigned_at')->useCurrent();
            $table->timestampTz('due_date')->nullable();

            $table->enum('priority', [
                'LOW',
                'MEDIUM',
                'HIGH',
            ])->default('MEDIUM');

            $table->enum('status', [
                'PENDING',
                'IN_PROGRESS',
                'COMPLETED',
                'CANCELLED',
            ])->default('PENDING');

            $table->timestampsTz();

            $table->index(['submission_id', 'status']);
            $table->index(['auditor_id', 'status']);

            $table->foreign('submission_id')
                ->references('submission_id')
                ->on('submissions');
        });

        DB::statement(
            <<<'SQL'
            CREATE UNIQUE INDEX IF NOT EXISTS auditor_assignments_active_submission_unique
            ON auditor_assignments (submission_id)
            WHERE status IN ('PENDING', 'IN_PROGRESS')
            SQL
        );
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        throw new LogicException('Baseline Capstone tidak dapat di-rollback karena dapat menghapus tabel yang sudah ada.');
    }
};
