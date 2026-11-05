<?php

use App\Models\DocumentType;
use App\Models\DocumentVersion;
use App\Models\JobType;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

function prepareDocumentReview(
    object $test
): array {
    $auditor = User::factory()->auditor()->create([
        'is_active' => true,
    ]);

    DB::table('submissions')
        ->where('submission_id', $test->submissionId)
        ->update([
            'status' => 'DOCUMENT_REVIEW',
            'current_stage' => 'Verifikasi dokumen',
            'updated_at' => now(),
        ]);

    $assignmentId = DB::table(
        'auditor_assignments'
    )->insertGetId([
        'submission_id' => $test->submissionId,
        'auditor_id' => $auditor->user_id,
        'assigned_at' => now(),
        'priority' => 'MEDIUM',
        'status' => 'PENDING',
        'created_at' => now(),
        'updated_at' => now(),
    ], 'assignment_id');

    $documentId = DB::table(
        'submission_documents'
    )->insertGetId([
        'submission_id' => $test->submissionId,
        'document_type_id' => $test->documentType->document_type_id,
        'status' => 'PENDING',
        'created_at' => now(),
        'updated_at' => now(),
    ], 'submission_document_id');

    return [
        $auditor,
        $documentId,
        $assignmentId,
    ];
}

beforeEach(function () {
    Storage::fake('local');

    config()->set('csms.plagiarism.risk_threshold', 70);

    $this->contractorId = DB::table('contractors')->insertGetId([
        'company_name' => 'PT Document Test',
        'is_active' => true,
        'created_at' => now(),
        'updated_at' => now(),
    ], 'contractor_id');

    $this->contractorUser = User::factory()->create([
        'contractor_id' => $this->contractorId,
        'is_active' => true,
    ]);

    $this->jobType = JobType::create([
        'name' => 'Document Flow Test',
        'is_active' => true,
    ]);

    $this->documentType = DocumentType::create([
        'name' => 'HSE Plan',
        'category' => 'K3',
        'requires_expiry' => false,
        'is_active' => true,
    ]);

    DB::table('document_requirements')->insert([
        'job_type_id' => $this->jobType->job_type_id,
        'document_type_id' => $this->documentType->document_type_id,
        'is_required' => true,
    ]);

    $this->submissionId = DB::table('submissions')->insertGetId([
        'submission_no' => 'CSMS-2026-8001',
        'contractor_id' => $this->contractorId,
        'job_type_id' => $this->jobType->job_type_id,
        'project_name' => 'Document Test Project',
        'status' => 'DRAFT',
        'current_stage' => 'Penyusunan dokumen',
        'created_at' => now(),
        'updated_at' => now(),
    ], 'submission_id');
});

it('uploads the first document to private storage', function () {
    $response = $this
        ->actingAs($this->contractorUser)
        ->post("/api/submissions/{$this->submissionId}/documents", [
            'document_type_id' => $this
                ->documentType
                ->document_type_id,
            'file' => UploadedFile::fake()->create(
                'hse-plan.pdf',
                100,
                'application/pdf'
            ),
        ]);

    $response
        ->assertCreated()
        ->assertJsonPath('success', true)
        ->assertJsonPath(
            'message',
            'Dokumen berhasil diunggah'
        )
        ->assertJsonPath('data.status', 'PENDING')
        ->assertJsonPath('data.version.version_no', 1)
        ->assertJsonPath(
            'data.version.file_name',
            'hse-plan.pdf'
        );

    $documentId = $response->json(
        'data.submission_document_id'
    );

    $version = DocumentVersion::query()
        ->where(
            'submission_document_id',
            $documentId
        )
        ->firstOrFail();

    Storage::disk('local')->assertExists($version->file_path);

    $this->assertDatabaseHas('submission_documents', [
        'submission_document_id' => $documentId,
        'submission_id' => $this->submissionId,
        'document_type_id' => $this
            ->documentType
            ->document_type_id,
        'status' => 'PENDING',
    ]);

    $this->assertDatabaseHas('document_versions', [
        'version_id' => $version->version_id,
        'submission_document_id' => $documentId,
        'version_no' => 1,
        'uploaded_by' => $this->contractorUser->user_id,
    ]);

    $this->assertDatabaseHas('audit_logs', [
        'user_id' => $this->contractorUser->user_id,
        'submission_id' => $this->submissionId,
        'action' => 'UPLOAD_DOCUMENT',
        'entity_type' => 'submission_document',
        'entity_id' => $documentId,
    ]);
});

