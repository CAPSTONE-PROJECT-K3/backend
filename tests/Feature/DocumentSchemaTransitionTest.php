<?php

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;

beforeEach(function () {
    $this->originalConnection = config('database.default');
    config(['database.connections.document_transition' => [
        'driver' => 'sqlite', 'database' => ':memory:', 'foreign_key_constraints' => true,
    ], 'database.default' => 'document_transition']);
    DB::purge('document_transition');
    Schema::create('users', fn (Blueprint $table) => $table->increments('user_id'));
    Schema::create('submissions', fn (Blueprint $table) => $table->increments('submission_id'));
    Schema::create('document_types', function (Blueprint $table) {
        $table->increments('document_type_id');
        $table->string('name');
    });
    DB::table('users')->insert(['user_id' => 1]);
    DB::table('submissions')->insert([['submission_id' => 1], ['submission_id' => 2]]);
    DB::table('document_types')->insert(['document_type_id' => 1, 'name' => 'HSE Plan']);
    Storage::fake('local');
    $this->migrateFile = function (string $name): void {
        (require database_path('migrations/'.$name.'.php'))->up();
    };
});

afterEach(function () {
    DB::purge('document_transition');
    config(['database.default' => $this->originalConnection]);
});

it('upgrades legacy documents and versions without losing metadata or physical files', function () {
    ($this->migrateFile)('2026_10_29_000100_create_submission_documents_table');
    Storage::disk('local')->put('submissions/1/first.pdf', '%PDF-first');
    Storage::disk('local')->put('submissions/1/second.pdf', '%PDF-second');
    DB::table('submission_documents')->insert([
        'document_id' => 7, 'submission_id' => 1, 'uploaded_by' => 1,
        'document_type' => 'HSE Plan', 'original_name' => 'first.pdf',
        'disk' => 'local', 'path' => 'submissions/1/first.pdf',
        'mime_type' => 'application/pdf', 'size' => 10,
        'created_at' => '2026-11-01 00:00:00',
    ]);
    ($this->migrateFile)('2026_11_02_010000_add_submission_document_versions');
    $version = (array) DB::table('submission_document_versions')->first();
    unset($version['version_id']);
    DB::table('submission_document_versions')->insert([
        ...$version, 'version_no' => 2, 'original_name' => 'second.pdf',
        'path' => 'submissions/1/second.pdf', 'size' => 11,
    ]);

    DB::statement('CREATE INDEX submission_documents_expiry_index ON submission_documents("status", "valid_until")');

    foreach ([
        '2026_11_02_020000_align_submission_document_schema',
        '2026_11_02_051229_support_document_expiry_notifications',
        '2026_11_03_130017_create_submission_document_flow_tables',
        '2026_11_07_000000_copy_legacy_document_versions',
    ] as $file) {
        ($this->migrateFile)($file);
        ($this->migrateFile)($file);
    }
    // Older migrations may be retried against the upgraded/Supabase schema.
    ($this->migrateFile)('2026_11_02_010000_add_submission_document_versions');

    expect(DB::table('submission_documents')->where('submission_document_id', 7)->first())
        ->toMatchObject(['document_type_id' => 1, 'status' => 'PENDING', 'path' => 'submissions/1/first.pdf']);
    expect(DB::table('document_versions')->count())->toBe(2)
        ->and(DB::table('submission_document_versions')->count())->toBe(2)
        ->and(DB::table('document_versions')->where('version_no', 2)->value('file_path'))->toBe('submissions/1/second.pdf');
    expect(Storage::disk('local')->get('submissions/1/first.pdf'))->toBe('%PDF-first')
        ->and(Storage::disk('local')->get('submissions/1/second.pdf'))->toBe('%PDF-second');
    DB::table('submission_documents')->insert([
        'submission_id' => 2, 'document_type_id' => 1, 'status' => 'PENDING',
    ]);
    expect(DB::table('submission_documents')->count())->toBe(2);

    DB::table('document_versions')->where('version_no', 1)->update(['file_path' => 'different.pdf']);
    expect(fn () => ($this->migrateFile)('2026_11_07_000000_copy_legacy_document_versions'))
        ->toThrow(LogicException::class);
    expect(DB::table('document_versions')->where('version_no', 1)->value('file_path'))->toBe('different.pdf');

    DB::table('submission_document_versions')->where('version_no', 1)->update(['disk' => 'public']);
    expect(fn () => ($this->migrateFile)('2026_11_07_000000_copy_legacy_document_versions'))
        ->toThrow(LogicException::class);

});

it('preserves an existing modern document schema and its review data', function () {
    ($this->migrateFile)('2026_11_03_130017_create_submission_document_flow_tables');
    DB::table('submission_documents')->insert([
        'submission_document_id' => 9, 'submission_id' => 1, 'document_type_id' => 1,
        'status' => 'VALID', 'valid_until' => '2027-01-01', 'reviewer_note' => 'Keep review',
    ]);
    foreach ([
        '2026_10_29_000100_create_submission_documents_table',
        '2026_11_02_010000_add_submission_document_versions',
        '2026_11_02_020000_align_submission_document_schema',
        '2026_11_02_051229_support_document_expiry_notifications',
        '2026_11_07_000000_copy_legacy_document_versions',
    ] as $file) {
        ($this->migrateFile)($file);
    }
    expect(DB::table('submission_documents')->where('submission_document_id', 9)->first())
        ->toMatchObject(['status' => 'VALID', 'valid_until' => '2027-01-01', 'reviewer_note' => 'Keep review']);
    expect(Schema::hasIndex('submission_documents', 'submission_documents_expiry_index'))->toBeTrue();
});

it('preserves files and only maps unambiguous legacy document type names', function () {
    ($this->migrateFile)('2026_10_29_000100_create_submission_documents_table');
    DB::table('document_types')->insert([
        ['document_type_id' => 2, 'name' => 'Ambiguous'],
        ['document_type_id' => 3, 'name' => 'Ambiguous'],
    ]);
    $ids = [];
    foreach (['HSE Plan', 'Unknown legacy type', 'Ambiguous'] as $index => $name) {
        $path = "submissions/1/legacy-$index.pdf";
        Storage::disk('local')->put($path, 'legacy file');
        $ids[] = DB::table('submission_documents')->insertGetId([
            'submission_id' => 1, 'document_type' => $name, 'uploaded_by' => 1,
            'original_name' => "legacy-$index.pdf", 'disk' => 'local', 'path' => $path,
            'mime_type' => 'application/pdf', 'size' => 11, 'created_at' => now(), 'updated_at' => now(),
        ], 'document_id');
    }
    foreach ([
        '2026_11_02_010000_add_submission_document_versions',
        '2026_11_02_020000_align_submission_document_schema',
        '2026_11_03_130017_create_submission_document_flow_tables',
        '2026_11_07_000000_copy_legacy_document_versions',
    ] as $file) {
        ($this->migrateFile)($file);
        ($this->migrateFile)($file);
    }
    expect(DB::table('submission_documents')->where('submission_document_id', $ids[0])->value('document_type_id'))->toBe(1);
    foreach (array_slice($ids, 1) as $id) {
        expect(DB::table('submission_documents')->where('submission_document_id', $id)->value('document_type_id'))->toBeNull();
    }
    expect(DB::table('document_versions')->count())->toBe(3);
    foreach ($ids as $index => $id) {
        $version = DB::table('document_versions')->where('submission_document_id', $id)->first();
        expect($version->file_name)->toBe("legacy-$index.pdf")
            ->and(Storage::disk('local')->get($version->file_path))->toBe('legacy file');
    }
});
