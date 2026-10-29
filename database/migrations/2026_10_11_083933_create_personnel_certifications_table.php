
<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('personnel_certifications')) {
            return;
        }

        Schema::create('personnel_certifications', function (Blueprint $table) {
            $table->increments('certification_id');

            $table->unsignedInteger('personnel_id');

            $table->string('certificate_name', 150);
            $table->string('certificate_number', 100);

            $table->date('issued_at')->nullable();
            $table->date('expires_at');

            $table->timestamps();

            $table->foreign('personnel_id')
                ->references('personnel_id')
                ->on('safety_personnel')
                ->restrictOnDelete();

            $table->index('expires_at');
        });
    }

    public function down(): void
    {
        throw new LogicException('Baseline Capstone tidak dapat di-rollback karena dapat menghapus tabel yang sudah ada.');
    }
};