it('requires a future expiry date when configured', function () {
    $expiringType = DocumentType::create([
        'name' => 'Sertifikat K3',
        'category' => 'Sertifikasi',
        'requires_expiry' => true,
        'is_active' => true,
    ]);

    DB::table('document_requirements')->insert([
        'job_type_id' => $this->jobType->job_type_id,
        'document_type_id' => $expiringType->document_type_id,
        'is_required' => true,
    ]);

    $this
        ->actingAs($this->contractorUser)
        ->post("/api/submissions/{$this->submissionId}/documents", [
            'document_type_id' => $expiringType
                ->document_type_id,
            'file' => UploadedFile::fake()->create(
                'sertifikat.pdf',
                100,
                'application/pdf'
            ),
        ])
        ->assertUnprocessable()
        ->assertJsonPath(
            'message',
            'valid_until wajib untuk tipe dokumen ini'
        );

    $this->assertDatabaseCount('submission_documents', 0);
    Storage::disk('local')->assertDirectoryEmpty('/');
});

it('denies another contractor from uploading a document', function () {
    $otherContractorId = DB::table('contractors')->insertGetId([
        'company_name' => 'PT Contractor Lain',
        'is_active' => true,
        'created_at' => now(),
        'updated_at' => now(),
    ], 'contractor_id');

    $otherUser = User::factory()->create([
        'contractor_id' => $otherContractorId,
        'is_active' => true,
    ]);

    $this
        ->actingAs($otherUser)
        ->post("/api/submissions/{$this->submissionId}/documents", [
            'document_type_id' => $this
                ->documentType
                ->document_type_id,
            'file' => UploadedFile::fake()->create(
                'hse-plan.pdf',
                100,
                'application/pdf'
            ),
        ])
        ->assertForbidden();

    $this->assertDatabaseCount('submission_documents', 0);
    Storage::disk('local')->assertDirectoryEmpty('/');
});

it('uploads a new version and preserves the old version', function () {
    $initialResponse = $this
        ->actingAs($this->contractorUser)
        ->post("/api/submissions/{$this->submissionId}/documents", [
            'document_type_id' => $this
                ->documentType
                ->document_type_id,
            'file' => UploadedFile::fake()->create(
                'hse-plan-v1.pdf',
                100,
                'application/pdf'
            ),
        ])
        ->assertCreated();

    $documentId = $initialResponse->json(
        'data.submission_document_id'
    );

    DB::table('submissions')
        ->where('submission_id', $this->submissionId)
        ->update(['status' => 'REVISION']);

    DB::table('submission_documents')
        ->where('submission_document_id', $documentId)
        ->update([
            'status' => 'REVISION_REQUIRED',
            'reviewer_id' => $this->contractorUser->user_id,
            'reviewer_note' => 'Dokumen perlu diperbaiki',
            'reviewed_at' => now(),
        ]);

    $response = $this
        ->actingAs($this->contractorUser)
        ->post("/api/submission-documents/{$documentId}/versions", [
            'file' => UploadedFile::fake()->create(
                'hse-plan-v2.pdf',
                120,
                'application/pdf'
            ),
        ]);

    $response
        ->assertCreated()
        ->assertJsonPath('success', true)
        ->assertJsonPath(
            'message',
            'Versi baru dokumen berhasil diunggah'
        )
        ->assertJsonPath(
            'data.submission_document_id',
            $documentId
        )
        ->assertJsonPath('data.status', 'PENDING')
        ->assertJsonPath('data.version.version_no', 2)
        ->assertJsonPath(
            'data.version.file_name',
            'hse-plan-v2.pdf'
        );

    expect(
        DocumentVersion::query()
            ->where('submission_document_id', $documentId)
            ->count()
    )->toBe(2);

    foreach (
        DocumentVersion::query()
            ->where('submission_document_id', $documentId)
            ->get() as $version
    ) {
        Storage::disk('local')->assertExists(
            $version->file_path
        );
    }

    $this->assertDatabaseHas('submission_documents', [
        'submission_document_id' => $documentId,
        'status' => 'PENDING',
        'reviewer_id' => null,
        'reviewer_note' => null,
        'reviewed_at' => null,
    ]);

    $this->assertDatabaseHas('audit_logs', [
        'user_id' => $this->contractorUser->user_id,
        'submission_id' => $this->submissionId,
        'action' => 'UPLOAD_DOCUMENT_VERSION',
        'entity_type' => 'submission_document',
        'entity_id' => $documentId,
    ]);
});

