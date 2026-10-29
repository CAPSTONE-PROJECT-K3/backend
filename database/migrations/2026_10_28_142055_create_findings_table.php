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
        if (Schema::hasTable('findings')) {
            return;
        }

        Schema::create('findings', function (Blueprint $table) {
            $table->increments('finding_id');

            $table->unsignedInteger('submission_id');
            $table->unsignedInteger('evaluation_id')->nullable();
            $table->unsignedInteger('created_by')->nullable();

            $table->string('finding_type');
            $table->text('description');

            $table->enum('severity', [
                'LOW',
                'MEDIUM',
                'HIGH',
                'CRITICAL',
            ]);

            $table->string('evidence_path', 2048)->nullable();

            $table->timestampsTz();

            $table->index([
                'submission_id',
                'severity',
            ]);

            $table->index('evaluation_id');

            $table->foreign('submission_id')
                ->references('submission_id')
                ->on('submissions')
                ->restrictOnDelete();

            $table->foreign('evaluation_id')
                ->references('evaluation_id')
                ->on('evaluations')
                ->nullOnDelete();

            $table->foreign('created_by')
                ->references('user_id')
                ->on('users')
                ->nullOnDelete();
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
