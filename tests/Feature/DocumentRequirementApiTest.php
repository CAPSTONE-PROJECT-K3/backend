<?php

use App\Models\DocumentType;
use App\Models\JobType;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

it('requires authentication to list document requirements', function () {
    $jobType = JobType::query()->create([
        'name' => 'Hot Work',
        'is_active' => true,
    ]);

    $this->getJson(
        "/api/job-types/{$jobType->job_type_id}/document-requirements"
    )
        ->assertUnauthorized()
        ->assertJsonPath('success', false);
});

it('allows supported roles to list document requirements', function (
    string $role
) {
    $user = match ($role) {
        'admin' => User::factory()->admin()->create(),
        'auditor' => User::factory()->auditor()->create(),
        'contractor' => User::factory()->create(),
    };

    $jobType = JobType::query()->create([
        'name' => 'Hot Work',
        'is_active' => true,
    ]);

    $this->actingAs($user)
        ->getJson(
            "/api/job-types/{$jobType->job_type_id}/document-requirements"
        )
        ->assertOk()
        ->assertJsonPath('success', true)
        ->assertJsonPath(
            'data.job_type_id',
            $jobType->job_type_id
        )
        ->assertJsonCount(0, 'data.requirements');
})->with([
    'admin',
    'auditor',
    'contractor',
]);

it('returns stored required and optional mappings', function () {
    $admin = User::factory()->admin()->create();

    $jobType = JobType::query()->create([
        'name' => 'Hot Work',
        'is_active' => true,
    ]);

    $requiredDocument = DocumentType::factory()->create([
        'name' => 'HSE Plan',
    ]);

    $optionalDocument = DocumentType::factory()->create([
        'name' => 'Sertifikat ISO 45001',
    ]);

    $jobType->documentTypes()->attach([
        $requiredDocument->document_type_id => [
            'is_required' => true,
        ],
        $optionalDocument->document_type_id => [
            'is_required' => false,
        ],
    ]);

    $this->actingAs($admin)
        ->getJson(
            "/api/job-types/{$jobType->job_type_id}/document-requirements"
        )
        ->assertOk()
        ->assertJsonPath('success', true)
        ->assertJsonCount(2, 'data.requirements')
        ->assertJsonPath(
            'data.requirements.0.name',
            'HSE Plan'
        )
        ->assertJsonPath(
            'data.requirements.0.is_required',
            true
        )
        ->assertJsonPath(
            'data.requirements.1.name',
            'Sertifikat ISO 45001'
        )
        ->assertJsonPath(
            'data.requirements.1.is_required',
            false
        );
});

it('replaces all document requirements and records an audit', function () {
    $admin = User::factory()->admin()->create();

    $jobType = JobType::query()->create([
        'name' => 'Hot Work',
        'is_active' => true,
    ]);

    $oldDocument = DocumentType::factory()->create([
        'name' => 'Old Document',
    ]);

    $hsePlan = DocumentType::factory()->create([
        'name' => 'HSE Plan',
    ]);

    $certificate = DocumentType::factory()->create([
        'name' => 'Sertifikat Kompetensi K3',
    ]);

    $jobType->documentTypes()->attach(
        $oldDocument->document_type_id,
        ['is_required' => true]
    );

    $this->actingAs($admin)
        ->putJson(
            "/api/job-types/{$jobType->job_type_id}/document-requirements",
            [
                'requirements' => [
                    [
                        'document_type_id' => $hsePlan->document_type_id,
                        'is_required' => true,
                    ],
                    [
                        'document_type_id' => $certificate->document_type_id,
                        'is_required' => false,
                    ],
                ],
            ]
        )
        ->assertOk()
        ->assertJsonPath('success', true)
        ->assertJsonPath(
            'message',
            'Persyaratan dokumen berhasil diperbarui'
        )
        ->assertJsonPath(
            'data.job_type_id',
            $jobType->job_type_id
        )
        ->assertJsonPath('data.total_requirements', 2);

    $this->assertDatabaseMissing('document_requirements', [
        'job_type_id' => $jobType->job_type_id,
        'document_type_id' => $oldDocument->document_type_id,
    ]);

    $this->assertDatabaseHas('document_requirements', [
        'job_type_id' => $jobType->job_type_id,
        'document_type_id' => $hsePlan->document_type_id,
        'is_required' => true,
    ]);

    $this->assertDatabaseHas('document_requirements', [
        'job_type_id' => $jobType->job_type_id,
        'document_type_id' => $certificate->document_type_id,
        'is_required' => false,
    ]);

    expect(
        DB::table('document_requirements')
            ->where('job_type_id', $jobType->job_type_id)
            ->count()
    )->toBe(2);

    $this->assertDatabaseHas('audit_logs', [
        'user_id' => $admin->user_id,
        'action' => 'DOCUMENT_REQUIREMENTS_REPLACED',
        'entity_type' => 'job_type',
        'entity_id' => $jobType->job_type_id,
    ]);
});