it('rejects a new version when its lifecycle does not allow it', function () {
    $initialResponse = $this
        ->actingAs($this->contractorUser)
        ->post("/api/submissions/{$this->submissionId}/documents", [
            'document_type_id' => $this
                ->documentType
                ->document_type_id,
            'file' => UploadedFile::fake()->create(
                'hse-plan-v1.pdf',
                100,
                'application/pdf'
            ),
        ])
        ->assertCreated();

    $documentId = $initialResponse->json(
        'data.submission_document_id'
    );

    DB::table('submissions')
        ->where('submission_id', $this->submissionId)
        ->update(['status' => 'DOCUMENT_REVIEW']);

    $this
        ->actingAs($this->contractorUser)
        ->post("/api/submission-documents/{$documentId}/versions", [
            'file' => UploadedFile::fake()->create(
                'hse-plan-v2.pdf',
                100,
                'application/pdf'
            ),
        ])
        ->assertConflict()
        ->assertJsonPath(
            'message',
            'Versi baru tidak dapat diunggah pada status saat ini'
        );

    expect(
        DocumentVersion::query()
            ->where('submission_document_id', $documentId)
            ->count()
    )->toBe(1);

    $this->assertDatabaseMissing('audit_logs', [
        'submission_id' => $this->submissionId,
        'action' => 'UPLOAD_DOCUMENT_VERSION',
    ]);
});

it('prevents another contractor from uploading a version', function () {
    $initialResponse = $this
        ->actingAs($this->contractorUser)
        ->post("/api/submissions/{$this->submissionId}/documents", [
            'document_type_id' => $this
                ->documentType
                ->document_type_id,
            'file' => UploadedFile::fake()->create(
                'hse-plan-v1.pdf',
                100,
                'application/pdf'
            ),
        ])
        ->assertCreated();

    $documentId = $initialResponse->json(
        'data.submission_document_id'
    );

    DB::table('submission_documents')
        ->where('submission_document_id', $documentId)
        ->update(['status' => 'REVISION_REQUIRED']);

    $otherContractorId = DB::table('contractors')->insertGetId([
        'company_name' => 'PT Contractor Lain',
        'is_active' => true,
        'created_at' => now(),
        'updated_at' => now(),
    ], 'contractor_id');

    $otherUser = User::factory()->create([
        'contractor_id' => $otherContractorId,
        'is_active' => true,
    ]);

    $this
        ->actingAs($otherUser)
        ->post("/api/submission-documents/{$documentId}/versions", [
            'file' => UploadedFile::fake()->create(
                'dokumen-asing.pdf',
                100,
                'application/pdf'
            ),
        ])
        ->assertForbidden();

    expect(
        DocumentVersion::query()
            ->where('submission_document_id', $documentId)
            ->count()
    )->toBe(1);
});

it('lists document versions newest first', function () {
    $initialResponse = $this
        ->actingAs($this->contractorUser)
        ->post("/api/submissions/{$this->submissionId}/documents", [
            'document_type_id' => $this
                ->documentType
                ->document_type_id,
            'file' => UploadedFile::fake()->create(
                'hse-plan-v1.pdf',
                100,
                'application/pdf'
            ),
        ])
        ->assertCreated();

    $documentId = $initialResponse->json(
        'data.submission_document_id'
    );

    $this
        ->actingAs($this->contractorUser)
        ->post("/api/submission-documents/{$documentId}/versions", [
            'file' => UploadedFile::fake()->create(
                'hse-plan-v2.pdf',
                120,
                'application/pdf'
            ),
        ])
        ->assertCreated();

    $this
        ->actingAs($this->contractorUser)
        ->getJson("/api/submission-documents/{$documentId}/versions")
        ->assertOk()
        ->assertJsonPath('success', true)
        ->assertJsonCount(2, 'data')
        ->assertJsonPath('data.0.version_no', 2)
        ->assertJsonPath(
            'data.0.file_name',
            'hse-plan-v2.pdf'
        )
        ->assertJsonPath(
            'data.0.uploaded_by.user_id',
            $this->contractorUser->user_id
        )
        ->assertJsonPath(
            'data.0.uploaded_by.name',
            $this->contractorUser->name
        )
        ->assertJsonPath('data.1.version_no', 1)
        ->assertJsonMissingPath('data.0.file_path');
});

