
<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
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
        Schema::dropIfExists('evaluation_templates');
    }
};
