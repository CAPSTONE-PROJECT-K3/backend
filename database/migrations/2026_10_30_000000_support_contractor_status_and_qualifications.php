<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('contractors', 'is_active')) {
            Schema::table('contractors', function (Blueprint $table) {
                $table->boolean('is_active')->default(true);
            });
        }

        if (! Schema::hasTable('decisions')) {
            Schema::create('decisions', function (Blueprint $table) {
                $table->increments('decision_id');
                $table->unsignedInteger('submission_id')->unique();
                $table->unsignedInteger('admin_id');
                $table->enum('decision', ['QUALIFIED', 'CONDITIONAL', 'REJECTED']);
                $table->decimal('final_score', 5, 2)->nullable();
                $table->text('note')->nullable();
                $table->text('reason')->nullable();
                $table->timestamp('decided_at');
                $table->foreign('submission_id')->references('submission_id')->on('submissions');
                $table->foreign('admin_id')->references('user_id')->on('users');
            });
        }

        if (! Schema::hasTable('contractor_qualifications')) {
            Schema::create('contractor_qualifications', function (Blueprint $table) {
                $table->increments('qualification_id');
                $table->unsignedInteger('decision_id')->unique();
                $table->string('level')->nullable();
                $table->decimal('score', 5, 2)->nullable();
                $table->timestamp('valid_from')->nullable();
                $table->timestamp('valid_until')->nullable();
                $table->timestamp('created_at')->nullable();
                $table->foreign('decision_id')->references('decision_id')->on('decisions');
            });
        }

        if (DB::getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE public.decisions ENABLE ROW LEVEL SECURITY');
            DB::statement('ALTER TABLE public.contractor_qualifications ENABLE ROW LEVEL SECURITY');
        }
    }

    public function down(): void
    {
        throw new LogicException('Status dan kualifikasi kontraktor tidak boleh dihapus melalui rollback.');
    }
};