it('downloads a private document and records audit', function () {
    $uploadResponse = $this
        ->actingAs($this->contractorUser)
        ->post("/api/submissions/{$this->submissionId}/documents", [
            'document_type_id' => $this
                ->documentType
                ->document_type_id,
            'file' => UploadedFile::fake()->create(
                'hse-plan.pdf',
                100,
                'application/pdf'
            ),
        ])
        ->assertCreated();

    $versionId = $uploadResponse->json(
        'data.version.version_id'
    );

    $this
        ->actingAs($this->contractorUser)
        ->get("/api/document-versions/{$versionId}/download")
        ->assertOk()
        ->assertHeader('content-type', 'application/pdf')
        ->assertDownload('hse-plan.pdf');

    $this->assertDatabaseHas('audit_logs', [
        'user_id' => $this->contractorUser->user_id,
        'submission_id' => $this->submissionId,
        'action' => 'DOWNLOAD_DOCUMENT',
        'entity_type' => 'document_version',
        'entity_id' => $versionId,
    ]);
});

it('enforces access to version history and downloads', function () {
    $uploadResponse = $this
        ->actingAs($this->contractorUser)
        ->post("/api/submissions/{$this->submissionId}/documents", [
            'document_type_id' => $this
                ->documentType
                ->document_type_id,
            'file' => UploadedFile::fake()->create(
                'hse-plan.pdf',
                100,
                'application/pdf'
            ),
        ])
        ->assertCreated();

    $documentId = $uploadResponse->json(
        'data.submission_document_id'
    );

    $versionId = $uploadResponse->json(
        'data.version.version_id'
    );

    $otherContractorId = DB::table('contractors')->insertGetId([
        'company_name' => 'PT Contractor Tidak Berhak',
        'is_active' => true,
        'created_at' => now(),
        'updated_at' => now(),
    ], 'contractor_id');

    $otherContractor = User::factory()->create([
        'contractor_id' => $otherContractorId,
        'is_active' => true,
    ]);

    $auditor = User::factory()->auditor()->create([
        'is_active' => true,
    ]);

    $admin = User::factory()->admin()->create([
        'is_active' => true,
    ]);

    $this
        ->actingAs($otherContractor)
        ->getJson("/api/submission-documents/{$documentId}/versions")
        ->assertForbidden();

    $this
        ->actingAs($otherContractor)
        ->get("/api/document-versions/{$versionId}/download")
        ->assertForbidden();

    $this
        ->actingAs($auditor)
        ->getJson("/api/submission-documents/{$documentId}/versions")
        ->assertForbidden();

    DB::table('auditor_assignments')->insert([
        'submission_id' => $this->submissionId,
        'auditor_id' => $auditor->user_id,
        'assigned_at' => now(),
        'priority' => 'MEDIUM',
        'status' => 'IN_PROGRESS',
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    $this
        ->actingAs($auditor)
        ->getJson("/api/submission-documents/{$documentId}/versions")
        ->assertOk();

    $this
        ->actingAs($admin)
        ->getJson("/api/submission-documents/{$documentId}/versions")
        ->assertOk();
});

it('returns checklist with missing documents and plagiarism risk', function () {
    $certificateType = DocumentType::create([
        'name' => 'Sertifikat K3',
        'category' => 'Sertifikasi',
        'requires_expiry' => true,
        'is_active' => true,
    ]);

    DB::table('document_requirements')->insert([
        'job_type_id' => $this->jobType->job_type_id,
        'document_type_id' => $certificateType
            ->document_type_id,
        'is_required' => true,
    ]);

    $uploadResponse = $this
        ->actingAs($this->contractorUser)
        ->post("/api/submissions/{$this->submissionId}/documents", [
            'document_type_id' => $this
                ->documentType
                ->document_type_id,
            'file' => UploadedFile::fake()->create(
                'hse-plan.pdf',
                100,
                'application/pdf'
            ),
        ])
        ->assertCreated();

    $versionId = $uploadResponse->json(
        'data.version.version_id'
    );

    DB::table('plagiarism_checks')->insert([
        'version_id' => $versionId,
        'matched_version_id' => null,
        'similarity_score' => 75.5,
        'status' => 'COMPLETED',
        'result_summary' => 'Kemiripan tinggi',
        'checked_at' => now(),
        'created_at' => now(),
    ]);

    $this
        ->actingAs($this->contractorUser)
        ->getJson(
            "/api/submissions/{$this->submissionId}/document-checklist"
        )
        ->assertOk()
        ->assertJsonPath('success', true)
        ->assertJsonPath(
            'data.submission_id',
            $this->submissionId
        )
        ->assertJsonCount(2, 'data.items')
        ->assertJsonPath(
            'data.items.0.document_type_id',
            $this->documentType->document_type_id
        )
        ->assertJsonPath(
            'data.items.0.submission_document.similarity_score',
            75.5
        )
        ->assertJsonPath(
            'data.items.0.submission_document.is_risk_flagged',
            true
        )
        ->assertJsonPath(
            'data.items.0.submission_document.latest_version.version_no',
            1
        )
        ->assertJsonPath(
            'data.items.1.document_type_id',
            $certificateType->document_type_id
        )
        ->assertJsonPath(
            'data.items.1.submission_document',
            null
        )
        ->assertJsonPath(
            'data.summary.required_total',
            2
        )
        ->assertJsonPath('data.summary.uploaded', 1)
        ->assertJsonPath('data.summary.complete', false);
});

it('marks checklist complete and handles a low risk score', function () {
    $uploadResponse = $this
        ->actingAs($this->contractorUser)
        ->post("/api/submissions/{$this->submissionId}/documents", [
            'document_type_id' => $this
                ->documentType
                ->document_type_id,
            'file' => UploadedFile::fake()->create(
                'hse-plan.pdf',
                100,
                'application/pdf'
            ),
        ])
        ->assertCreated();

    DB::table('plagiarism_checks')->insert([
        'version_id' => $uploadResponse->json(
            'data.version.version_id'
        ),
        'similarity_score' => 20,
        'status' => 'COMPLETED',
        'checked_at' => now(),
        'created_at' => now(),
    ]);

    $this
        ->actingAs($this->contractorUser)
        ->getJson(
            "/api/submissions/{$this->submissionId}/document-checklist"
        )
        ->assertOk()
        ->assertJsonPath(
            'data.items.0.submission_document.is_risk_flagged',
            false
        )
        ->assertJsonPath(
            'data.summary.required_total',
            1
        )
        ->assertJsonPath('data.summary.uploaded', 1)
        ->assertJsonPath('data.summary.complete', true);
});

it('restricts checklist access by ownership and assignment', function () {
    $otherContractorId = DB::table('contractors')->insertGetId([
        'company_name' => 'PT Checklist Lain',
        'is_active' => true,
        'created_at' => now(),
        'updated_at' => now(),
    ], 'contractor_id');

    $otherContractor = User::factory()->create([
        'contractor_id' => $otherContractorId,
        'is_active' => true,
    ]);

    $auditor = User::factory()->auditor()->create([
        'is_active' => true,
    ]);

    $admin = User::factory()->admin()->create([
        'is_active' => true,
    ]);

    $url = "/api/submissions/{$this->submissionId}/document-checklist";

    $this->actingAs($otherContractor)
        ->getJson($url)
        ->assertForbidden();

    $this->actingAs($auditor)
        ->getJson($url)
        ->assertForbidden();

    DB::table('auditor_assignments')->insert([
        'submission_id' => $this->submissionId,
        'auditor_id' => $auditor->user_id,
        'assigned_at' => now(),
        'priority' => 'MEDIUM',
        'status' => 'IN_PROGRESS',
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    $this->actingAs($auditor)
        ->getJson($url)
        ->assertOk();

    $this->actingAs($admin)
        ->getJson($url)
        ->assertOk();
});

it('reviews a document requiring revision', function () {
    [$auditor, $documentId] = prepareDocumentReview($this);

    $this->actingAs($auditor)
        ->putJson(
            "/api/submission-documents/{$documentId}/review",
            [
                'status' => 'REVISION_REQUIRED',
                'reviewer_note' => 'Tanda tangan penanggung jawab belum ada',
            ]
        )
        ->assertOk()
        ->assertJsonPath('success', true)
        ->assertJsonPath(
            'message',
            'Dokumen berhasil diverifikasi'
        )
        ->assertJsonPath(
            'data.submission_document_id',
            $documentId
        )
        ->assertJsonPath(
            'data.status',
            'REVISION_REQUIRED'
        )
        ->assertJsonPath(
            'data.all_required_valid',
            false
        )
        ->assertJsonPath(
            'data.submission_status',
            'DOCUMENT_REVIEW'
        );

    $this->assertDatabaseHas('submission_documents', [
        'submission_document_id' => $documentId,
        'status' => 'REVISION_REQUIRED',
        'reviewer_id' => $auditor->user_id,
        'reviewer_note' => 'Tanda tangan penanggung jawab belum ada',
    ]);

    $this->assertDatabaseHas('audit_logs', [
        'user_id' => $auditor->user_id,
        'submission_id' => $this->submissionId,
        'action' => 'REVIEW_DOCUMENT',
        'entity_type' => 'submission_document',
        'entity_id' => $documentId,
    ]);
});

it('moves submission to evaluation when all required documents are valid', function () {
    [
        $auditor,
        $documentId,
        $assignmentId,
    ] = prepareDocumentReview($this);

    $this->actingAs($auditor)
        ->putJson(
            "/api/submission-documents/{$documentId}/review",
            ['status' => 'VALID']
        )
        ->assertOk()
        ->assertJsonPath('data.status', 'VALID')
        ->assertJsonPath(
            'data.all_required_valid',
            true
        )
        ->assertJsonPath(
            'data.submission_status',
            'EVALUATION'
        );

    $this->assertDatabaseHas('submissions', [
        'submission_id' => $this->submissionId,
        'status' => 'EVALUATION',
        'current_stage' => 'Evaluasi',
    ]);

    $this->assertDatabaseHas(
        'submission_status_history',
        [
            'submission_id' => $this->submissionId,
            'changed_by' => $auditor->user_id,
            'stage' => 'Evaluasi',
            'status' => 'EVALUATION',
        ]
    );

    $this->assertDatabaseHas('auditor_assignments', [
        'assignment_id' => $assignmentId,
        'status' => 'IN_PROGRESS',
    ]);
});

it('requires a reviewer note for a non valid review', function () {
    [$auditor, $documentId] = prepareDocumentReview($this);

    $this->actingAs($auditor)
        ->putJson(
            "/api/submission-documents/{$documentId}/review",
            ['status' => 'INVALID']
        )
        ->assertUnprocessable()
        ->assertJsonPath('success', false)
        ->assertJsonPath('message', 'Data tidak valid.')
        ->assertJsonPath(
            'errors.0.field',
            'reviewer_note'
        );

    $this->assertDatabaseHas('submission_documents', [
        'submission_document_id' => $documentId,
        'status' => 'PENDING',
        'reviewer_id' => null,
    ]);

    $this->assertDatabaseMissing('audit_logs', [
        'action' => 'REVIEW_DOCUMENT',
        'entity_id' => $documentId,
    ]);
});

it('denies an auditor without an active assignment from reviewing', function () {
    [, $documentId] = prepareDocumentReview($this);

    $otherAuditor = User::factory()->auditor()->create([
        'is_active' => true,
    ]);

    $this->actingAs($otherAuditor)
        ->putJson(
            "/api/submission-documents/{$documentId}/review",
            ['status' => 'VALID']
        )
        ->assertForbidden()
        ->assertJsonPath(
            'message',
            'Dokumen bukan bagian dari tugas auditor'
        );

    $this->assertDatabaseHas('submission_documents', [
        'submission_document_id' => $documentId,
        'status' => 'PENDING',
    ]);
});

it('rejects document review outside document review status', function () {
    [$auditor, $documentId] = prepareDocumentReview($this);

    DB::table('submissions')
        ->where('submission_id', $this->submissionId)
        ->update([
            'status' => 'EVALUATION',
            'current_stage' => 'Evaluasi',
        ]);

    $this->actingAs($auditor)
        ->putJson(
            "/api/submission-documents/{$documentId}/review",
            ['status' => 'VALID']
        )
        ->assertConflict()
        ->assertJsonPath(
            'message',
            'Pengajuan tidak sedang dalam tahap verifikasi dokumen'
        );

    $this->assertDatabaseHas('submission_documents', [
        'submission_document_id' => $documentId,
        'status' => 'PENDING',
    ]);
});

it('requests document revision with history audit and notifications', function () {
    [$auditor, $documentId] = prepareDocumentReview($this);

    DB::table('submission_documents')
        ->where('submission_document_id', $documentId)
        ->update([
            'status' => 'REVISION_REQUIRED',
            'reviewer_id' => $auditor->user_id,
            'reviewer_note' => 'Tanda tangan belum tersedia',
            'reviewed_at' => now(),
            'updated_at' => now(),
        ]);

    $secondContractorUser = User::factory()->create([
        'contractor_id' => $this->contractorId,
        'is_active' => true,
    ]);

    $inactiveContractorUser = User::factory()->create([
        'contractor_id' => $this->contractorId,
        'is_active' => false,
    ]);

    $this->actingAs($auditor)
        ->putJson(
            "/api/submissions/{$this->submissionId}/request-revision",
            [
                'note' => 'Mohon perbaiki dokumen dan unggah ulang',
            ]
        )
        ->assertOk()
        ->assertJsonPath('success', true)
        ->assertJsonPath(
            'message',
            'Permintaan revisi berhasil dikirim'
        )
        ->assertJsonPath(
            'data.submission_id',
            $this->submissionId
        )
        ->assertJsonPath('data.status', 'REVISION');

    $this->assertDatabaseHas('submissions', [
        'submission_id' => $this->submissionId,
        'status' => 'REVISION',
        'current_stage' => 'Perbaikan dokumen',
    ]);

    $this->assertDatabaseHas(
        'submission_status_history',
        [
            'submission_id' => $this->submissionId,
            'changed_by' => $auditor->user_id,
            'stage' => 'Perbaikan dokumen',
            'status' => 'REVISION',
            'note' => 'Mohon perbaiki dokumen dan unggah ulang',
        ]
    );

    foreach ([
        $this->contractorUser->user_id,
        $secondContractorUser->user_id,
    ] as $recipientId) {
        $this->assertDatabaseHas('notifications', [
            'user_id' => $recipientId,
            'submission_id' => $this->submissionId,
            'category' => 'Pengajuan',
            'channel' => 'IN_APP',
            'delivery_status' => 'SENT',
        ]);

        $this->assertDatabaseHas('notifications', [
            'user_id' => $recipientId,
            'submission_id' => $this->submissionId,
            'category' => 'Pengajuan',
            'channel' => 'EMAIL',
            'delivery_status' => 'PENDING',
        ]);
    }

    $this->assertDatabaseMissing('notifications', [
        'user_id' => $inactiveContractorUser->user_id,
        'submission_id' => $this->submissionId,
    ]);

    $this->assertDatabaseCount('notifications', 4);

    $this->assertDatabaseHas('audit_logs', [
        'user_id' => $auditor->user_id,
        'submission_id' => $this->submissionId,
        'action' => 'REQUEST_REVISION',
        'entity_type' => 'submission',
        'entity_id' => $this->submissionId,
    ]);
});

it('rejects revision request when no document needs revision', function () {
    [$auditor] = prepareDocumentReview($this);

    $this->actingAs($auditor)
        ->putJson(
            "/api/submissions/{$this->submissionId}/request-revision",
            [
                'note' => 'Mohon lakukan revisi',
            ]
        )
        ->assertUnprocessable()
        ->assertJsonPath(
            'message',
            'Tidak ada dokumen yang memerlukan revisi'
        );

    $this->assertDatabaseHas('submissions', [
        'submission_id' => $this->submissionId,
        'status' => 'DOCUMENT_REVIEW',
    ]);

    $this->assertDatabaseCount('notifications', 0);

    $this->assertDatabaseMissing('audit_logs', [
        'action' => 'REQUEST_REVISION',
    ]);
});

it('denies revision request from an unassigned auditor', function () {
    [, $documentId] = prepareDocumentReview($this);

    DB::table('submission_documents')
        ->where('submission_document_id', $documentId)
        ->update([
            'status' => 'INVALID',
            'reviewer_note' => 'Dokumen tidak lengkap',
            'updated_at' => now(),
        ]);

    $otherAuditor = User::factory()->auditor()->create([
        'is_active' => true,
    ]);

    $this->actingAs($otherAuditor)
        ->putJson(
            "/api/submissions/{$this->submissionId}/request-revision",
            ['note' => 'Mohon lakukan revisi']
        )
        ->assertForbidden()
        ->assertJsonPath(
            'message',
            'Pengajuan bukan bagian dari tugas auditor'
        );

    $this->assertDatabaseHas('submissions', [
        'submission_id' => $this->submissionId,
        'status' => 'DOCUMENT_REVIEW',
    ]);
});

it('rejects revision request outside document review status', function () {
    [$auditor, $documentId] = prepareDocumentReview($this);

    DB::table('submission_documents')
        ->where('submission_document_id', $documentId)
        ->update([
            'status' => 'INVALID',
            'reviewer_note' => 'Dokumen tidak lengkap',
            'updated_at' => now(),
        ]);

    DB::table('submissions')
        ->where('submission_id', $this->submissionId)
        ->update([
            'status' => 'EVALUATION',
            'current_stage' => 'Evaluasi',
        ]);

    $this->actingAs($auditor)
        ->putJson(
            "/api/submissions/{$this->submissionId}/request-revision",
            ['note' => 'Mohon lakukan revisi']
        )
        ->assertConflict()
        ->assertJsonPath(
            'message',
            'Pengajuan tidak sedang dalam tahap verifikasi dokumen'
        );

    $this->assertDatabaseCount('notifications', 0);
});

it('requires a note when requesting revision', function () {
    [$auditor] = prepareDocumentReview($this);

    $this->actingAs($auditor)
        ->putJson(
            "/api/submissions/{$this->submissionId}/request-revision",
            []
        )
        ->assertUnprocessable()
        ->assertJsonPath('success', false)
        ->assertJsonPath(
            'errors.0.field',
            'note'
        );

    $this->assertDatabaseHas('submissions', [
        'submission_id' => $this->submissionId,
        'status' => 'DOCUMENT_REVIEW',
    ]);
});

it('accepts an expiry date without a valid from date', function () {
    $expiringType = DocumentType::create([
        'name' => 'Sertifikat Expiry Only',
        'category' => 'Sertifikasi',
        'requires_expiry' => true,
        'is_active' => true,
    ]);

    DB::table('document_requirements')->insert([
        'job_type_id' => $this->jobType->job_type_id,
        'document_type_id' => $expiringType->document_type_id,
        'is_required' => true,
    ]);

    $validUntil = now('UTC')
        ->addYear()
        ->format('Y-m-d');

    $this->actingAs($this->contractorUser)
        ->post(
            "/api/submissions/{$this->submissionId}/documents",
            [
                'document_type_id' => $expiringType->document_type_id,
                'file' => UploadedFile::fake()->create(
                    'sertifikat.pdf',
                    100,
                    'application/pdf'
                ),
                'valid_until' => $validUntil,
            ]
        )
        ->assertCreated()
        ->assertJsonPath('data.valid_from', null)
        ->assertJsonPath('data.valid_until', $validUntil);
});

it('accepts an expiry date without valid from for a new version', function () {
    $expiringType = DocumentType::create([
        'name' => 'Sertifikat Version Expiry',
        'category' => 'Sertifikasi',
        'requires_expiry' => true,
        'is_active' => true,
    ]);

    DB::table('document_requirements')->insert([
        'job_type_id' => $this->jobType->job_type_id,
        'document_type_id' => $expiringType->document_type_id,
        'is_required' => true,
    ]);

    $validUntil = now('UTC')
        ->addYear()
        ->format('Y-m-d');

    $initialResponse = $this
        ->actingAs($this->contractorUser)
        ->post(
            "/api/submissions/{$this->submissionId}/documents",
            [
                'document_type_id' => $expiringType->document_type_id,
                'file' => UploadedFile::fake()->create(
                    'sertifikat-v1.pdf',
                    100,
                    'application/pdf'
                ),
                'valid_until' => $validUntil,
            ]
        )
        ->assertCreated();

    $documentId = $initialResponse->json(
        'data.submission_document_id'
    );

    $this->actingAs($this->contractorUser)
        ->post(
            "/api/submission-documents/{$documentId}/versions",
            [
                'file' => UploadedFile::fake()->create(
                    'sertifikat-v2.pdf',
                    100,
                    'application/pdf'
                ),
                'valid_until' => $validUntil,
            ]
        )
        ->assertCreated()
        ->assertJsonPath('data.version.version_no', 2);
});

it('deletes only owned draft documents and preserves documents already submitted', function () {
    $documentId = DB::table('submission_documents')->insertGetId([
        'submission_id' => $this->submissionId,
        'document_type_id' => $this->documentType->document_type_id,
        'status' => 'PENDING', 'created_at' => now(), 'updated_at' => now(),
    ], 'submission_document_id');
    $other = User::factory()->create();
    $this->actingAs($other)->deleteJson("/api/submission-documents/{$documentId}")->assertForbidden();
    DB::table('submissions')->where('submission_id', $this->submissionId)->update(['status' => 'SUBMITTED']);
    $this->actingAs($this->contractorUser)->deleteJson("/api/submission-documents/{$documentId}")->assertConflict();
    DB::table('submissions')->where('submission_id', $this->submissionId)->update(['status' => 'DRAFT']);
    $this->deleteJson("/api/submission-documents/{$documentId}")->assertOk();
    $this->assertDatabaseMissing('submission_documents', ['submission_document_id' => $documentId]);
    $this->assertDatabaseHas('audit_logs', ['action' => 'DELETE_DRAFT_DOCUMENT', 'entity_id' => $documentId]);
});
