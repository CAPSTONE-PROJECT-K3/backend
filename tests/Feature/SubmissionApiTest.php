<?php

use App\Http\Controllers\Api\SubmissionController;
use App\Http\Requests\StoreSubmissionRequest;
use App\Models\DocumentType;
use App\Models\JobType;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;


uses(RefreshDatabase::class);

beforeEach(function () {
    $this->contractorId = DB::table('contractors')->insertGetId([
        'company_name' => 'PT Submission Test',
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
        'name' => 'Submission Test Job',
        'is_active' => true,
    ]);

    $this->inactiveJobType = JobType::create([
        'name' => 'Inactive Submission Job',
        'is_active' => false,
    ]);

    $this->payload = [
        'job_type_id' => $this->jobType->job_type_id,
        'project_name' => 'Fabrikasi Piping',
        'project_location' => 'Balikpapan',
    ];
});

it('requires authentication to create a submission', function () {
    $this->postJson('/api/submissions', $this->payload)
        ->assertUnauthorized();
});

it('allows only a contractor to create a submission', function () {
    $this->actingAs($this->admin)
        ->postJson('/api/submissions', $this->payload)
        ->assertForbidden();

    $this->actingAs($this->auditor)
        ->postJson('/api/submissions', $this->payload)
        ->assertForbidden();
});

it('creates a draft submission with history and audit', function () {
    $response = $this
        ->actingAs($this->contractorUser)
        ->postJson('/api/submissions', $this->payload);

    $response
        ->assertCreated()
        ->assertJsonPath('success', true)
        ->assertJsonPath(
            'message',
            'Pengajuan draft berhasil dibuat'
        )
        ->assertJsonPath(
            'data.contractor_id',
            $this->contractorId
        )
        ->assertJsonPath(
            'data.job_type_id',
            $this->jobType->job_type_id
        )
        ->assertJsonPath('data.status', 'DRAFT')
        ->assertJsonPath(
            'data.current_stage',
            'Penyusunan dokumen'
        )
        ->assertJsonPath('data.submitted_at', null);

    $submissionId = $response->json('data.submission_id');
    $submissionNumber = $response->json('data.submission_no');

    expect($submissionNumber)->toBe(
        sprintf('CSMS-%d-0001', now('UTC')->year)
    );

    $this->assertDatabaseHas('submissions', [
        'submission_id' => $submissionId,
        'submission_no' => $submissionNumber,
        'contractor_id' => $this->contractorId,
        'status' => 'DRAFT',
    ]);

    $this->assertDatabaseHas('submission_status_history', [
        'submission_id' => $submissionId,
        'changed_by' => $this->contractorUser->user_id,
        'stage' => 'Penyusunan dokumen',
        'status' => 'DRAFT',
    ]);

    $this->assertDatabaseHas('audit_logs', [
        'user_id' => $this->contractorUser->user_id,
        'submission_id' => $submissionId,
        'action' => 'CREATE_SUBMISSION',
        'entity_type' => 'submission',
        'entity_id' => $submissionId,
    ]);
});

it('increments the yearly submission number', function () {
    $first = $this
        ->actingAs($this->contractorUser)
        ->postJson('/api/submissions', $this->payload)
        ->assertCreated();

    $second = $this
        ->actingAs($this->contractorUser)
        ->postJson('/api/submissions', [
            ...$this->payload,
            'project_name' => 'Proyek Kedua',
        ])
        ->assertCreated();

    expect($first->json('data.submission_no'))
        ->toBe(sprintf('CSMS-%d-0001', now('UTC')->year))
        ->and($second->json('data.submission_no'))
        ->toBe(sprintf('CSMS-%d-0002', now('UTC')->year));
});

it('rejects inactive contractors', function () {
    DB::table('contractors')
        ->where('contractor_id', $this->contractorId)
        ->update(['is_active' => false]);

    $this->actingAs($this->contractorUser)
        ->postJson('/api/submissions', $this->payload)
        ->assertConflict()
        ->assertJsonPath('message', 'Kontraktor tidak aktif');

    $this->assertDatabaseCount('submissions', 0);
});

