<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Mirror the existing Supabase table for fresh installations.
        if (! Schema::hasTable('submission_documents')) {
            Schema::create('submission_documents', function (Blueprint $table): void {
                $table->increments('submission_document_id');
                $table->unsignedInteger('submission_id');
                $table->unsignedInteger('document_type_id');
                $table->enum('status', ['PENDING', 'VALID', 'INVALID', 'REVISION_REQUIRED'])->default('PENDING');
                $table->date('valid_from')->nullable();
                $table->date('valid_until')->nullable();
                $table->unsignedInteger('reviewer_id')->nullable();
                $table->text('reviewer_note')->nullable();
                $table->timestamp('reviewed_at')->nullable();
                $table->timestamps();
                $table->foreign('submission_id')->references('submission_id')->on('submissions');
                $table->foreign('document_type_id')->references('document_type_id')->on('document_types');
                $table->foreign('reviewer_id')->references('user_id')->on('users');
            });
        }

        if (! Schema::hasIndex('submission_documents', 'submission_documents_expiry_index')) {
            Schema::table('submission_documents', function (Blueprint $table): void {
                $table->index(['status', 'valid_until'], 'submission_documents_expiry_index');
            });
        }
        if (DB::getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE public.submission_documents ENABLE ROW LEVEL SECURITY');
        }
    }

    public function down(): void
    {
        throw new LogicException('Gunakan migrasi maju agar dokumen Supabase tidak terhapus.');
    }
};
