
<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('evaluation_templates')) {
            return;
        }

        Schema::create('evaluation_templates', function (Blueprint $table) {
            $table->increments('template_id');

            $table->unsignedInteger('job_type_id');

            $table->string('name');
            $table->unsignedInteger('version')->default(1);
            $table->boolean('is_active')->default(false);

            $table->timestamps();

            $table->foreign('job_type_id')
                ->references('job_type_id')
                ->on('job_types')
                ->restrictOnDelete();
        });
    }

    public function down(): void
    {
        throw new LogicException('Baseline Capstone tidak dapat di-rollback karena dapat menghapus tabel yang sudah ada.');
    }
};
