<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('submission_document_versions')) {
            return;
        }

        DB::table('submission_document_versions')->orderBy('version_id')->chunkById(100, function ($versions): void {
            foreach ($versions as $version) {
                if ($version->disk !== 'local') {
                    throw new LogicException('Versi dokumen lama harus dipindahkan ke disk local sebelum transisi.');
                }

                $existing = DB::table('document_versions')
                    ->where('submission_document_id', $version->document_id)
                    ->where('version_no', $version->version_no)->first();

                if ($existing !== null) {
                    if ($existing->file_path !== $version->path) {
                        throw new LogicException('Versi dokumen lama berbenturan dengan versi aktif; selesaikan pemetaan sebelum melanjutkan.');
                    }

                    continue;
                }

                DB::table('document_versions')->insert([
                    'submission_document_id' => $version->document_id,
                    'version_no' => $version->version_no,
                    'file_name' => $version->original_name,
                    'file_path' => $version->path,
                    'mime_type' => $version->mime_type,
                    'file_size' => $version->size,
                    'uploaded_by' => $version->uploaded_by,
                    'uploaded_at' => $version->created_at ?? now('UTC'),
                ]);
            }
        }, 'version_id');
    }

    public function down(): void
    {
        throw new LogicException('Riwayat versi dokumen tidak boleh dihapus melalui rollback.');
    }
};
