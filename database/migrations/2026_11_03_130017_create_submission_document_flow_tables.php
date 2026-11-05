<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('submission_documents')) {
            Schema::create('submission_documents', function (Blueprint $table): void {
                $table->increments('submission_document_id');
                $table->unsignedInteger('submission_id');
                $table->unsignedInteger('document_type_id');
                $table->enum('status', [
                    'PENDING',
                    'VALID',
                    'INVALID',
                    'REVISION_REQUIRED',
                ])->default('PENDING');
                $table->date('valid_from')->nullable();
                $table->date('valid_until')->nullable();
                $table->unsignedInteger('reviewer_id')->nullable();
                $table->text('reviewer_note')->nullable();
                $table->timestampTz('reviewed_at')->nullable();
                $table->timestampsTz();

                $table->unique(
                    ['submission_id', 'document_type_id'],
                    'submission_documents_submission_type_unique'
                );
                $table->index(['status', 'valid_until']);
                $table->index('reviewer_id');

                $table->foreign('submission_id')
                    ->references('submission_id')
                    ->on('submissions');

                $table->foreign('document_type_id')
                    ->references('document_type_id')
                    ->on('document_types');

                $table->foreign('reviewer_id')
                    ->references('user_id')
                    ->on('users');
            });
        }

        if (! Schema::hasTable('document_versions')) {
            Schema::create('document_versions', function (Blueprint $table): void {
                $table->increments('version_id');
                $table->unsignedInteger('submission_document_id');
                $table->unsignedInteger('version_no');
                $table->string('file_name');
                $table->string('file_path');
                $table->string('mime_type')->nullable();
                $table->unsignedBigInteger('file_size')->nullable();
                $table->unsignedInteger('uploaded_by');
                $table->timestampTz('uploaded_at')->useCurrent();

                $table->unique(
                    ['submission_document_id', 'version_no'],
                    'document_versions_document_version_unique'
                );
                $table->index('uploaded_by');

                $table->foreign('submission_document_id')
                    ->references('submission_document_id')
                    ->on('submission_documents');

                $table->foreign('uploaded_by')
                    ->references('user_id')
                    ->on('users');
            });
        }

        if (! Schema::hasTable('plagiarism_checks')) {
            Schema::create('plagiarism_checks', function (Blueprint $table): void {
                $table->increments('plagiarism_check_id');
                $table->unsignedInteger('version_id')->unique();
                $table->unsignedInteger('matched_version_id')->nullable();
                $table->decimal('similarity_score', 5, 2)->nullable();
                $table->enum('status', [
                    'PENDING',
                    'PROCESSING',
                    'COMPLETED',
                    'FAILED',
                ])->default('PENDING');
                $table->text('result_summary')->nullable();
                $table->string('report_path')->nullable();
                $table->string('model_name')->nullable();
                $table->string('model_version')->nullable();
                $table->timestampTz('checked_at')->nullable();
                $table->timestampTz('created_at')->useCurrent();

                $table->index('status');
                $table->index('matched_version_id');

                $table->foreign('version_id')
                    ->references('version_id')
                    ->on('document_versions');

                $table->foreign('matched_version_id')
                    ->references('version_id')
                    ->on('document_versions');
            });
        }

        if (DB::getDriverName() === 'pgsql') {
            foreach ([
                'submission_documents',
                'document_versions',
                'plagiarism_checks',
            ] as $table) {
                DB::statement(
                    'ALTER TABLE '.DB::getQueryGrammar()->wrapTable($table)
                    .' ENABLE ROW LEVEL SECURITY'
                );
            }
        }
    }

    public function down(): void
    {
        throw new LogicException(
            'Migration alur dokumen dan plagiarisme bersifat forward-only.'
        );
    }
};
