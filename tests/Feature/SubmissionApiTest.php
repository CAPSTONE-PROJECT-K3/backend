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
use App\Models\JobType;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

beforeEach(function () {
    Storage::fake('local');
    $company = DB::table('contractors')->insertGetId(['company_name' => 'Contractor'], 'contractor_id');
    $this->owner = User::factory()->create(['contractor_id' => $company]);
    $this->documentType = DocumentType::factory()->create();
    $this->payload = ['job_type_id' => JobType::create(['name' => 'Construction', 'is_active' => true])->job_type_id, 'project_name' => 'Project', 'project_location' => 'Site'];
    DB::table('document_requirements')->insert(['job_type_id' => $this->payload['job_type_id'], 'document_type_id' => $this->documentType->document_type_id, 'is_required' => true]);
});

it('creates uploads submits and tracks a private submission', function () {
    $id = $this->actingAs($this->owner)->postJson('/api/submissions', $this->payload)->assertCreated()->json('data.submission_id');
    $this->postJson("/api/submissions/$id/submit")->assertUnprocessable();
    $document = $this->postJson("/api/submissions/$id/documents", ['document_type_id' => $this->documentType->document_type_id, 'file' => UploadedFile::fake()->create('safety.pdf', 10, 'application/pdf')])->assertCreated()->json('data.document_id');
    $path = DB::table('submission_documents')->value('path');
    Storage::disk('local')->assertExists($path);
    $this->get("/api/submissions/$id/documents/$document/download")->assertDownload('safety.pdf');
    $this->postJson("/api/submissions/$id/submit")->assertOk()->assertJsonPath('data.status', 'SUBMITTED');
    $this->postJson("/api/submissions/$id/submit")->assertConflict();
    $this->getJson("/api/submissions/$id/status")->assertOk()->assertJsonPath('data.current_stage', 'VERIFICATION')->assertJsonCount(2, 'data.history');
    $this->actingAs(User::factory()->create())->getJson("/api/submissions/$id")->assertNotFound();
    $this->getJson("/api/submissions/$id/documents/$document/download")->assertNotFound();
    $this->getJson('/api/submissions')->assertJsonCount(0, 'data');
});

it('rejects anonymous access invalid files and unauthorized decisions', function () {
    $this->getJson('/api/submissions')->assertUnauthorized();
    $id = $this->actingAs($this->owner)->postJson('/api/submissions', $this->payload)->assertCreated()->json('data.submission_id');
    $this->postJson("/api/submissions/$id/documents", ['document_type_id' => $this->documentType->document_type_id, 'file' => UploadedFile::fake()->create('script.php', 10)])->assertUnprocessable();
    $this->putJson("/api/submissions/$id/status", ['status' => 'APPROVED'])->assertForbidden();
    $this->actingAs(User::factory()->admin()->create())->putJson("/api/submissions/$id/status", ['status' => 'APPROVED'])->assertConflict();
    $this->assertDatabaseCount('submission_documents', 0);
});

it('returns the checklist and requires mandatory documents but not optional ones', function () {
    $optional = DocumentType::factory()->create();
    DB::table('document_requirements')->insert(['job_type_id' => $this->payload['job_type_id'], 'document_type_id' => $optional->document_type_id, 'is_required' => false]);
    $id = $this->actingAs($this->owner)->postJson('/api/submissions', $this->payload)->assertCreated()->json('data.submission_id');
    $this->getJson("/api/submissions/$id/document-checklist")->assertOk()
        ->assertJsonPath('data.items.0.is_required', true)
        ->assertJsonPath('data.items.0.submission_document', null)
        ->assertJsonPath('data.items.1.is_required', false);
    $this->postJson("/api/submissions/$id/documents", ['document_type_id' => $optional->document_type_id, 'file' => UploadedFile::fake()->create('optional.pdf', 10, 'application/pdf')])->assertCreated();
    $this->postJson("/api/submissions/$id/submit")->assertUnprocessable();
    $document = $this->postJson("/api/submissions/$id/documents", ['document_type_id' => $this->documentType->document_type_id, 'file' => UploadedFile::fake()->create('required.pdf', 10, 'application/pdf')])->assertCreated()->json('data.document_id');
    $this->getJson("/api/submissions/$id/document-checklist")->assertOk()
        ->assertJsonPath('data.items.0.submission_document.document_id', $document)
        ->assertJsonPath('data.items.0.submission_document.latest_version.version_no', 1);
    $this->postJson("/api/submissions/$id/submit")->assertOk();
    $this->getJson("/api/submissions/$id/status")->assertOk()
        ->assertJsonPath('data.history.0.changed_by', $this->owner->user_id)
        ->assertJsonPath('data.history.0.changed_by_name', $this->owner->name);
});

