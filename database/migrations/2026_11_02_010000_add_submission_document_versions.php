<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('submission_documents', 'document_id')) {
            return;
        }

        if (! Schema::hasColumn('submission_documents', 'document_type_id')) {
            Schema::table('submission_documents', function (Blueprint $table): void {
                $table->unsignedInteger('document_type_id')->nullable();
                $table->foreign('document_type_id')->references('document_type_id')->on('document_types');
            });
        }
        if (! Schema::hasTable('submission_document_versions')) {
            Schema::create('submission_document_versions', function (Blueprint $table): void {
                $table->increments('version_id');
                $table->unsignedInteger('document_id');
                $table->unsignedInteger('version_no');
                $table->unsignedInteger('uploaded_by');
                $table->string('original_name');
                $table->string('disk');
                $table->string('path')->unique();
                $table->string('mime_type');
                $table->unsignedBigInteger('size');
                $table->timestamps();
                $table->unique(['document_id', 'version_no']);
                $table->foreign('document_id')->references('document_id')->on('submission_documents');
                $table->foreign('uploaded_by')->references('user_id')->on('users');
            });
        }

        $types = DB::table('document_types')->get()->groupBy('name');
        DB::table('submission_documents')->orderBy('document_id')->chunkById(100, function ($documents) use ($types): void {
            foreach ($documents as $document) {
                if (DB::table('submission_document_versions')->where('document_id', $document->document_id)->exists()) {
                    continue;
                }
                $matches = $types->get($document->document_type);
                if ($document->document_type_id === null && $matches?->count() === 1) {
                    DB::table('submission_documents')->where('document_id', $document->document_id)
                        ->update(['document_type_id' => $matches->first()->document_type_id]);
                }
                DB::table('submission_document_versions')->insert([
                    'document_id' => $document->document_id,
                    'version_no' => 1,
                    'uploaded_by' => $document->uploaded_by,
                    'original_name' => $document->original_name,
                    'disk' => $document->disk,
                    'path' => $document->path,
                    'mime_type' => $document->mime_type,
                    'size' => $document->size,
                    'created_at' => $document->created_at,
                    'updated_at' => $document->updated_at,
                ]);
            }
        }, 'document_id');
    }

    public function down(): void
    {
        throw new LogicException('Migrasi versi dokumen bersifat forward-only agar riwayat berkas tidak terhapus.');
    }
};
