
<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('evaluation_template_criteria')) {
            return;
        }

        Schema::create('evaluation_template_criteria', function (Blueprint $table) {
            $table->unsignedInteger('template_id');
            $table->unsignedInteger('criterion_id');

            $table->decimal('weight', 5, 2);
            $table->unsignedInteger('sort_order')->default(0);

            $table->primary([
                'template_id',
                'criterion_id',
            ]);

            $table->foreign('template_id')
                ->references('template_id')
                ->on('evaluation_templates')
                ->cascadeOnDelete();

            $table->foreign('criterion_id')
                ->references('criterion_id')
                ->on('evaluation_criteria')
                ->restrictOnDelete();
        });
    }

    public function down(): void
    {
        throw new LogicException('Baseline Capstone tidak dapat di-rollback karena dapat menghapus tabel yang sudah ada.');
    }
};
