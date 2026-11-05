<?php

use App\Models\EvaluationTemplate;
use App\Models\JobType;
use App\Models\User;
use App\Services\ReportExporter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->auditor = User::factory()->auditor()->create();
    $this->otherAuditor = User::factory()->auditor()->create();

    $this->contractorId = DB::table('contractors')->insertGetId([
        'company_name' => 'PT Final Decision Test',
        'is_active' => true,
        'created_at' => now(),
        'updated_at' => now(),
    ], 'contractor_id');

    $this->contractorUser = User::factory()->create([
        'contractor_id' => $this->contractorId,
        'is_active' => true,
    ]);

    $job = JobType::create([
        'name' => 'Final Decision Job',
        'is_active' => true,
    ]);

    $this->template = EvaluationTemplate::create([
        'job_type_id' => $job->job_type_id,
        'name' => 'Final Decision Template',
        'version' => 1,
        'is_active' => true,
    ]);

    $this->submissionId = DB::table('submissions')->insertGetId([
        'submission_no' => 'CSMS-FINAL-001',
        'contractor_id' => $this->contractorId,
        'job_type_id' => $job->job_type_id,
        'status' => 'FINAL_REVIEW',
        'submitted_at' => now(),
        'created_at' => now(),
        'updated_at' => now(),
    ], 'submission_id');

    $this->assignmentId = DB::table(
        'auditor_assignments'
    )->insertGetId([
        'submission_id' => $this->submissionId,
        'auditor_id' => $this->auditor->user_id,
        'assigned_at' => now(),
        'priority' => 'MEDIUM',
        'status' => 'IN_PROGRESS',
        'created_at' => now(),
        'updated_at' => now(),
    ], 'assignment_id');

    DB::table('evaluations')->insert([
        'submission_id' => $this->submissionId,
        'assignment_id' => $this->assignmentId,
        'template_id' => $this->template->template_id,
        'evaluator_id' => $this->auditor->user_id,
        'type' => 'HUMAN',
        'status' => 'COMPLETED',
        'score' => 78,
        'evaluated_at' => now(),
        'created_at' => now(),
        'updated_at' => now(),
    ]);
});

function addCompletedFinalDecisionAi(
    object $test,
    float $score = 82
): void {
    DB::table('evaluations')->insert([
        'submission_id' => $test->submissionId,
        'assignment_id' => $test->assignmentId,
        'template_id' => $test->template->template_id,
        'evaluator_id' => null,
        'type' => 'AI',
        'status' => 'COMPLETED',
        'score' => $score,
        'evaluated_at' => now(),
        'created_at' => now(),
        'updated_at' => now(),
    ]);
}

function finalDecisionQualificationPayload(
    string $decision = 'QUALIFIED'
): array {
    $validFrom = now('UTC')->addDay()->startOfDay();

    return [
        'decision' => $decision,
        'note' => 'Hasil evaluasi telah ditinjau',
        'qualification' => [
            'level' => 'A',
            'valid_from' => $validFrom->format('Y-m-d\TH:i:s\Z'),
            'valid_until' => $validFrom->copy()
                ->addYear()
                ->format('Y-m-d\TH:i:s\Z'),
        ],
    ];
}

