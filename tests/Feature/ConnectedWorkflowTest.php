<?php

use App\Jobs\ProcessPlagiarismCheck;
use App\Models\Contractor;
use App\Models\PlagiarismCheck;
use App\Models\User;
use App\Services\Ai\PlagiarismAiClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

it('connects admin setup, contractor upload, both AI services, manual review and final result', function () {
    Storage::fake('local');
    Queue::fake();
    Http::preventStrayRequests();
    config([
        'csms.ai.scoring.endpoint' => 'https://scoring.test/v1/score', 'csms.ai.scoring.token' => 'score-secret',
        'csms.ai.plagiarism.endpoint' => 'https://plagiarism.test/v1/plagiarism/check', 'csms.ai.plagiarism.token' => 'plag-secret',
        'csms.plagiarism.risk_threshold' => 70,
    ]);
    $admin = User::factory()->admin()->create();
    $auditor = User::factory()->auditor()->create();
    $company = Contractor::create(['company_name' => 'PT Connected']);
    $contractor = User::factory()->create(['contractor_id' => $company->contractor_id]);
    $this->actingAs($admin);
    $job = $this->postJson('/api/job-types', ['name' => 'Pekerjaan Uji'])->assertCreated()->json('data.job_type_id');
    $documentType = $this->postJson('/api/document-types', ['name' => 'HSE Plan'])->assertCreated()->json('data.document_type_id');
    $this->putJson("/api/job-types/{$job}/document-requirements", ['requirements' => [['document_type_id' => $documentType, 'is_required' => true]]])->assertOk();
    $criterion = $this->postJson('/api/evaluation-criteria', ['name' => 'Kelengkapan Dokumen'])->assertCreated()->json('data.criterion_id');
    $this->postJson('/api/evaluation-templates', ['job_type_id' => $job, 'name' => 'Rubrik Uji',
        'criteria' => [['criterion_id' => $criterion, 'weight' => 100, 'sort_order' => 1]],
    ])->assertCreated();
    $id = $this->actingAs($contractor)->postJson('/api/submissions', ['job_type_id' => $job, 'project_name' => 'Proyek Uji', 'project_location' => 'Lokasi Uji'])
        ->assertCreated()->json('data.submission_id');
    $document = $this->post("/api/submissions/{$id}/documents", [
        'document_type_id' => $documentType, 'file' => UploadedFile::fake()->createWithContent('hse.pdf', "%PDF-1.4\n1 0 obj<</Type /Catalog>>endobj\n%%EOF"),
    ])->assertCreated()->json('data.submission_document_id');
    $this->postJson("/api/submissions/{$id}/submit")->assertOk();
    $this->actingAs($admin)->postJson("/api/submissions/{$id}/assignments", ['auditor_id' => $auditor->user_id])->assertCreated();
    $this->actingAs($auditor)->putJson("/api/submission-documents/{$document}/review", ['status' => 'VALID', 'reviewer_note' => 'Berkas diperiksa'])->assertOk();
    Http::fake([
        'https://scoring.test/*' => Http::response(['model_name' => 'test', 'model_version' => 'test-v1',
            'result' => ['confidence' => 0.8, 'recommendation' => 'Review auditor diperlukan',
                'details' => [['criterion_id' => $criterion, 'score' => 75, 'note' => 'Bukti tersedia', 'risk_flag' => 'LOW']]]]),
        'https://plagiarism.test/*' => fn ($request) => Http::response(['success' => true, 'data' => ['plagiarism_check_id' => (int) collect($request->data())->firstWhere('name', 'plagiarism_check_id')['contents'],
            'version_id' => (int) collect($request->data())->firstWhere('name', 'version_id')['contents'],
            'matched_version_id' => null, 'similarity_score' => 12,
            'result_summary' => 'Kemiripan rendah', 'model_name' => 'test', 'model_version' => 'v1']]),
    ]);
    $ai = $this->postJson("/api/submissions/{$id}/evaluations/ai")->assertCreated()->json('data.evaluation_id');
    $version = $this->getJson("/api/submission-documents/{$document}/versions")->assertOk()->json('data.0.version_id');
    $check = PlagiarismCheck::where('version_id', $version)->first();
    if ($check === null) {
        $checkId = $this->postJson('/api/plagiarism-checks', ['version_id' => $version])->assertStatus(202)->json('data.plagiarism_check_id');
    } else {
        $checkId = $check->plagiarism_check_id;
    }
    (new ProcessPlagiarismCheck($checkId))->handle(app(PlagiarismAiClient::class));
    $this->getJson("/api/plagiarism-checks/{$checkId}")->assertOk()->assertJsonPath('data.status', 'COMPLETED')->assertJsonPath('data.similarity_score', 12);
    $manual = $this->postJson("/api/evaluations/{$ai}/manual")->assertOk()->json('data.evaluation_id');
    $templateId = $this->getJson("/api/evaluations/{$manual}")->assertOk()->json('data.template_id');
    $this->getJson("/api/evaluation-templates/{$templateId}")->assertOk()->assertJsonCount(1, 'data.criteria');
    $this->putJson("/api/evaluations/{$ai}/approve")->assertOk();
    $this->putJson("/api/evaluations/{$manual}", ['details' => [['criterion_id' => $criterion, 'score' => 85, 'note' => 'Diperiksa di lapangan']]])->assertOk();
    $this->postJson("/api/submissions/{$id}/findings", ['finding_type' => 'Pemeriksaan', 'description' => 'Dokumen sesuai', 'severity' => 'LOW'])->assertCreated();
    $this->putJson("/api/evaluations/{$manual}/complete")->assertOk();
    $this->postJson("/api/submissions/{$id}/decision", ['decision' => 'QUALIFIED',
        'qualification' => ['level' => 'A', 'valid_from' => '2026-11-06T00:00:00Z', 'valid_until' => '2027-11-06T00:00:00Z'],
    ])->assertCreated()->assertJsonPath('data.final_score', 81);
    $this->actingAs($contractor)->getJson("/api/submissions/{$id}/decision")->assertOk()->assertJsonPath('data.final_score', 81)->assertJsonMissingPath('data.ai_score');
    $this->getJson('/api/notifications')->assertOk();
    $this->putJson('/api/notifications/read-all')->assertOk();
    $this->getJson('/api/contractor/dashboard')->assertOk()->assertJsonPath('data.summary.approved', 1);
    Http::assertSent(fn ($request) => $request->url() === 'https://scoring.test/v1/score' && $request->hasHeader('X-AI-Service-Secret', 'score-secret'));
    Http::assertSent(fn ($request) => $request->url() === 'https://plagiarism.test/v1/plagiarism/check' && $request->hasHeader('Authorization', 'Bearer plag-secret'));
});
