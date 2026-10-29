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
        if (Schema::hasTable('evaluation_details')) {
            return;
        }

        Schema::create('evaluation_details', function (Blueprint $table) {
            $table->increments('evaluation_detail_id');

            $table->unsignedInteger('evaluation_id');
            $table->unsignedInteger('criterion_id');

            $table->decimal('score', 5, 2);
            $table->decimal('weight', 5, 2);
            $table->text('note')->nullable();
            $table->string('risk_flag', 20)->nullable();

            $table->timestampsTz();

            $table->unique([
                'evaluation_id',
                'criterion_id',
            ]);

            $table->foreign('evaluation_id')
                ->references('evaluation_id')
                ->on('evaluations')
                ->cascadeOnDelete();

            $table->foreign('criterion_id')
                ->references('criterion_id')
                ->on('evaluation_criteria')
                ->restrictOnDelete();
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
