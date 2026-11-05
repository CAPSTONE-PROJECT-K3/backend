<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // SQLite may accept an index on quoted missing columns; remove it before renaming.
        if (! Schema::hasColumn('submission_documents', 'status')
            && Schema::hasIndex('submission_documents', 'submission_documents_expiry_index')) {
            Schema::table('submission_documents', function (Blueprint $table): void {
                $table->dropIndex('submission_documents_expiry_index');
            });
        }

        if (Schema::hasColumn('submission_documents', 'document_id')) {
            Schema::table('submission_documents', function (Blueprint $table): void {
                $table->renameColumn('document_id', 'submission_document_id');
            });
        }

        if (Schema::hasColumn('submission_documents', 'path')) {
            // New uploads store file metadata in document_versions, not these legacy columns.
            Schema::table('submission_documents', function (Blueprint $table): void {
                $table->unsignedInteger('uploaded_by')->nullable()->change();
                $table->string('document_type', 100)->nullable()->change();
                $table->string('original_name')->nullable()->change();
                $table->string('disk')->nullable()->change();
                $table->string('path')->nullable()->change();
                $table->string('mime_type')->nullable()->change();
                $table->unsignedBigInteger('size')->nullable()->change();
            });
        }

        Schema::table('submission_documents', function (Blueprint $table): void {
            if (! Schema::hasColumn('submission_documents', 'status')) {
                $table->enum('status', ['PENDING', 'VALID', 'INVALID', 'REVISION_REQUIRED'])->default('PENDING');
            }
            if (! Schema::hasColumn('submission_documents', 'valid_from')) {
                $table->date('valid_from')->nullable();
            }
            if (! Schema::hasColumn('submission_documents', 'valid_until')) {
                $table->date('valid_until')->nullable();
            }
            if (! Schema::hasColumn('submission_documents', 'reviewer_id')) {
                $table->unsignedInteger('reviewer_id')->nullable();
                $table->foreign('reviewer_id')->references('user_id')->on('users');
            }
            if (! Schema::hasColumn('submission_documents', 'reviewer_note')) {
                $table->text('reviewer_note')->nullable();
            }
            if (! Schema::hasColumn('submission_documents', 'reviewed_at')) {
                $table->timestampTz('reviewed_at')->nullable();
            }
        });
    }

    public function down(): void
    {
        throw new LogicException('Migrasi transisi dokumen bersifat forward-only agar data dan riwayat berkas tetap tersimpan.');
    }
};
