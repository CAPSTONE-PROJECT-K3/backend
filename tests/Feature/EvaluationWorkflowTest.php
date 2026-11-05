<?php

use App\Models\Evaluation;
use App\Models\EvaluationCriterion;
use App\Models\EvaluationTemplate;
use App\Models\JobType;
use App\Models\User;
use App\Services\EvaluationResultService;
use App\Services\FinalScoreCalculator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->admin = User::factory()->admin()->create();
    $this->auditor = User::factory()->auditor()->create();
    $this->otherAuditor = User::factory()->auditor()->create();
    $job = JobType::create(['name' => 'Smoke job', 'is_active' => true]);
    $this->criterion = EvaluationCriterion::create(['name' => 'Smoke criterion', 'evaluation_type' => 'HUMAN', 'is_active' => true]);
    $this->template = EvaluationTemplate::create(['name' => 'Smoke template', 'job_type_id' => $job->job_type_id, 'version' => 1, 'is_active' => true]);
    DB::table('evaluation_template_criteria')->insert(['template_id' => $this->template->template_id, 'criterion_id' => $this->criterion->criterion_id, 'weight' => 100, 'sort_order' => 1]);
    DB::table('contractors')->insert(['contractor_id' => 1, 'company_name' => 'Smoke contractor']);
    DB::table('submissions')->insert(['submission_id' => 1, 'submission_no' => 'SMOKE-1', 'contractor_id' => 1, 'job_type_id' => $job->job_type_id, 'status' => 'SUBMITTED', 'submitted_at' => now()]);
});

function assignSmokeSubmission($test): int
{
    return $test->actingAs($test->admin)->postJson('/api/submissions/1/assignments', ['auditor_id' => $test->auditor->user_id])
        ->assertCreated()->json('data.assignment_id');
}

function manualSmokePayload($test, int $score = 80): array
{
    return ['template_id' => $test->template->template_id, 'details' => [['criterion_id' => $test->criterion->criterion_id, 'score' => $score]]];
}

it('lists the verification queue and creates a single assignment with notifications', function () {
    $this->actingAs($this->admin)->getJson('/api/verification/queue')->assertOk()->assertJsonCount(1, 'data');
    assignSmokeSubmission($this);
    $this->assertDatabaseHas('submissions', ['submission_id' => 1, 'status' => 'DOCUMENT_REVIEW']);
    $this->assertDatabaseCount('notifications', 2);
    $this->assertDatabaseCount('audit_logs', 1);
    $this->postJson('/api/submissions/1/assignments', ['auditor_id' => $this->auditor->user_id])->assertConflict();
    $this->actingAs($this->auditor)->getJson('/api/assignments/me')->assertOk()->assertJsonCount(1, 'data');
    $this->actingAs($this->otherAuditor)->getJson('/api/assignments/me')->assertOk()->assertJsonCount(0, 'data');
});

it('runs manual evaluation from draft through update and completion', function () {
    assignSmokeSubmission($this);
    DB::table('submissions')->where('submission_id', 1)->update(['status' => 'EVALUATION']);
    $id = $this->actingAs($this->auditor)->postJson('/api/submissions/1/evaluations/manual', manualSmokePayload($this))
        ->assertCreated()->assertJsonPath('data.score', 80)->json('data.evaluation_id');
    $payload = manualSmokePayload($this, 90);
    unset($payload['template_id']);
    $this->putJson("/api/evaluations/{$id}", $payload)->assertOk()->assertJsonPath('data.score', 90);
    $this->getJson("/api/evaluations/{$id}")->assertOk()->assertJsonPath('data.score', 90);
    $this->putJson("/api/evaluations/{$id}/complete")->assertOk()->assertJsonPath('data.status', 'COMPLETED');
    $this->assertDatabaseHas('submissions', ['submission_id' => 1, 'status' => 'FINAL_REVIEW']);
    $this->putJson("/api/evaluations/{$id}", $payload)->assertConflict();
});