it('keeps private versions and prevents unauthorized or locked uploads', function () {
    $id = $this->actingAs($this->owner)->postJson('/api/submissions', $this->payload)->json('data.submission_id');
    $document = $this->postJson("/api/submissions/$id/documents", ['document_type_id' => $this->documentType->document_type_id, 'file' => UploadedFile::fake()->create('first.pdf', 10, 'application/pdf')])->assertCreated()->json('data.document_id');
    $this->postJson("/api/submission-documents/$document/versions", ['file' => UploadedFile::fake()->create('second.pdf', 10, 'application/pdf')])->assertCreated()
        ->assertJsonPath('data.document_id', $document)->assertJsonPath('data.latest_version.version_no', 2);
    $this->assertDatabaseCount('submission_documents', 1);
    $versions = $this->getJson("/api/submission-documents/$document/versions")->assertOk()->assertJsonCount(2, 'data')->json('data');
    expect($versions[0])->not->toHaveKey('path')->not->toHaveKey('disk');
    $this->get("/api/submissions/$id/documents/$document/download")->assertDownload('second.pdf');
    $this->get("/api/submissions/$id/documents/$document/download?version=1")->assertDownload('first.pdf');
    $this->getJson("/api/submissions/$id/documents/$document/download?version=99")->assertNotFound();
    foreach (DB::table('submission_document_versions')->pluck('path') as $path) {
        Storage::disk('local')->assertExists($path);
    }
    $this->actingAs(User::factory()->create());
    $this->getJson("/api/submissions/$id/document-checklist")->assertNotFound();
    $this->getJson("/api/submission-documents/$document/versions")->assertNotFound();
    $this->getJson("/api/submissions/$id/documents/$document/download?version=1")->assertNotFound();
    $this->postJson("/api/submission-documents/$document/versions", ['file' => UploadedFile::fake()->create('other.pdf', 10, 'application/pdf')])->assertNotFound();
    $this->actingAs(User::factory()->admin()->create())->postJson("/api/submission-documents/$document/versions", ['file' => UploadedFile::fake()->create('admin.pdf', 10, 'application/pdf')])->assertForbidden();
    $this->actingAs($this->owner)->postJson("/api/submissions/$id/submit")->assertOk();
    $this->postJson("/api/submission-documents/$document/versions", ['file' => UploadedFile::fake()->create('locked.pdf', 10, 'application/pdf')])->assertConflict();
    DB::table('submissions')->where('submission_id', $id)->update(['status' => 'REVISION']);
    $this->postJson("/api/submission-documents/$document/versions", ['file' => UploadedFile::fake()->create('revision.pdf', 10, 'application/pdf')])->assertCreated()->assertJsonPath('data.latest_version.version_no', 3);
});

