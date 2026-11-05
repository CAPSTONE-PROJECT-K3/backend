<?php

use App\Models\DocumentType;
use App\Models\JobType;
use App\Models\Submission;
use App\Models\SubmissionDocument;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

it('requires a contractor account for the dashboard', function () {
    $this->getJson('/api/contractor/dashboard')->assertUnauthorized();
    $this->actingAs(User::factory()->admin()->create())
        ->getJson('/api/contractor/dashboard')->assertForbidden();
    $this->actingAs(User::factory()->auditor()->create())
        ->getJson('/api/contractor/dashboard')->assertForbidden();
    $this->actingAs(User::factory()->create(['contractor_id' => null]))
        ->getJson('/api/contractor/dashboard')->assertForbidden();
});

it('returns empty arrays and zero counts for a contractor without submissions', function () {
    $contractorId = DB::table('contractors')->insertGetId(['company_name' => 'Empty', 'is_active' => true], 'contractor_id');
    $this->actingAs(User::factory()->create(['contractor_id' => $contractorId]))
        ->getJson('/api/contractor/dashboard')
        ->assertOk()
        ->assertJsonPath('data.summary', ['total_submissions' => 0, 'in_review' => 0, 'approved' => 0, 'rejected' => 0])
        ->assertJsonPath('data.documents', [])
        ->assertJsonPath('data.history', []);
});

it('scopes dashboard counts history and latest document requirements to the contractor', function () {
    $contractorId = DB::table('contractors')->insertGetId(['company_name' => 'Own', 'is_active' => true], 'contractor_id');
    $otherId = DB::table('contractors')->insertGetId(['company_name' => 'Other', 'is_active' => true], 'contractor_id');
    $user = User::factory()->create(['contractor_id' => $contractorId]);
    $job = JobType::create(['name' => 'Dashboard job', 'is_active' => true]);

    foreach (['DRAFT', 'EVALUATION', 'APPROVED', 'REJECTED'] as $status) {
        $latest = Submission::create([
            'contractor_id' => $contractorId,
            'job_type_id' => $job->job_type_id,
            'submission_no' => "CSMS-{$status}",
            'project_name' => 'Own project',
            'status' => $status,
            'current_stage' => 'Evaluasi',
        ]);
    }
    Submission::create([
        'contractor_id' => $otherId,
        'job_type_id' => $job->job_type_id,
        'submission_no' => 'CSMS-OTHER',
        'project_name' => 'Other project',
        'status' => 'APPROVED',
    ]);
    $type = DocumentType::create(['name' => 'HSE Plan', 'requires_expiry' => false, 'is_active' => true]);
    DB::table('document_requirements')->insert([
        'job_type_id' => $job->job_type_id,
        'document_type_id' => $type->document_type_id,
        'is_required' => true,
    ]);
    SubmissionDocument::create([
        'submission_id' => $latest->submission_id,
        'document_type_id' => $type->document_type_id,
        'status' => 'VALID',
    ]);

    $this->actingAs($user)->getJson('/api/contractor/dashboard')
        ->assertOk()
        ->assertJsonPath('data.summary', ['total_submissions' => 4, 'in_review' => 1, 'approved' => 1, 'rejected' => 1])
        ->assertJsonCount(4, 'data.history')
        ->assertJsonPath('data.history.0.number', 'CSMS-REJECTED')
        ->assertJsonPath('data.history.0.status', 'Gagal - Ditolak')
        ->assertJsonPath('data.documents.0.label', 'HSE Plan')
        ->assertJsonPath('data.documents.0.status', 'Lengkap');
});