it('creates a qualified decision with combined AI and manual scores', function () {
    $secondActiveUser = User::factory()->create([
        'contractor_id' => $this->contractorId,
        'is_active' => true,
    ]);

    $inactiveUser = User::factory()->create([
        'contractor_id' => $this->contractorId,
        'is_active' => false,
    ]);

    addCompletedFinalDecisionAi($this);

    $response = $this
        ->actingAs($this->auditor)
        ->postJson(
            "/api/submissions/{$this->submissionId}/decision",
            finalDecisionQualificationPayload()
        );

    $response
        ->assertCreated()
        ->assertJsonPath('success', true)
        ->assertJsonPath(
            'message',
            'Keputusan akhir berhasil disimpan'
        )
        ->assertJsonPath('data.decision', 'QUALIFIED')
        ->assertJsonPath('data.ai_score', 82)
        ->assertJsonPath('data.manual_score', 78)
        ->assertJsonPath('data.final_score', 79.6)
        ->assertJsonPath(
            'data.submission_status',
            'APPROVED'
        )
        ->assertJsonPath('data.qualification.level', 'A')
        ->assertJsonPath(
            'data.qualification.score',
            79.6
        );

    $this->assertDatabaseHas('decisions', [
        'submission_id' => $this->submissionId,
        'decided_by' => $this->auditor->user_id,
        'decision' => 'QUALIFIED',
        'ai_score' => 82,
        'manual_score' => 78,
        'final_score' => 79.6,
    ]);

    $this->assertDatabaseHas('submissions', [
        'submission_id' => $this->submissionId,
        'status' => 'APPROVED',
    ]);

    $this->assertDatabaseHas('auditor_assignments', [
        'assignment_id' => $this->assignmentId,
        'status' => 'COMPLETED',
    ]);

    $this->assertDatabaseHas('submission_status_history', [
        'submission_id' => $this->submissionId,
        'changed_by' => $this->auditor->user_id,
        'status' => 'APPROVED',
    ]);

    $this->assertDatabaseHas('audit_logs', [
        'user_id' => $this->auditor->user_id,
        'submission_id' => $this->submissionId,
        'action' => 'FINAL_DECISION',
        'entity_type' => 'decision',
    ]);

    $this->assertDatabaseHas('notifications', [
        'user_id' => $this->contractorUser->user_id,
        'submission_id' => $this->submissionId,
        'category' => 'Keputusan',
        'channel' => 'IN_APP',
        'delivery_status' => 'SENT',
    ]);

    $this->assertDatabaseHas('notifications', [
        'user_id' => $this->contractorUser->user_id,
        'submission_id' => $this->submissionId,
        'category' => 'Keputusan',
        'channel' => 'EMAIL',
        'delivery_status' => 'PENDING',
    ]);

    $this->assertDatabaseHas('notifications', [
        'user_id' => $secondActiveUser->user_id,
        'channel' => 'IN_APP',
        'delivery_status' => 'SENT',
    ]);

    $this->assertDatabaseHas('notifications', [
        'user_id' => $secondActiveUser->user_id,
        'channel' => 'EMAIL',
        'delivery_status' => 'PENDING',
    ]);

    $this->assertDatabaseMissing('notifications', [
        'user_id' => $inactiveUser->user_id,
    ]);

    $this->assertDatabaseCount(
        'contractor_qualifications',
        1
    );

    $this->assertDatabaseCount('notifications', 4);
});

it('creates a conditional decision when reason is provided', function () {
    $payload = finalDecisionQualificationPayload(
        'CONDITIONAL'
    );

    $payload['reason'] =
        'Perlu melengkapi tindakan korektif';

    $this
        ->actingAs($this->auditor)
        ->postJson(
            "/api/submissions/{$this->submissionId}/decision",
            $payload
        )
        ->assertCreated()
        ->assertJsonPath('data.decision', 'CONDITIONAL')
        ->assertJsonPath('data.ai_score', null)
        ->assertJsonPath('data.manual_score', 78)
        ->assertJsonPath('data.final_score', 78)
        ->assertJsonPath(
            'data.submission_status',
            'APPROVED'
        )
        ->assertJsonPath('data.qualification.level', 'A');

    $this->assertDatabaseHas('decisions', [
        'submission_id' => $this->submissionId,
        'decision' => 'CONDITIONAL',
        'reason' => 'Perlu melengkapi tindakan korektif',
        'final_score' => 78,
    ]);

    $this->assertDatabaseCount(
        'contractor_qualifications',
        1
    );
});

it('creates a rejected decision using the manual score only', function () {
    $payload = [
        'decision' => 'REJECTED',
        'note' => 'Tidak memenuhi persyaratan',
        'reason' => 'Nilai evaluasi belum mencukupi',
    ];

    $this
        ->actingAs($this->auditor)
        ->postJson(
            "/api/submissions/{$this->submissionId}/decision",
            $payload
        )
        ->assertCreated()
        ->assertJsonPath('data.decision', 'REJECTED')
        ->assertJsonPath('data.ai_score', null)
        ->assertJsonPath('data.manual_score', 78)
        ->assertJsonPath('data.final_score', 78)
        ->assertJsonPath(
            'data.submission_status',
            'REJECTED'
        )
        ->assertJsonPath('data.qualification', null);

    $this->assertDatabaseHas('submissions', [
        'submission_id' => $this->submissionId,
        'status' => 'REJECTED',
    ]);

    $this->assertDatabaseCount(
        'contractor_qualifications',
        0
    );
});

it('validates the final decision payload', function () {
    $validQualification =
        finalDecisionQualificationPayload()['qualification'];

    $invalidPayloads = [
        [
            'decision' => 'UNKNOWN',
        ],
        [
            'decision' => 'CONDITIONAL',
            'qualification' => $validQualification,
        ],
        [
            'decision' => 'CONDITIONAL',
            'reason' => '   ',
            'qualification' => $validQualification,
        ],
        [
            'decision' => 'QUALIFIED',
        ],
        [
            'decision' => 'QUALIFIED',
            'qualification' => [
                ...$validQualification,
                'level' => '   ',
            ],
        ],
        [
            'decision' => 'REJECTED',
            'reason' => 'Tidak memenuhi persyaratan',
            'qualification' => $validQualification,
        ],
        [
            'decision' => 'QUALIFIED',
            'qualification' => [
                ...$validQualification,
                'valid_until' => $validQualification['valid_from'],
            ],
        ],
    ];

    foreach ($invalidPayloads as $payload) {
        $this
            ->actingAs($this->auditor)
            ->postJson(
                "/api/submissions/{$this->submissionId}/decision",
                $payload
            )
            ->assertUnprocessable();
    }

    $this->assertDatabaseCount('decisions', 0);
    $this->assertDatabaseCount(
        'contractor_qualifications',
        0
    );
});