it('rejects invalid types duplicate documents and invalid version files without storing them', function () {
    $id = $this->actingAs($this->owner)->postJson('/api/submissions', $this->payload)->json('data.submission_id');
    $other = DocumentType::factory()->create();
    foreach ([null, 999999, $other->document_type_id] as $typeId) {
        $this->postJson("/api/submissions/$id/documents", ['document_type_id' => $typeId, 'file' => UploadedFile::fake()->create('bad.pdf', 10, 'application/pdf')])->assertUnprocessable();
    }
    $this->documentType->update(['is_active' => false]);
    $this->postJson("/api/submissions/$id/documents", ['document_type_id' => $this->documentType->document_type_id, 'file' => UploadedFile::fake()->create('inactive.pdf', 10, 'application/pdf')])->assertUnprocessable();
    $this->documentType->update(['is_active' => true]);
    expect(Storage::disk('local')->allFiles())->toBeEmpty();
    $document = $this->postJson("/api/submissions/$id/documents", ['document_type_id' => $this->documentType->document_type_id, 'file' => UploadedFile::fake()->create('first.pdf', 10, 'application/pdf')])->assertCreated()->json('data.document_id');
    $this->postJson("/api/submissions/$id/documents", ['document_type_id' => $this->documentType->document_type_id, 'file' => UploadedFile::fake()->create('duplicate.pdf', 10, 'application/pdf')])->assertConflict();
    foreach ([UploadedFile::fake()->create('bad.php', 10), UploadedFile::fake()->create('large.pdf', 10241, 'application/pdf')] as $file) {
        $this->postJson("/api/submission-documents/$document/versions", ['file' => $file])->assertUnprocessable();
    }
    $this->assertDatabaseCount('submission_document_versions', 1);
    expect(Storage::disk('local')->allFiles())->toHaveCount(1);
});

it('allows submission without optional documents', function () {
    DB::table('document_requirements')->insert(['job_type_id' => $this->payload['job_type_id'], 'document_type_id' => DocumentType::factory()->create()->document_type_id, 'is_required' => false]);
    $id = $this->actingAs($this->owner)->postJson('/api/submissions', $this->payload)->json('data.submission_id');
    $this->postJson("/api/submissions/$id/documents", ['document_type_id' => $this->documentType->document_type_id, 'file' => UploadedFile::fake()->create('required.pdf', 10, 'application/pdf')])->assertCreated();
    $this->postJson("/api/submissions/$id/submit")->assertOk();
});

it('preserves legacy files and only maps unambiguous document type names during migration', function () {
    $id = $this->actingAs($this->owner)->postJson('/api/submissions', $this->payload)->json('data.submission_id');
    Schema::drop('submission_document_versions');
    Schema::table('submission_documents', function (Blueprint $table) {
        $table->dropForeign(['document_type_id']);
        $table->dropColumn('document_type_id');
    });
    DocumentType::factory()->count(2)->create(['name' => 'Ambiguous']);
    $ids = [];
    foreach ([$this->documentType->name, 'Unknown legacy type', 'Ambiguous'] as $index => $name) {
        $path = "submissions/$id/legacy-$index.pdf";
        Storage::disk('local')->put($path, 'legacy file');
        $ids[] = DB::table('submission_documents')->insertGetId([
            'submission_id' => $id, 'document_type' => $name, 'uploaded_by' => $this->owner->user_id,
            'original_name' => "legacy-$index.pdf", 'disk' => 'local', 'path' => $path,
            'mime_type' => 'application/pdf', 'size' => 11, 'created_at' => now(), 'updated_at' => now(),
        ], 'document_id');
    }
    $migration = require database_path('migrations/2026_11_02_010000_add_submission_document_versions.php');
    $migration->up();
    $migration->up();
    $this->assertDatabaseHas('submission_documents', ['document_id' => $ids[0], 'document_type_id' => $this->documentType->document_type_id]);
    foreach (array_slice($ids, 1) as $documentId) {
        $this->assertDatabaseHas('submission_documents', ['document_id' => $documentId, 'document_type_id' => null]);
    }
    $this->assertDatabaseCount('submission_document_versions', 3);
    foreach ($ids as $index => $documentId) {
        $this->get("/api/submissions/$id/documents/$documentId/download?version=1")->assertDownload("legacy-$index.pdf");
    }
});

