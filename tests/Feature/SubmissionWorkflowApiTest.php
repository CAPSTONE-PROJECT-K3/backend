<?php

use App\Jobs\ProcessPlagiarismCheck;
use App\Models\DocumentType;
use App\Models\DocumentVersion;
use App\Models\JobType;
use App\Models\Submission;
use App\Models\SubmissionDocument;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;

uses(RefreshDatabase::class);

beforeEach(function () {
    Queue::fake();

    $this->contractorId = DB::table('contractors')
        ->insertGetId([
            'company_name' => 'PT Workflow Test',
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

    $this->jobType = JobType::create([
        'name' => 'Workflow Job',
        'is_active' => true,
    ]);

    $this->documentType = DocumentType::create([
        'name' => 'HSE Plan Workflow',
        'requires_expiry' => false,
        'is_active' => true,
    ]);

    DB::table('document_requirements')->insert([
        'job_type_id' => $this->jobType->job_type_id,
        'document_type_id' => $this
            ->documentType
            ->document_type_id,
        'is_required' => true,
    ]);

    $this->submission = Submission::query()->create([
        'submission_no' => 'CSMS-2026-WF01',
        'contractor_id' => $this->contractorId,
        'job_type_id' => $this->jobType->job_type_id,
        'project_name' => 'Workflow Project',
        'status' => 'DRAFT',
        'current_stage' => 'Penyusunan dokumen',
    ]);

    $this->createDocument = function (
        string $status = 'PENDING',
        int $versionNumber = 1
    ): array {
        $document = SubmissionDocument::query()->create([
            'submission_id' => $this->submission
                ->submission_id,
            'document_type_id' => $this
                ->documentType
                ->document_type_id,
            'status' => $status,
        ]);

        $version = DocumentVersion::query()->create([
            'submission_document_id' => $document
                ->submission_document_id,
            'version_no' => $versionNumber,
            'file_name' => "hse-plan-v{$versionNumber}.pdf",
            'file_path' => "tests/hse-plan-v{$versionNumber}.pdf",
            'mime_type' => 'application/pdf',
            'file_size' => 1024,
            'uploaded_by' => $this
                ->contractorUser
                ->user_id,
            'uploaded_at' => now(),
        ]);

        return [$document, $version];
    };
});

it('submits a complete draft and queues plagiarism detection', function () {
    [, $version] = ($this->createDocument)();

    $this
        ->actingAs($this->contractorUser)
        ->putJson(
            "/api/submissions/{$this->submission->submission_id}/submit"
        )
        ->assertOk()
        ->assertJsonPath('success', true)
        ->assertJsonPath(
            'message',
            'Pengajuan berhasil dikirim'
        )
        ->assertJsonPath('data.status', 'SUBMITTED');

    $this->assertDatabaseHas('submissions', [
        'submission_id' => $this->submission->submission_id,
        'status' => 'SUBMITTED',
        'current_stage' => 'Menunggu verifikasi',
    ]);

    $this->assertDatabaseHas('submission_status_history', [
        'submission_id' => $this->submission->submission_id,
        'changed_by' => $this->contractorUser->user_id,
        'stage' => 'Menunggu verifikasi',
        'status' => 'SUBMITTED',
    ]);

    $this->assertDatabaseHas('audit_logs', [
        'user_id' => $this->contractorUser->user_id,
        'submission_id' => $this->submission->submission_id,
        'action' => 'SUBMIT_SUBMISSION',
    ]);

    $this->assertDatabaseHas('notifications', [
        'user_id' => $this->admin->user_id,
        'submission_id' => $this->submission->submission_id,
        'category' => 'SUBMISSION_STATUS',
        'channel' => 'IN_APP',
        'delivery_status' => 'SENT',
    ]);

    $this->assertDatabaseHas('notifications', [
        'user_id' => $this->admin->user_id,
        'submission_id' => $this->submission->submission_id,
        'category' => 'SUBMISSION_STATUS',
        'channel' => 'EMAIL',
        'delivery_status' => 'PENDING',
    ]);

    $checkId = DB::table('plagiarism_checks')
        ->where('version_id', $version->version_id)
        ->value('plagiarism_check_id');

    expect($checkId)->not->toBeNull();

    Queue::assertPushed(
        ProcessPlagiarismCheck::class,
        fn (ProcessPlagiarismCheck $job): bool => $job->plagiarismCheckId === (int) $checkId
    );
});

it('rejects submission when a required document is missing', function () {
    $this
        ->actingAs($this->contractorUser)
        ->putJson(
            "/api/submissions/{$this->submission->submission_id}/submit"
        )
        ->assertUnprocessable()
        ->assertJsonPath(
            'message',
            'Dokumen wajib belum lengkap'
        )
        ->assertJsonPath(
            'errors.missing_documents.0.document_type_id',
            $this->documentType->document_type_id
        );

    $this->assertDatabaseHas('submissions', [
        'submission_id' => $this->submission->submission_id,
        'status' => 'DRAFT',
    ]);

    $this->assertDatabaseCount('plagiarism_checks', 0);
    $this->assertDatabaseCount('notifications', 0);

    Queue::assertNothingPushed();
});

it('requires requested revisions before resubmission', function () {
    [$document, $firstVersion] = ($this->createDocument)(
        'REVISION_REQUIRED'
    );

    $this->submission->update([
        'status' => 'REVISION',
        'current_stage' => 'Perbaikan dokumen',
        'submitted_at' => now()->subDay(),
    ]);

    $url = "/api/submissions/{$this->submission->submission_id}/submit";

    $this
        ->actingAs($this->contractorUser)
        ->putJson($url)
        ->assertUnprocessable()
        ->assertJsonPath(
            'message',
            'Dokumen yang diminta revisi belum diunggah ulang'
        );

    $secondVersion = DocumentVersion::query()->create([
        'submission_document_id' => $document
            ->submission_document_id,
        'version_no' => 2,
        'file_name' => 'hse-plan-v2.pdf',
        'file_path' => 'tests/hse-plan-v2.pdf',
        'mime_type' => 'application/pdf',
        'file_size' => 2048,
        'uploaded_by' => $this->contractorUser->user_id,
        'uploaded_at' => now(),
    ]);

    $document->update(['status' => 'PENDING']);

    $this
        ->actingAs($this->contractorUser)
        ->putJson($url)
        ->assertOk()
        ->assertJsonPath(
            'data.status',
            'DOCUMENT_REVIEW'
        );

    $this->assertDatabaseMissing('plagiarism_checks', [
        'version_id' => $firstVersion->version_id,
    ]);

    $this->assertDatabaseHas('plagiarism_checks', [
        'version_id' => $secondVersion->version_id,
        'status' => 'PENDING',
    ]);
});

it('prevents another contractor and admin from submitting', function () {
    ($this->createDocument)();

    $otherContractorId = DB::table('contractors')
        ->insertGetId([
            'company_name' => 'PT Workflow Lain',
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ], 'contractor_id');

    $otherUser = User::factory()->create([
        'contractor_id' => $otherContractorId,
        'is_active' => true,
    ]);

    $url = "/api/submissions/{$this->submission->submission_id}/submit";

    $this->actingAs($otherUser)
        ->putJson($url)
        ->assertForbidden();

    $this->actingAs($this->admin)
        ->putJson($url)
        ->assertForbidden();

    $this->assertDatabaseHas('submissions', [
        'submission_id' => $this->submission->submission_id,
        'status' => 'DRAFT',
    ]);

    Queue::assertNothingPushed();
});

it('rejects a duplicate submission transition', function () {
    ($this->createDocument)();

    $url = "/api/submissions/{$this->submission->submission_id}/submit";

    $this->actingAs($this->contractorUser)
        ->putJson($url)
        ->assertOk();

    $this->actingAs($this->contractorUser)
        ->putJson($url)
        ->assertConflict()
        ->assertJsonPath(
            'message',
            'Pengajuan tidak dapat dikirim pada status saat ini'
        );

    $this->assertDatabaseCount(
        'submission_status_history',
        1
    );

    $this->assertDatabaseCount('plagiarism_checks', 1);

    Queue::assertPushed(
        ProcessPlagiarismCheck::class,
        1
    );
});

it('returns submission status history in chronological order', function () {
    DB::table('submission_status_history')->insert([
        [
            'submission_id' => $this->submission
                ->submission_id,
            'changed_by' => $this->contractorUser->user_id,
            'stage' => 'Penyusunan dokumen',
            'status' => 'DRAFT',
            'note' => null,
            'changed_at' => now()->subMinutes(2),
        ],
        [
            'submission_id' => $this->submission
                ->submission_id,
            'changed_by' => $this->contractorUser->user_id,
            'stage' => 'Menunggu verifikasi',
            'status' => 'SUBMITTED',
            'note' => null,
            'changed_at' => now()->subMinute(),
        ],
    ]);

    $this
        ->actingAs($this->contractorUser)
        ->getJson(
            "/api/submissions/{$this->submission->submission_id}/status-history"
        )
        ->assertOk()
        ->assertJsonCount(2, 'data')
        ->assertJsonPath('data.0.status', 'DRAFT')
        ->assertJsonPath(
            'data.0.changed_by.user_id',
            $this->contractorUser->user_id
        )
        ->assertJsonPath(
            'data.0.changed_by.name',
            $this->contractorUser->name
        )
        ->assertJsonPath('data.1.status', 'SUBMITTED');
});

it('restricts status history by ownership and assignment', function () {
    $otherContractorId = DB::table('contractors')
        ->insertGetId([
            'company_name' => 'PT History Lain',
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

    $url = "/api/submissions/{$this->submission->submission_id}/status-history";

    $this->actingAs($otherContractor)
        ->getJson($url)
        ->assertForbidden();

    $this->actingAs($auditor)
        ->getJson($url)
        ->assertForbidden();

    DB::table('auditor_assignments')->insert([
        'submission_id' => $this->submission
            ->submission_id,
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

    $this->actingAs($this->admin)
        ->getJson($url)
        ->assertOk();
});
