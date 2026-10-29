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
        if (Schema::hasTable('evaluations')) {
            return;
        }

        Schema::create('evaluations', function (Blueprint $table) {
            $table->increments('evaluation_id');

            $table->unsignedInteger('submission_id');
            $table->unsignedInteger('assignment_id')->nullable();
            $table->unsignedInteger('template_id');
            $table->unsignedInteger('evaluator_id')->nullable();

            $table->enum('type', [
                'AI',
                'HUMAN',
            ]);

            $table->enum('status', [
                'DRAFT',
                'COMPLETED',
            ])->default('DRAFT');

            $table->decimal('score', 5, 2)->nullable();
            $table->decimal('confidence', 5, 4)->nullable();
            $table->text('recommendation')->nullable();

            $table->jsonb('raw_response')->nullable();
            $table->string('model_name')->nullable();
            $table->string('model_version')->nullable();
            $table->decimal('inference_duration_sec', 10, 3)->nullable();

            $table->timestampTz('evaluated_at')->nullable();
            $table->timestampsTz();

            $table->unique([
                'submission_id',
                'type',
            ]);

            $table->index([
                'submission_id',
                'status',
            ]);

            $table->foreign('submission_id')
                ->references('submission_id')
                ->on('submissions')
                ->restrictOnDelete();

            $table->foreign('assignment_id')
                ->references('assignment_id')
                ->on('auditor_assignments')
                ->restrictOnDelete();

            $table->foreign('template_id')
                ->references('template_id')
                ->on('evaluation_templates')
                ->restrictOnDelete();

            $table->foreign('evaluator_id')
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