it('rejects creating or moving a submission to an unusable checklist without changing data', function (string $configuration) {
    $id = $this->actingAs($this->owner)->postJson('/api/submissions', $this->payload)->assertCreated()->json('data.submission_id');
    $jobType = JobType::create(['name' => 'Unconfigured', 'is_active' => true]);
    if ($configuration !== 'empty') {
        $jobType->documentTypes()->attach(DocumentType::factory()->inactive()->create()->document_type_id, ['is_required' => $configuration === 'inactive-required']);
    }
    if ($configuration === 'inactive-required') {
        $jobType->documentTypes()->attach(DocumentType::factory()->create()->document_type_id, ['is_required' => false]);
    }
    $payload = [...$this->payload, 'job_type_id' => $jobType->job_type_id];
    $this->postJson('/api/submissions', $payload)->assertUnprocessable()->assertJsonFragment(['field' => 'job_type_id']);
    foreach (['DRAFT', 'REVISION'] as $status) {
        DB::table('submissions')->where('submission_id', $id)->update(['status' => $status]);
        $this->putJson("/api/submissions/$id", $payload)->assertUnprocessable()->assertJsonFragment(['field' => 'job_type_id']);
        $this->assertDatabaseHas('submissions', ['submission_id' => $id, 'job_type_id' => $this->payload['job_type_id'], 'status' => $status]);
    }
    $this->assertDatabaseCount('submissions', 1);
    $this->assertDatabaseCount('submission_status_history', 1);
})->with(['empty', 'inactive-required', 'inactive-optional']);

it('allows creating and changing submissions with an active optional-only checklist', function () {
    $jobType = JobType::create(['name' => 'Optional checklist', 'is_active' => true]);
    $jobType->documentTypes()->attach(DocumentType::factory()->create()->document_type_id, ['is_required' => false]);
    $id = $this->actingAs($this->owner)->postJson('/api/submissions', $this->payload)->assertCreated()->json('data.submission_id');
    $payload = [...$this->payload, 'job_type_id' => $jobType->job_type_id];
    $this->putJson("/api/submissions/$id", $payload)->assertOk()->assertJsonPath('data.job_type_id', $jobType->job_type_id);
    $this->postJson('/api/submissions', $payload)->assertCreated();
});

it('protects the last upload option until a submission is terminal', function (string $status) {
    DB::table('document_requirements')->update(['is_required' => false]);
    $id = $this->actingAs($this->owner)->postJson('/api/submissions', $this->payload)->assertCreated()->json('data.submission_id');
    DB::table('submissions')->where('submission_id', $id)->update(['status' => $status]);
    $terminal = in_array($status, ['APPROVED', 'REJECTED'], true);
    $this->actingAs(User::factory()->admin()->create());
    $response = $this->putJson("/api/document-types/{$this->documentType->document_type_id}", [
        'name' => $this->documentType->name, 'requires_expiry' => false, 'is_active' => false,
    ]);
    $response->assertStatus($terminal ? 200 : 422);
    $response = $this->putJson("/api/job-types/{$this->payload['job_type_id']}/document-requirements", ['requirements' => []]);
    $response->assertStatus($terminal ? 200 : 422);
    if (! $terminal) {
        $this->assertDatabaseHas('document_types', ['document_type_id' => $this->documentType->document_type_id, 'is_active' => true]);
        $this->assertDatabaseHas('document_requirements', ['job_type_id' => $this->payload['job_type_id'], 'document_type_id' => $this->documentType->document_type_id]);
        $this->assertDatabaseCount('audit_logs', 0);
    }
})->with(['DRAFT', 'SUBMITTED', 'DOCUMENT_REVIEW', 'REVISION', 'EVALUATION', 'FINAL_REVIEW', 'APPROVED', 'REJECTED']);

