<?php

use App\Models\DocumentType;
use App\Models\JobType;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;

uses(RefreshDatabase::class);

it('preserves existing module tables and data when up runs again', function () {
    $jobType = JobType::query()->create([
        'name' => 'Hot Work',
        'is_active' => true,
    ]);

    $documentType = DocumentType::factory()->create([
        'name' => 'HSE Plan',
        'requires_expiry' => false,
        'is_active' => true,
    ]);

    $jobType->documentTypes()->attach(
        $documentType->document_type_id,
        ['is_required' => true]
    );

    $migration = require database_path(
        'migrations/2026_10_31_085108_create_document_module_tables.php'
    );

    $migration->up();

    expect(Schema::hasColumns('document_types', [
        'document_type_id',
        'name',
        'category',
        'description',
        'requires_expiry',
        'is_active',
    ]))->toBeTrue();

    expect(Schema::hasColumns('document_requirements', [
        'requirement_id',
        'job_type_id',
        'document_type_id',
        'is_required',
    ]))->toBeTrue();

    $this->assertDatabaseHas('document_types', [
        'document_type_id' => $documentType->document_type_id,
        'name' => 'HSE Plan',
    ]);

    $this->assertDatabaseHas('document_requirements', [
        'job_type_id' => $jobType->job_type_id,
        'document_type_id' => $documentType->document_type_id,
        'is_required' => true,
    ]);
});

it('refuses rollback and preserves module tables', function () {
    $migration = require database_path(
        'migrations/2026_10_31_085108_create_document_module_tables.php'
    );

    expect(
        fn () => $migration->down()
    )->toThrow(
        LogicException::class,
        'Migration Module 4 bersifat forward-only agar tabel Supabase tidak terhapus.'
    );

    expect(Schema::hasTable('document_types'))->toBeTrue();
    expect(Schema::hasTable('document_requirements'))->toBeTrue();
});