it('allows clearing all document requirements', function () {
    $admin = User::factory()->admin()->create();

    $jobType = JobType::query()->create([
        'name' => 'Hot Work',
        'is_active' => true,
    ]);

    $documentType = DocumentType::factory()->create();

    $jobType->documentTypes()->attach(
        $documentType->document_type_id,
        ['is_required' => true]
    );

    $this->actingAs($admin)
        ->putJson(
            "/api/job-types/{$jobType->job_type_id}/document-requirements",
            ['requirements' => []]
        )
        ->assertOk()
        ->assertJsonPath('success', true)
        ->assertJsonPath('data.total_requirements', 0);

    $this->assertDatabaseMissing('document_requirements', [
        'job_type_id' => $jobType->job_type_id,
    ]);

    $this->assertDatabaseHas('audit_logs', [
        'user_id' => $admin->user_id,
        'action' => 'DOCUMENT_REQUIREMENTS_REPLACED',
        'entity_id' => $jobType->job_type_id,
    ]);
});

it('rejects duplicate document type ids without replacing data', function () {
    $admin = User::factory()->admin()->create();

    $jobType = JobType::query()->create([
        'name' => 'Hot Work',
        'is_active' => true,
    ]);

    $documentType = DocumentType::factory()->create();

    $jobType->documentTypes()->attach(
        $documentType->document_type_id,
        ['is_required' => true]
    );

    $this->actingAs($admin)
        ->putJson(
            "/api/job-types/{$jobType->job_type_id}/document-requirements",
            [
                'requirements' => [
                    [
                        'document_type_id' => $documentType->document_type_id,
                        'is_required' => true,
                    ],
                    [
                        'document_type_id' => $documentType->document_type_id,
                        'is_required' => false,
                    ],
                ],
            ]
        )
        ->assertUnprocessable()
        ->assertJsonPath('success', false);

    $this->assertDatabaseHas('document_requirements', [
        'job_type_id' => $jobType->job_type_id,
        'document_type_id' => $documentType->document_type_id,
        'is_required' => true,
    ]);

    $this->assertDatabaseCount('audit_logs', 0);
});

it('rejects an unknown document type id without replacing data', function () {
    $admin = User::factory()->admin()->create();

    $jobType = JobType::query()->create([
        'name' => 'Hot Work',
        'is_active' => true,
    ]);

    $documentType = DocumentType::factory()->create();

    $jobType->documentTypes()->attach(
        $documentType->document_type_id,
        ['is_required' => true]
    );

    $this->actingAs($admin)
        ->putJson(
            "/api/job-types/{$jobType->job_type_id}/document-requirements",
            [
                'requirements' => [
                    [
                        'document_type_id' => 999999,
                        'is_required' => true,
                    ],
                ],
            ]
        )
        ->assertUnprocessable()
        ->assertJsonPath('success', false);

    $this->assertDatabaseHas('document_requirements', [
        'job_type_id' => $jobType->job_type_id,
        'document_type_id' => $documentType->document_type_id,
    ]);

    $this->assertDatabaseCount('audit_logs', 0);
});

it('returns not found for an unknown job type', function () {
    $admin = User::factory()->admin()->create();

    $this->actingAs($admin)
        ->getJson(
            '/api/job-types/999999/document-requirements'
        )
        ->assertNotFound()
        ->assertJsonPath('success', false)
        ->assertJsonPath(
            'message',
            'Jenis pekerjaan tidak ditemukan'
        );

    $this->actingAs($admin)
        ->putJson(
            '/api/job-types/999999/document-requirements',
            ['requirements' => []]
        )
        ->assertNotFound()
        ->assertJsonPath('success', false);
});

it('forbids an auditor from replacing document requirements', function () {
    $auditor = User::factory()->auditor()->create();

    $jobType = JobType::query()->create([
        'name' => 'Hot Work',
        'is_active' => true,
    ]);

    $this->actingAs($auditor)
        ->putJson(
            "/api/job-types/{$jobType->job_type_id}/document-requirements",
            ['requirements' => []]
        )
        ->assertForbidden()
        ->assertJsonPath('success', false);

    $this->assertDatabaseCount('audit_logs', 0);
});

it('rejects inactive requirements without deleting existing mappings or writing an audit', function (bool $required) {
    $jobType = JobType::create(['name' => 'Configured', 'is_active' => true]);
    $existing = DocumentType::factory()->create();
    $inactive = DocumentType::factory()->inactive()->create();
    $jobType->documentTypes()->attach($existing->document_type_id, ['is_required' => true]);
    $this->actingAs(User::factory()->admin()->create())
        ->putJson("/api/job-types/{$jobType->job_type_id}/document-requirements", ['requirements' => [
            ['document_type_id' => $inactive->document_type_id, 'is_required' => $required],
        ]])->assertUnprocessable()->assertJsonFragment(['field' => 'requirements.0.document_type_id']);
    $this->assertDatabaseHas('document_requirements', ['job_type_id' => $jobType->job_type_id, 'document_type_id' => $existing->document_type_id]);
    $this->assertDatabaseMissing('document_requirements', ['document_type_id' => $inactive->document_type_id]);
    $this->assertDatabaseCount('audit_logs', 0);
})->with([true, false]);
