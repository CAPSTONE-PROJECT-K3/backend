<?php

use App\Jobs\ProcessPlagiarismCheck;
use App\Models\DocumentType;
use App\Models\DocumentVersion;
use App\Models\JobType;
use App\Models\PlagiarismCheck;
use App\Models\Submission;
use App\Models\SubmissionDocument;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

beforeEach(function () {
    Queue::fake();
    Storage::fake('local');

    config()->set('csms.plagiarism.risk_threshold', 70);

    $this->contractorId = DB::table('contractors')
        ->insertGetId([
            'company_name' => 'PT Plagiarism Test',
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ], 'contractor_id');

    $this->contractorUser = User::factory()->create([
        'contractor_id' => $this->contractorId,
        'is_active' => true,
    ]);

    $this->admin = User::factory()->admin()->create([
        'is_active' => true,
    ]);

    $this->auditor = User::factory()->auditor()->create([
        'is_active' => true,
    ]);

    $this->jobType = JobType::create([
        'name' => 'Plagiarism Job',
        'is_active' => true,
    ]);

    $this->documentType = DocumentType::create([
        'name' => 'HSE Plan Plagiarism',
        'requires_expiry' => false,
        'is_active' => true,
    ]);

    $this->submission = Submission::query()->create([
        'submission_no' => 'CSMS-2026-PL01',
        'contractor_id' => $this->contractorId,
        'job_type_id' => $this->jobType->job_type_id,
        'project_name' => 'Plagiarism Project',
        'status' => 'DOCUMENT_REVIEW',
        'current_stage' => 'Verifikasi dokumen',
        'submitted_at' => now(),
    ]);

    $this->document = SubmissionDocument::query()->create([
        'submission_id' => $this->submission
            ->submission_id,
        'document_type_id' => $this
            ->documentType
            ->document_type_id,
        'status' => 'PENDING',
    ]);

    $path = 'tests/plagiarism.pdf';

    Storage::disk('local')->put(
        $path,
        "%PDF-1.4\nPlagiarism API test"
    );

    $this->version = DocumentVersion::query()->create([
        'submission_document_id' => $this
            ->document
            ->submission_document_id,
        'version_no' => 1,
        'file_name' => 'plagiarism.pdf',
        'file_path' => $path,
        'mime_type' => 'application/pdf',
        'file_size' => Storage::disk('local')->size($path),
        'uploaded_by' => $this->contractorUser->user_id,
        'uploaded_at' => now(),
    ]);
});

it('allows an admin to schedule plagiarism detection', function () {
    $response = $this
        ->actingAs($this->admin)
        ->postJson('/api/plagiarism-checks', [
            'version_id' => $this->version->version_id,
        ]);

    $response
        ->assertAccepted()
        ->assertJsonPath('success', true)
        ->assertJsonPath(
            'message',
            'Pengecekan plagiarisme dijadwalkan'
        )
        ->assertJsonPath(
            'data.version_id',
            $this->version->version_id
        )
        ->assertJsonPath('data.status', 'PENDING');

    $checkId = $response->json(
        'data.plagiarism_check_id'
    );

    $this->assertDatabaseHas('plagiarism_checks', [
        'plagiarism_check_id' => $checkId,
        'version_id' => $this->version->version_id,
        'status' => 'PENDING',
    ]);

    $this->assertDatabaseHas('audit_logs', [
        'user_id' => $this->admin->user_id,
        'submission_id' => $this->submission->submission_id,
        'action' => 'RUN_PLAGIARISM_CHECK',
        'entity_type' => 'plagiarism_check',
        'entity_id' => $checkId,
    ]);

    Queue::assertPushed(
        ProcessPlagiarismCheck::class,
        fn (ProcessPlagiarismCheck $job): bool => $job->plagiarismCheckId === $checkId
    );
});