it('rejects evaluation by an unassigned auditor and scores above 100', function () {
    assignSmokeSubmission($this);
    DB::table('submissions')->where('submission_id', 1)->update(['status' => 'EVALUATION']);
    $this->actingAs($this->otherAuditor)->postJson('/api/submissions/1/evaluations/manual', manualSmokePayload($this))->assertForbidden();
    $this->actingAs($this->auditor)->postJson('/api/submissions/1/evaluations/manual', manualSmokePayload($this, 101))->assertUnprocessable();
});

it('creates a finding and restricts access to the assigned auditor', function () {
    assignSmokeSubmission($this);
    $payload = ['finding_type' => 'K3', 'description' => 'Missing equipment', 'severity' => 'HIGH'];
    $this->actingAs($this->otherAuditor)->postJson('/api/submissions/1/findings', $payload)->assertForbidden();
    $this->actingAs($this->auditor)->postJson('/api/submissions/1/findings', $payload)->assertCreated();
    $this->getJson('/api/submissions/1/findings')->assertOk()->assertJsonCount(1, 'data');
});

it('saves an AI draft and allows the assigned auditor to approve it', function () {
    $contractorUser = User::factory()->create([
        'contractor_id' => 1,
        'is_active' => true,
    ]);
    assignSmokeSubmission($this);
    DB::table('submissions')->where('submission_id', 1)->update(['status' => 'EVALUATION']);
    $this->actingAs($this->auditor);
    $evaluation = app(EvaluationResultService::class)->saveAiDraft(1, $this->template->template_id,
        ['confidence' => 0.9, 'details' => [['criterion_id' => $this->criterion->criterion_id, 'score' => 70]]],
        ['result' => 'smoke'], 'test-model', '1', 0.5);
    $this->getJson(
        "/api/evaluations/{$evaluation->evaluation_id}"
    )
        ->assertOk()
        ->assertJsonMissingPath('data.raw_response');

    $this->getJson(
        "/api/evaluations/{$evaluation->evaluation_id}?include_raw=true"
    )
        ->assertOk()
        ->assertJsonPath(
            'data.raw_response.result',
            'smoke'
        );
    $this->putJson("/api/evaluations/{$evaluation->evaluation_id}/approve")->assertOk()->assertJsonPath('data.status', 'COMPLETED');
    $this->assertDatabaseHas('notifications', [
        'user_id' => $contractorUser->user_id,
        'submission_id' => 1,
        'category' => 'Penilaian',
        'channel' => 'IN_APP',
        'delivery_status' => 'SENT',
    ]);

    $this->assertDatabaseHas('notifications', [
        'user_id' => $contractorUser->user_id,
        'submission_id' => 1,
        'category' => 'Penilaian',
        'channel' => 'EMAIL',
        'delivery_status' => 'PENDING',
    ]);
    $this->putJson("/api/evaluations/{$evaluation->evaluation_id}/approve")->assertConflict();
});

it('calculates final scores and handles missing scores', function () {
    $calculator = new FinalScoreCalculator;
    expect($calculator->calculate(70, 90)['final_score'])->toBe(82.0)
        ->and($calculator->calculate(null, 90)['final_score'])->toBe(90.0)
        ->and($calculator->calculate(null, null)['final_score'])->toBeNull();
    expect(fn () => $calculator->calculate(101, 90))->toThrow(InvalidArgumentException::class);
});

it('requires authentication and prohibits contractor changes to master data', function () {
    $this->getJson('/api/job-types')->assertUnauthorized();
    $contractor = User::factory()->create();
    $this->actingAs($contractor)->postJson('/api/job-types', ['name' => 'Forbidden'])->assertForbidden();
});