it('rejects evaluation scores outside the allowed range', function () {
    DB::table('evaluations')
        ->where('submission_id', $this->submissionId)
        ->where('type', 'HUMAN')
        ->update(['score' => 101]);

    $this
        ->actingAs($this->auditor)
        ->postJson(
            "/api/submissions/{$this->submissionId}/decision",
            finalDecisionQualificationPayload()
        )
        ->assertUnprocessable()
        ->assertJsonPath('success', false);

    $this->assertDatabaseCount('decisions', 0);
});

it('restricts decision creation to the assigned auditor', function () {
    $url =
        "/api/submissions/{$this->submissionId}/decision";

    $payload = finalDecisionQualificationPayload();

    $this->postJson($url, $payload)
        ->assertUnauthorized();

    $admin = User::factory()->admin()->create();

    $this->actingAs($admin)
        ->postJson($url, $payload)
        ->assertForbidden();

    $this->actingAs($this->contractorUser)
        ->postJson($url, $payload)
        ->assertForbidden();

    $this->actingAs($this->otherAuditor)
        ->postJson($url, $payload)
        ->assertForbidden();

    $this->assertDatabaseCount('decisions', 0);
});

it('returns not found when the submission does not exist', function () {
    $this
        ->actingAs($this->auditor)
        ->postJson(
            '/api/submissions/999999/decision',
            finalDecisionQualificationPayload()
        )
        ->assertNotFound();

    $this->assertDatabaseCount('decisions', 0);
});

it('rejects a submission outside final review', function () {
    DB::table('submissions')
        ->where('submission_id', $this->submissionId)
        ->update(['status' => 'EVALUATION']);

    $this
        ->actingAs($this->auditor)
        ->postJson(
            "/api/submissions/{$this->submissionId}/decision",
            finalDecisionQualificationPayload()
        )
        ->assertConflict();

    $this->assertDatabaseCount('decisions', 0);
});

it('rejects a decision before manual evaluation is completed', function () {
    DB::table('evaluations')
        ->where('submission_id', $this->submissionId)
        ->where('type', 'HUMAN')
        ->update(['status' => 'DRAFT']);

    $this
        ->actingAs($this->auditor)
        ->postJson(
            "/api/submissions/{$this->submissionId}/decision",
            finalDecisionQualificationPayload()
        )
        ->assertConflict();

    $this->assertDatabaseCount('decisions', 0);
});

it('rejects an auditor whose assignment is no longer active', function () {
    DB::table('auditor_assignments')
        ->where('assignment_id', $this->assignmentId)
        ->update(['status' => 'CANCELLED']);

    $this
        ->actingAs($this->auditor)
        ->postJson(
            "/api/submissions/{$this->submissionId}/decision",
            finalDecisionQualificationPayload()
        )
        ->assertForbidden();

    $this->assertDatabaseCount('decisions', 0);
});

it('rejects a second decision for the same submission', function () {
    $url =
        "/api/submissions/{$this->submissionId}/decision";

    $payload = [
        'decision' => 'REJECTED',
        'reason' => 'Persyaratan tidak terpenuhi',
    ];

    $this->actingAs($this->auditor)
        ->postJson($url, $payload)
        ->assertCreated();

    $this->postJson($url, $payload)
        ->assertConflict();

    $this->assertDatabaseCount('decisions', 1);
    $this->assertDatabaseCount('notifications', 2);
});