it('allows disabling an optional document while another active upload option remains', function () {
    DB::table('document_requirements')->update(['is_required' => false]);
    DB::table('document_requirements')->insert(['job_type_id' => $this->payload['job_type_id'], 'document_type_id' => DocumentType::factory()->create()->document_type_id, 'is_required' => false]);
    $this->actingAs($this->owner)->postJson('/api/submissions', $this->payload)->assertCreated();
    $this->actingAs(User::factory()->admin()->create())->putJson("/api/document-types/{$this->documentType->document_type_id}", [
        'name' => $this->documentType->name, 'requires_expiry' => false, 'is_active' => false,
    ])->assertOk();
});

it('rejects disabling the final active optional document even when inactive alternatives remain', function () {
    DB::table('document_requirements')->update(['is_required' => false]);
    $other = DocumentType::factory()->create();
    DB::table('document_requirements')->insert(['job_type_id' => $this->payload['job_type_id'], 'document_type_id' => $other->document_type_id, 'is_required' => false]);
    $this->actingAs($this->owner)->postJson('/api/submissions', $this->payload)->assertCreated();
    $this->actingAs(User::factory()->admin()->create());
    foreach ([$other, $this->documentType] as $index => $document) {
        $this->putJson("/api/document-types/{$document->document_type_id}", [
            'name' => $document->name, 'requires_expiry' => false, 'is_active' => false,
        ])->assertStatus($index === 0 ? 200 : 422);
    }
    $this->assertDatabaseHas('document_types', ['document_type_id' => $this->documentType->document_type_id, 'is_active' => true]);
});

it('checks the checklist inside the submission transaction after request validation', function () {
    $this->actingAs($this->owner);
    $request = StoreSubmissionRequest::create('/api/submissions', 'POST', $this->payload);
    $request->setContainer(app())->setRedirector(app('redirect'));
    $request->setUserResolver(fn () => $this->owner);
    $request->validateResolved();
    DB::table('document_requirements')->delete();
    expect(fn () => app(SubmissionController::class)->store($request))
        ->toThrow(ValidationException::class);
    $this->assertDatabaseCount('submissions', 0);
    $this->assertDatabaseCount('submission_status_history', 0);
});

it('rejects changing job types after upload or during revision without changing data', function (string $status, bool $upload) {
    $id = $this->actingAs($this->owner)->postJson('/api/submissions', $this->payload)->assertCreated()->json('data.submission_id');
    if ($upload) {
        $this->postJson("/api/submissions/$id/documents", [
            'document_type_id' => $this->documentType->document_type_id,
            'file' => UploadedFile::fake()->create('required.pdf', 10, 'application/pdf'),
        ])->assertCreated();
    }
    DB::table('submissions')->where('submission_id', $id)->update(['status' => $status]);
    $job = JobType::create(['name' => 'Other valid job', 'is_active' => true]);
    $job->documentTypes()->attach($this->documentType->document_type_id, ['is_required' => true]);
    $files = Storage::disk('local')->allFiles();

    $this->putJson("/api/submissions/$id", [...$this->payload, 'job_type_id' => $job->job_type_id, 'project_name' => 'Changed'])
        ->assertConflict();
    $this->assertDatabaseHas('submissions', [
        'submission_id' => $id, 'job_type_id' => $this->payload['job_type_id'],
        'project_name' => $this->payload['project_name'], 'status' => $status,
    ]);
    $this->assertDatabaseCount('submission_documents', $upload ? 1 : 0);
    $this->assertDatabaseCount('submission_document_versions', $upload ? 1 : 0);
    expect(Storage::disk('local')->allFiles())->toBe($files);

    $this->putJson("/api/submissions/$id", [...$this->payload, 'project_name' => 'Updated project'])
        ->assertOk()->assertJsonPath('data.project_name', 'Updated project')
        ->assertJsonPath('data.job_type_id', $this->payload['job_type_id']);
})->with([
    'draft after upload' => ['DRAFT', true],
    'revision after upload' => ['REVISION', true],
    'revision without files' => ['REVISION', false],
]);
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