it('requires an auditor assignment and rejects contractors', function () {
    $payload = [
        'version_id' => $this->version->version_id,
    ];

    $this->actingAs($this->contractorUser)
        ->postJson('/api/plagiarism-checks', $payload)
        ->assertForbidden();

    $this->actingAs($this->auditor)
        ->postJson('/api/plagiarism-checks', $payload)
        ->assertForbidden();

    DB::table('auditor_assignments')->insert([
        'submission_id' => $this->submission->submission_id,
        'auditor_id' => $this->auditor->user_id,
        'assigned_at' => now(),
        'priority' => 'MEDIUM',
        'status' => 'IN_PROGRESS',
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    $this->actingAs($this->auditor)
        ->postJson('/api/plagiarism-checks', $payload)
        ->assertAccepted();

    Queue::assertPushed(
        ProcessPlagiarismCheck::class,
        1
    );
});

it('rejects a duplicate check for the same version', function () {
    PlagiarismCheck::query()->create([
        'version_id' => $this->version->version_id,
        'status' => 'COMPLETED',
        'similarity_score' => 15,
        'result_summary' => 'Sudah diperiksa',
        'model_name' => 'existing-model',
        'model_version' => 'v1',
        'checked_at' => now(),
        'created_at' => now(),
    ]);

    $this
        ->actingAs($this->admin)
        ->postJson('/api/plagiarism-checks', [
            'version_id' => $this->version->version_id,
        ])
        ->assertConflict()
        ->assertJsonPath(
            'message',
            'Versi dokumen sudah memiliki hasil pengecekan'
        );

    $this->assertDatabaseCount('plagiarism_checks', 1);

    Queue::assertNothingPushed();
});

it('rejects a non pdf document version', function () {
    $this->version->update([
        'file_name' => 'plagiarism.txt',
        'mime_type' => 'text/plain',
    ]);

    $this
        ->actingAs($this->admin)
        ->postJson('/api/plagiarism-checks', [
            'version_id' => $this->version->version_id,
        ])
        ->assertUnprocessable()
        ->assertJsonPath(
            'message',
            'Versi dokumen harus berupa PDF'
        );

    $this->assertDatabaseCount('plagiarism_checks', 0);

    Queue::assertNothingPushed();
});

it('rejects a document whose private file is missing', function () {
    Storage::disk('local')->delete(
        $this->version->file_path
    );

    $this
        ->actingAs($this->admin)
        ->postJson('/api/plagiarism-checks', [
            'version_id' => $this->version->version_id,
        ])
        ->assertUnprocessable()
        ->assertJsonPath(
            'message',
            'Berkas versi dokumen tidak tersedia'
        );

    $this->assertDatabaseCount('plagiarism_checks', 0);

    Queue::assertNothingPushed();
});

it('shows completed plagiarism details to the assigned auditor', function () {
    $otherContractorId = DB::table('contractors')
        ->insertGetId([
            'company_name' => 'PT Dokumen Pembanding',
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ], 'contractor_id');

    $otherUser = User::factory()->create([
        'contractor_id' => $otherContractorId,
        'is_active' => true,
    ]);

    $matchedSubmission = Submission::query()->create([
        'submission_no' => 'CSMS-2026-MATCH',
        'contractor_id' => $otherContractorId,
        'job_type_id' => $this->jobType->job_type_id,
        'project_name' => 'Matched Project',
        'status' => 'DOCUMENT_REVIEW',
        'current_stage' => 'Verifikasi dokumen',
        'submitted_at' => now(),
    ]);

    $matchedDocument = SubmissionDocument::query()->create([
        'submission_id' => $matchedSubmission->submission_id,
        'document_type_id' => $this
            ->documentType
            ->document_type_id,
        'status' => 'PENDING',
    ]);

    $matchedVersion = DocumentVersion::query()->create([
        'submission_document_id' => $matchedDocument
            ->submission_document_id,
        'version_no' => 1,
        'file_name' => 'matched.pdf',
        'file_path' => 'tests/matched.pdf',
        'mime_type' => 'application/pdf',
        'file_size' => 100,
        'uploaded_by' => $otherUser->user_id,
        'uploaded_at' => now(),
    ]);

    $check = PlagiarismCheck::query()->create([
        'version_id' => $this->version->version_id,
        'matched_version_id' => $matchedVersion->version_id,
        'similarity_score' => 87.4,
        'status' => 'COMPLETED',
        'result_summary' => 'Kemiripan tinggi',
        'model_name' => 'sentence-transformer',
        'model_version' => 'v1',
        'checked_at' => now(),
        'created_at' => now(),
    ]);

    DB::table('auditor_assignments')->insert([
        'submission_id' => $this->submission->submission_id,
        'auditor_id' => $this->auditor->user_id,
        'assigned_at' => now(),
        'priority' => 'MEDIUM',
        'status' => 'IN_PROGRESS',
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    $this
        ->actingAs($this->auditor)
        ->getJson(
            "/api/plagiarism-checks/{$check->plagiarism_check_id}"
        )
        ->assertOk()
        ->assertJsonPath('data.status', 'COMPLETED')
        ->assertJsonPath(
            'data.similarity_score',
            87.4
        )
        ->assertJsonPath(
            'data.is_risk_flagged',
            true
        )
        ->assertJsonPath(
            'data.matched.version_id',
            $matchedVersion->version_id
        )
        ->assertJsonPath(
            'data.matched.document_type',
            $this->documentType->name
        )
        ->assertJsonPath(
            'data.matched.contractor_name',
            'PT Dokumen Pembanding'
        )
        ->assertJsonPath(
            'data.matched.submission_no',
            'CSMS-2026-MATCH'
        )
        ->assertJsonPath(
            'data.model_name',
            'sentence-transformer'
        );
});

it('allows only the assigned auditor to view check details', function () {
    $check = PlagiarismCheck::query()->create([
        'version_id' => $this->version->version_id,
        'status' => 'PENDING',
        'created_at' => now(),
    ]);

    $url = "/api/plagiarism-checks/{$check->plagiarism_check_id}";

    $this->actingAs($this->contractorUser)
        ->getJson($url)
        ->assertForbidden();

    $this->actingAs($this->admin)
        ->getJson($url)
        ->assertForbidden();

    $this->actingAs($this->auditor)
        ->getJson($url)
        ->assertForbidden();

    DB::table('auditor_assignments')->insert([
        'submission_id' => $this->submission->submission_id,
        'auditor_id' => $this->auditor->user_id,
        'assigned_at' => now(),
        'priority' => 'MEDIUM',
        'status' => 'IN_PROGRESS',
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    $this->actingAs($this->auditor)
        ->getJson($url)
        ->assertOk()
        ->assertJsonPath('data.is_risk_flagged', null)
        ->assertJsonPath('data.matched', null);
});

it('summarizes checks only for the latest document versions', function () {
    PlagiarismCheck::query()->create([
        'version_id' => $this->version->version_id,
        'similarity_score' => 15,
        'status' => 'COMPLETED',
        'result_summary' => 'Versi lama',
        'model_name' => 'model',
        'model_version' => 'v1',
        'checked_at' => now(),
        'created_at' => now(),
    ]);

    $latestVersion = DocumentVersion::query()->create([
        'submission_document_id' => $this
            ->document
            ->submission_document_id,
        'version_no' => 2,
        'file_name' => 'plagiarism-v2.pdf',
        'file_path' => 'tests/plagiarism-v2.pdf',
        'mime_type' => 'application/pdf',
        'file_size' => 200,
        'uploaded_by' => $this->contractorUser->user_id,
        'uploaded_at' => now(),
    ]);

    $latestCheck = PlagiarismCheck::query()->create([
        'version_id' => $latestVersion->version_id,
        'similarity_score' => 80,
        'status' => 'COMPLETED',
        'result_summary' => 'Versi terbaru berisiko',
        'model_name' => 'model',
        'model_version' => 'v2',
        'checked_at' => now(),
        'created_at' => now(),
    ]);

    $this
        ->actingAs($this->admin)
        ->getJson(
            "/api/submissions/{$this->submission->submission_id}/plagiarism-checks"
        )
        ->assertOk()
        ->assertJsonPath(
            'data.submission_id',
            $this->submission->submission_id
        )
        ->assertJsonPath('data.flagged_count', 1)
        ->assertJsonCount(1, 'data.items')
        ->assertJsonPath(
            'data.items.0.version_no',
            2
        )
        ->assertJsonPath(
            'data.items.0.plagiarism_check_id',
            $latestCheck->plagiarism_check_id
        )
        ->assertJsonPath(
            'data.items.0.is_risk_flagged',
            true
        );
});

it('restricts plagiarism summary by role and assignment', function () {
    PlagiarismCheck::query()->create([
        'version_id' => $this->version->version_id,
        'status' => 'PENDING',
        'created_at' => now(),
    ]);

    $url = "/api/submissions/{$this->submission->submission_id}/plagiarism-checks";

    $this->actingAs($this->contractorUser)
        ->getJson($url)
        ->assertForbidden();

    $this->actingAs($this->auditor)
        ->getJson($url)
        ->assertForbidden();

    DB::table('auditor_assignments')->insert([
        'submission_id' => $this->submission->submission_id,
        'auditor_id' => $this->auditor->user_id,
        'assigned_at' => now(),
        'priority' => 'MEDIUM',
        'status' => 'IN_PROGRESS',
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    $this->actingAs($this->auditor)
        ->getJson($url)
        ->assertOk();

    $this->actingAs($this->admin)
        ->getJson($url)
        ->assertOk();
});