it('validates active job type and required project name', function () {
    $this->actingAs($this->contractorUser)
        ->postJson('/api/submissions', [
            'job_type_id' => $this->inactiveJobType->job_type_id,
            'project_name' => '',
        ])
        ->assertUnprocessable()
        ->assertJsonPath('success', false);
});

it('scopes the submission list by user role', function () {
    $ownSubmissionId = DB::table('submissions')->insertGetId([
        'submission_no' => 'CSMS-2026-7001',
        'contractor_id' => $this->contractorId,
        'job_type_id' => $this->jobType->job_type_id,
        'project_name' => 'Proyek Milik Sendiri',
        'status' => 'DRAFT',
        'current_stage' => 'Penyusunan dokumen',
        'created_at' => now(),
        'updated_at' => now(),
    ], 'submission_id');

    $otherContractorId = DB::table('contractors')->insertGetId([
        'company_name' => 'PT Contractor Lain',
        'is_active' => true,
        'created_at' => now(),
        'updated_at' => now(),
    ], 'contractor_id');

    $assignedSubmissionId = DB::table('submissions')->insertGetId([
        'submission_no' => 'CSMS-2026-7002',
        'contractor_id' => $otherContractorId,
        'job_type_id' => $this->jobType->job_type_id,
        'project_name' => 'Proyek Tugas Auditor',
        'status' => 'DOCUMENT_REVIEW',
        'current_stage' => 'Verifikasi dokumen',
        'submitted_at' => now(),
        'created_at' => now(),
        'updated_at' => now(),
    ], 'submission_id');

    DB::table('auditor_assignments')->insert([
        'submission_id' => $assignedSubmissionId,
        'auditor_id' => $this->auditor->user_id,
        'assigned_at' => now(),
        'priority' => 'MEDIUM',
        'status' => 'IN_PROGRESS',
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    $this->actingAs($this->contractorUser)
        ->getJson('/api/submissions')
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath(
            'data.0.submission_id',
            $ownSubmissionId
        )
        ->assertJsonPath('meta.total', 1);

    $this->actingAs($this->auditor)
        ->getJson('/api/submissions')
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath(
            'data.0.submission_id',
            $assignedSubmissionId
        );

    $this->actingAs($this->admin)
        ->getJson('/api/submissions')
        ->assertOk()
        ->assertJsonCount(2, 'data')
        ->assertJsonPath('meta.total', 2);
});

it('shows submission details with document summary and assignment', function () {
    $submissionId = DB::table('submissions')->insertGetId([
        'submission_no' => 'CSMS-2026-7101',
        'contractor_id' => $this->contractorId,
        'job_type_id' => $this->jobType->job_type_id,
        'project_name' => 'Detail Submission Test',
        'project_location' => 'Balikpapan',
        'status' => 'DOCUMENT_REVIEW',
        'current_stage' => 'Verifikasi dokumen',
        'submitted_at' => now(),
        'created_at' => now(),
        'updated_at' => now(),
    ], 'submission_id');

    $documentTypeId = DB::table('document_types')->insertGetId([
        'name' => 'HSE Plan Detail Test',
        'requires_expiry' => false,
        'is_active' => true,
    ], 'document_type_id');

    DB::table('document_requirements')->insert([
        'job_type_id' => $this->jobType->job_type_id,
        'document_type_id' => $documentTypeId,
        'is_required' => true,
    ]);

    DB::table('submission_documents')->insert([
        'submission_id' => $submissionId,
        'document_type_id' => $documentTypeId,
        'status' => 'VALID',
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    DB::table('auditor_assignments')->insert([
        'submission_id' => $submissionId,
        'auditor_id' => $this->auditor->user_id,
        'assigned_at' => now(),
        'priority' => 'MEDIUM',
        'status' => 'IN_PROGRESS',
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    $this->actingAs($this->auditor)
        ->getJson("/api/submissions/{$submissionId}")
        ->assertOk()
        ->assertJsonPath('success', true)
        ->assertJsonPath(
            'data.submission_id',
            $submissionId
        )
        ->assertJsonPath(
            'data.document_summary.total_required',
            1
        )
        ->assertJsonPath(
            'data.document_summary.uploaded',
            1
        )
        ->assertJsonPath(
            'data.document_summary.valid',
            1
        )
        ->assertJsonPath(
            'data.assignment.auditor_id',
            $this->auditor->user_id
        );
});

it('updates an owned draft submission and records audit', function () {
    $submissionId = DB::table('submissions')->insertGetId([
        'submission_no' => 'CSMS-2026-7201',
        'contractor_id' => $this->contractorId,
        'job_type_id' => $this->jobType->job_type_id,
        'project_name' => 'Nama Proyek Lama',
        'project_location' => 'Balikpapan',
        'status' => 'DRAFT',
        'current_stage' => 'Penyusunan dokumen',
        'created_at' => now(),
        'updated_at' => now(),
    ], 'submission_id');

    $newJobType = JobType::create([
        'name' => 'Updated Submission Job',
        'is_active' => true,
    ]);

    $this->actingAs($this->contractorUser)
        ->putJson("/api/submissions/{$submissionId}", [
            'project_name' => 'Nama Proyek Baru',
            'project_location' => 'Samarinda',
            'job_type_id' => $newJobType->job_type_id,
        ])
        ->assertOk()
        ->assertJsonPath(
            'message',
            'Pengajuan berhasil diperbarui'
        )
        ->assertJsonPath(
            'data.project_name',
            'Nama Proyek Baru'
        );

    $this->assertDatabaseHas('submissions', [
        'submission_id' => $submissionId,
        'contractor_id' => $this->contractorId,
        'project_name' => 'Nama Proyek Baru',
        'project_location' => 'Samarinda',
        'job_type_id' => $newJobType->job_type_id,
    ]);

    $this->assertDatabaseHas('audit_logs', [
        'user_id' => $this->contractorUser->user_id,
        'submission_id' => $submissionId,
        'action' => 'UPDATE_SUBMISSION',
        'entity_type' => 'submission',
    ]);
});

it('blocks cross-contractor detail and update access', function () {
    $submissionId = DB::table('submissions')->insertGetId([
        'submission_no' => 'CSMS-2026-7301',
        'contractor_id' => $this->contractorId,
        'job_type_id' => $this->jobType->job_type_id,
        'project_name' => 'Private Contractor Project',
        'status' => 'DRAFT',
        'current_stage' => 'Penyusunan dokumen',
        'created_at' => now(),
        'updated_at' => now(),
    ], 'submission_id');

    $otherContractorId = DB::table('contractors')->insertGetId([
        'company_name' => 'PT Unauthorized Contractor',
        'is_active' => true,
        'created_at' => now(),
        'updated_at' => now(),
    ], 'contractor_id');

    $otherContractorUser = User::factory()->create([
        'contractor_id' => $otherContractorId,
        'is_active' => true,
    ]);

    $this->actingAs($otherContractorUser)
        ->getJson("/api/submissions/{$submissionId}")
        ->assertForbidden();

    $this->actingAs($otherContractorUser)
        ->putJson("/api/submissions/{$submissionId}", [
            'project_name' => 'Percobaan Mengubah',
        ])
        ->assertForbidden();

    $this->assertDatabaseHas('submissions', [
        'submission_id' => $submissionId,
        'project_name' => 'Private Contractor Project',
    ]);

    $this->assertDatabaseMissing('audit_logs', [
        'user_id' => $otherContractorUser->user_id,
        'submission_id' => $submissionId,
        'action' => 'UPDATE_SUBMISSION',
    ]);
});

it('denies auditors whose assignment was cancelled', function () {
    $submissionId = DB::table('submissions')->insertGetId([
        'submission_no' => 'CSMS-2026-7401',
        'contractor_id' => $this->contractorId,
        'job_type_id' => $this->jobType->job_type_id,
        'project_name' => 'Cancelled Assignment Project',
        'status' => 'DOCUMENT_REVIEW',
        'current_stage' => 'Verifikasi dokumen',
        'submitted_at' => now(),
        'created_at' => now(),
        'updated_at' => now(),
    ], 'submission_id');

    DB::table('auditor_assignments')->insert([
        'submission_id' => $submissionId,
        'auditor_id' => $this->auditor->user_id,
        'assigned_at' => now(),
        'priority' => 'MEDIUM',
        'status' => 'CANCELLED',
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    $this->actingAs($this->auditor)
        ->getJson('/api/submissions')
        ->assertOk()
        ->assertJsonCount(0, 'data');

    $this->actingAs($this->auditor)
        ->getJson("/api/submissions/{$submissionId}")
        ->assertForbidden();
});

it('rejects updates outside draft or revision status', function () {
    $submissionId = DB::table('submissions')->insertGetId([
        'submission_no' => 'CSMS-2026-7501',
        'contractor_id' => $this->contractorId,
        'job_type_id' => $this->jobType->job_type_id,
        'project_name' => 'Submitted Project',
        'status' => 'SUBMITTED',
        'current_stage' => 'Menunggu verifikasi',
        'submitted_at' => now(),
        'created_at' => now(),
        'updated_at' => now(),
    ], 'submission_id');

    $this->actingAs($this->contractorUser)
        ->putJson("/api/submissions/{$submissionId}", [
            'project_name' => 'Tidak Boleh Berubah',
        ])
        ->assertConflict()
        ->assertJsonPath(
            'message',
            'Pengajuan tidak dapat diperbarui pada status saat ini'
        );

    $this->assertDatabaseHas('submissions', [
        'submission_id' => $submissionId,
        'project_name' => 'Submitted Project',
    ]);

    $this->assertDatabaseMissing('audit_logs', [
        'submission_id' => $submissionId,
        'action' => 'UPDATE_SUBMISSION',
    ]);
});

it('rejects changing job type after a document was uploaded', function () {
    $submissionId = DB::table('submissions')->insertGetId([
        'submission_no' => 'CSMS-2026-7601',
        'contractor_id' => $this->contractorId,
        'job_type_id' => $this->jobType->job_type_id,
        'project_name' => 'Project With Document',
        'status' => 'DRAFT',
        'current_stage' => 'Penyusunan dokumen',
        'created_at' => now(),
        'updated_at' => now(),
    ], 'submission_id');

    $documentTypeId = DB::table('document_types')->insertGetId([
        'name' => 'Document Type Change Test',
        'requires_expiry' => false,
        'is_active' => true,
    ], 'document_type_id');

    DB::table('submission_documents')->insert([
        'submission_id' => $submissionId,
        'document_type_id' => $documentTypeId,
        'status' => 'PENDING',
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    $newJobType = JobType::create([
        'name' => 'Forbidden New Job Type',
        'is_active' => true,
    ]);

    $this->actingAs($this->contractorUser)
        ->putJson("/api/submissions/{$submissionId}", [
            'job_type_id' => $newJobType->job_type_id,
        ])
        ->assertConflict()
        ->assertJsonPath(
            'message',
            'Jenis pekerjaan tidak dapat diubah setelah dokumen diunggah'
        );

    $this->assertDatabaseHas('submissions', [
        'submission_id' => $submissionId,
        'job_type_id' => $this->jobType->job_type_id,
    ]);

    $this->assertDatabaseMissing('audit_logs', [
        'submission_id' => $submissionId,
        'action' => 'UPDATE_SUBMISSION',
    ]);
});

it('accepts date to without date from when listing submissions', function () {
    $this->actingAs($this->admin)
        ->getJson('/api/submissions?date_to=2099-12-31')
        ->assertOk()
        ->assertJsonPath('success', true);
});