function aiReviewDraft($test): Evaluation
{
    assignSmokeSubmission($test);
    DB::table('submissions')->where('submission_id', 1)->update(['status' => 'EVALUATION']);
    $test->actingAs($test->auditor);

    return app(EvaluationResultService::class)->saveAiDraft(1, $test->template->template_id,
        ['details' => [['criterion_id' => $test->criterion->criterion_id, 'score' => 70]]],
        [], 'test-model', '1', 0.5);
}

it('rejects AI with a reason and starts an empty manual draft that can be completed', function () {
    $ai = aiReviewDraft($this);
    $this->putJson("/api/evaluations/{$ai->evaluation_id}/reject", ['note' => ' '])->assertUnprocessable();
    $manualId = $this->putJson("/api/evaluations/{$ai->evaluation_id}/reject", ['note' => 'Bukti tidak sesuai'])
        ->assertOk()->json('data.evaluation_id');
    expect($ai->fresh()->rejection_note)->toBe('Bukti tidak sesuai');
    $this->getJson("/api/evaluations/{$ai->evaluation_id}")->assertOk()->assertJsonPath('data.rejection_note', 'Bukti tidak sesuai');
    $this->getJson("/api/evaluations/{$manualId}")->assertOk()->assertJsonPath('data.template_id', $this->template->template_id);
    $this->putJson("/api/evaluations/{$ai->evaluation_id}/reject", ['note' => 'Ulang'])->assertConflict();
    $this->assertDatabaseHas('audit_logs', ['action' => 'REJECT_AI_SCORING', 'entity_id' => $ai->evaluation_id]);
    $this->getJson("/api/evaluations/{$manualId}")->assertOk()->assertJsonPath('data.score', null)->assertJsonCount(0, 'data.details');
    $this->putJson("/api/evaluations/{$ai->evaluation_id}/approve")->assertConflict();
    $this->putJson("/api/evaluations/{$manualId}/complete")->assertUnprocessable();
    $payload = manualSmokePayload($this, 90);
    unset($payload['template_id']);
    $this->putJson("/api/evaluations/{$manualId}", $payload)->assertOk();
    $this->putJson("/api/evaluations/{$manualId}/complete")->assertOk();
    $this->getJson('/api/submissions/1/evaluations')->assertOk()->assertJsonPath('data.score_preview.ai_score', null)->assertJsonPath('data.score_preview.final_score', 90);
});

it('resumes manual work without rejecting AI or overwriting manual scores', function () {
    $ai = aiReviewDraft($this);
    $id = $this->postJson("/api/evaluations/{$ai->evaluation_id}/manual")->assertOk()->json('data.evaluation_id');
    $payload = manualSmokePayload($this, 85);
    unset($payload['template_id']);
    $this->putJson("/api/evaluations/{$id}", $payload)->assertOk();
    $this->postJson("/api/evaluations/{$ai->evaluation_id}/manual")->assertOk()->assertJsonPath('data.evaluation_id', $id);
    expect($ai->fresh()->rejected_at)->toBeNull();
    $this->getJson("/api/evaluations/{$id}")->assertOk()->assertJsonPath('data.score', 85);
});

it('guards review actions by assigned auditor and submission stage', function () {
    $ai = aiReviewDraft($this);
    foreach ([$this->admin, $this->otherAuditor] as $user) {
        $this->actingAs($user)->postJson("/api/evaluations/{$ai->evaluation_id}/manual")->assertForbidden();
        $this->putJson("/api/evaluations/{$ai->evaluation_id}/reject", ['note' => 'Alasan'])->assertForbidden();
    }
    $this->actingAs($this->auditor)->putJson("/api/evaluations/{$ai->evaluation_id}/approve")->assertOk();
    $this->putJson("/api/evaluations/{$ai->evaluation_id}/reject", ['note' => 'Alasan'])->assertConflict();
    DB::table('submissions')->where('submission_id', 1)->update(['status' => 'FINAL_REVIEW']);
    $this->postJson("/api/evaluations/{$ai->evaluation_id}/manual")->assertConflict();
});