it('returns the decision to authorized users and hides score details from contractor', function () {
    $secondActiveUser = User::factory()->create([
        'contractor_id' => $this->contractorId,
        'is_active' => true,
    ]);

    $inactiveUser = User::factory()->create([
        'contractor_id' => $this->contractorId,
        'is_active' => false,
    ]);

    addCompletedFinalDecisionAi($this);

    $this
        ->actingAs($this->auditor)
        ->postJson(
            "/api/submissions/{$this->submissionId}/decision",
            finalDecisionQualificationPayload()
        )
        ->assertCreated();

    $url =
        "/api/submissions/{$this->submissionId}/decision";

    $this->actingAs($this->auditor)
        ->getJson($url)
        ->assertOk()
        ->assertJsonPath('data.decision', 'QUALIFIED')
        ->assertJsonPath('data.ai_score', 82)
        ->assertJsonPath('data.manual_score', 78)
        ->assertJsonPath('data.final_score', 79.6);

    $admin = User::factory()->admin()->create();

    $this->actingAs($admin)
        ->getJson($url)
        ->assertOk()
        ->assertJsonPath('data.ai_score', 82)
        ->assertJsonPath('data.manual_score', 78);

    $this->actingAs($this->contractorUser)
        ->getJson($url)
        ->assertOk()
        ->assertJsonPath('data.decision', 'QUALIFIED')
        ->assertJsonPath('data.final_score', 79.6)
        ->assertJsonMissingPath('data.ai_score')
        ->assertJsonMissingPath('data.manual_score');

    $this->actingAs($this->otherAuditor)
        ->getJson($url)
        ->assertForbidden();

    $otherContractorId = DB::table('contractors')
        ->insertGetId([
            'company_name' => 'PT Other Contractor',
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ], 'contractor_id');

    $otherContractorUser = User::factory()->create([
        'contractor_id' => $otherContractorId,
    ]);

    $this->actingAs($otherContractorUser)
        ->getJson($url)
        ->assertForbidden();
});

it('returns not found when the submission or decision does not exist', function () {
    $url =
        "/api/submissions/{$this->submissionId}/decision";

    $this->getJson($url)
        ->assertUnauthorized();

    $this->actingAs($this->auditor)
        ->getJson($url)
        ->assertNotFound();

    $this->getJson('/api/submissions/999999/decision')
        ->assertNotFound();
});

it('returns qualification history in expiry order with ownership restrictions', function () {
    $this
        ->actingAs($this->auditor)
        ->postJson(
            "/api/submissions/{$this->submissionId}/decision",
            finalDecisionQualificationPayload()
        )
        ->assertCreated();

    $jobTypeId = DB::table('submissions')
        ->where('submission_id', $this->submissionId)
        ->value('job_type_id');

    $olderSubmissionId = DB::table('submissions')
        ->insertGetId([
            'submission_no' => 'CSMS-FINAL-OLD',
            'contractor_id' => $this->contractorId,
            'job_type_id' => $jobTypeId,
            'status' => 'APPROVED',
            'submitted_at' => now()->subYears(2),
            'created_at' => now()->subYears(2),
            'updated_at' => now()->subYear(),
        ], 'submission_id');

    $olderDecisionId = DB::table('decisions')
        ->insertGetId([
            'submission_id' => $olderSubmissionId,
            'decided_by' => $this->auditor->user_id,
            'decision' => 'QUALIFIED',
            'ai_score' => null,
            'manual_score' => 70,
            'final_score' => 70,
            'note' => 'Kualifikasi lama',
            'reason' => null,
            'decided_at' => now()->subYear(),
        ], 'decision_id');

    DB::table('contractor_qualifications')->insert([
        'decision_id' => $olderDecisionId,
        'level' => 'B',
        'score' => 70,
        'valid_from' => now()->subYears(2),
        'valid_until' => now()->subYear(),
        'created_at' => now()->subYears(2),
    ]);

    $url =
        "/api/contractors/{$this->contractorId}/qualifications";

    $admin = User::factory()->admin()->create();

    $this->actingAs($admin)
        ->getJson($url)
        ->assertOk()
        ->assertJsonCount(2, 'data')
        ->assertJsonPath('data.0.level', 'A')
        ->assertJsonPath('data.0.is_active', true)
        ->assertJsonPath('data.1.level', 'B')
        ->assertJsonPath('data.1.is_active', false);

    $this->actingAs($this->contractorUser)
        ->getJson($url)
        ->assertOk()
        ->assertJsonCount(2, 'data');

    $this->actingAs($this->auditor)
        ->getJson($url)
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.level', 'A');

    $this->actingAs($this->otherAuditor)
        ->getJson($url)
        ->assertForbidden();

    $this->actingAs($admin)
        ->getJson('/api/contractors/999999/qualifications')
        ->assertNotFound();
});

it('downloads qualification only for an authorized user after a decision exists', function () {
    $this->actingAs($this->auditor)->postJson(
        "/api/submissions/{$this->submissionId}/decision", finalDecisionQualificationPayload()
    )->assertCreated();
    $this->mock(ReportExporter::class, function ($mock) {
        $mock->shouldReceive('convert')->once()->withArgs(fn ($html, $format) => str_contains($html, 'PT Final Decision Test') && $format === 'pdf')->andReturn('%PDF-1.4 test');
    });
    $this->actingAs($this->otherAuditor)->getJson("/api/submissions/{$this->submissionId}/qualification/download")->assertForbidden();
    $this->actingAs($this->contractorUser)->get("/api/submissions/{$this->submissionId}/qualification/download")
        ->assertOk()->assertHeader('Content-Type', 'application/pdf');
});
