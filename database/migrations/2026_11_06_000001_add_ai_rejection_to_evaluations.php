<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('evaluations', 'rejected_at')) {
            Schema::table('evaluations', function (Blueprint $table): void {
                $table->timestampTz('rejected_at')->nullable();
                $table->text('rejection_note')->nullable();
            });
        }
    }

    public function down(): void
    {
        throw new LogicException('Rollback akan menghapus riwayat penolakan AI');
    }
};
