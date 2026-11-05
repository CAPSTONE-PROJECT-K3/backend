<?php

use App\Models\EvaluationTemplate;
use App\Models\JobType;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->admin = User::factory()->admin()->create();
    $this->auditor = User::factory()->auditor()->create();

    $this->contractorId = DB::table('contractors')
        ->insertGetId([
            'company_name' => 'PT Audit Utama',
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ], 'contractor_id');

    $this->otherContractorId = DB::table('contractors')
        ->insertGetId([
            'company_name' => 'PT Audit Kedua',
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ], 'contractor_id');

    $this->contractorUser = User::factory()->create([
        'contractor_id' => $this->contractorId,
    ]);

    $job = JobType::create([
        'name' => 'Audit Scoring Job',
        'is_active' => true,
    ]);

    $this->template = EvaluationTemplate::create([
        'job_type_id' => $job->job_type_id,
        'name' => 'Audit Scoring Template',
        'version' => 1,
        'is_active' => true,
    ]);

    $this->submissionId = DB::table('submissions')
        ->insertGetId([
            'submission_no' => 'AUDIT-001',
            'contractor_id' => $this->contractorId,
            'job_type_id' => $job->job_type_id,
            'status' => 'EVALUATION',
            'submitted_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ], 'submission_id');

    $this->otherSubmissionId = DB::table('submissions')
        ->insertGetId([
            'submission_no' => 'AUDIT-002',
            'contractor_id' => $this->otherContractorId,
            'job_type_id' => $job->job_type_id,
            'status' => 'EVALUATION',
            'submitted_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ], 'submission_id');
});

function insertModule14AuditLog(
    object $test,
    array $attributes = []
): int {
    return DB::table('audit_logs')->insertGetId(
        array_merge([
            'user_id' => $test->admin->user_id,
            'submission_id' => $test->submissionId,
            'action' => 'LOGIN',
            'entity_type' => 'user',
            'entity_id' => $test->admin->user_id,
            'description' => 'Audit test',
            'created_at' => CarbonImmutable::parse(
                '2026-05-01T09:00:00Z'
            ),
        ], $attributes),
        'log_id'
    );
}

it('protects all audit endpoints for admin only', function () {
    $paths = [
        '/api/audit-logs',
        '/api/audit/scoring',
        '/api/audit/scoring/agreement-rate',
    ];

    foreach ($paths as $path) {
        $this->getJson($path)->assertUnauthorized();
    }

    foreach ($paths as $path) {
        $this->actingAs($this->auditor)
            ->getJson($path)
            ->assertForbidden();
    }

    foreach ($paths as $path) {
        $this->actingAs($this->contractorUser)
            ->getJson($path)
            ->assertForbidden();
    }

    foreach ($paths as $path) {
        $this->actingAs($this->admin)
            ->getJson($path)
            ->assertOk();
    }
});

it('validates audit endpoint query parameters', function () {
    $invalidPaths = [
        '/api/audit-logs?user_id=999999',
        '/api/audit-logs?submission_id=999999',
        '/api/audit-logs?date_from=05-01-2026',
        '/api/audit-logs?date_from=2026-05-31&date_to=2026-05-01',
        '/api/audit-logs?page=0',
        '/api/audit-logs?limit=101',

        '/api/audit/scoring?type=ROBOT',
        '/api/audit/scoring?status=FAILED',
        '/api/audit/scoring?contractor_id=999999',
        '/api/audit/scoring?date_from=2026-06-01&date_to=2026-05-01',
        '/api/audit/scoring?limit=101',

        '/api/audit/scoring/agreement-rate?tolerance=-1',
        '/api/audit/scoring/agreement-rate?tolerance=101',
        '/api/audit/scoring/agreement-rate?tolerance=invalid',
        '/api/audit/scoring/agreement-rate?date_from=invalid',
        '/api/audit/scoring/agreement-rate?date_from=2026-06-01&date_to=2026-05-01',
    ];

    $this->actingAs($this->admin);

    foreach ($invalidPaths as $path) {
        $this->getJson($path)
            ->assertUnprocessable();
    }
});

it('returns audit logs in stable descending order with pagination', function () {
    $olderId = insertModule14AuditLog($this, [
        'created_at' => CarbonImmutable::parse(
            '2026-05-01T09:00:00Z'
        ),
    ]);

    $newerId = insertModule14AuditLog($this, [
        'user_id' => $this->auditor->user_id,
        'action' => 'AI_SCORING',
        'entity_type' => 'evaluation',
        'entity_id' => 10,
        'created_at' => CarbonImmutable::parse(
            '2026-05-03T10:00:00Z'
        ),
    ]);

    $newestId = insertModule14AuditLog($this, [
        'action' => 'APPROVE_AI_SCORING',
        'entity_type' => 'evaluation',
        'entity_id' => 11,
        'created_at' => CarbonImmutable::parse(
            '2026-05-03T10:00:00Z'
        ),
    ]);

    $this->actingAs($this->admin)
        ->getJson('/api/audit-logs?limit=2&page=1')
        ->assertOk()
        ->assertJsonCount(2, 'data')
        ->assertJsonPath('data.0.log_id', $newestId)
        ->assertJsonPath('data.1.log_id', $newerId)
        ->assertJsonPath(
            'data.0.user.user_id',
            $this->admin->user_id
        )
        ->assertJsonPath(
            'data.0.created_at',
            '2026-05-03T10:00:00Z'
        )
        ->assertJsonPath('meta.page', 1)
        ->assertJsonPath('meta.limit', 2)
        ->assertJsonPath('meta.total', 3)
        ->assertJsonPath('meta.total_pages', 2);

    $this->getJson('/api/audit-logs?limit=2&page=2')
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.log_id', $olderId);

    $this->assertDatabaseCount('audit_logs', 3);
});

it('filters audit logs including one-sided UTC date ranges', function () {
    insertModule14AuditLog($this, [
        'action' => 'LOGIN',
        'entity_type' => 'user',
        'created_at' => CarbonImmutable::parse(
            '2026-05-01T00:00:00Z'
        ),
    ]);

    $targetId = insertModule14AuditLog($this, [
        'user_id' => $this->auditor->user_id,
        'action' => 'APPROVE_AI_SCORING',
        'entity_type' => 'evaluation',
        'entity_id' => 20,
        'created_at' => CarbonImmutable::parse(
            '2026-05-31T23:59:59Z'
        ),
    ]);

    insertModule14AuditLog($this, [
        'user_id' => $this->auditor->user_id,
        'submission_id' => $this->otherSubmissionId,
        'action' => 'APPROVE_AI_SCORING',
        'entity_type' => 'evaluation',
        'entity_id' => 21,
        'created_at' => CarbonImmutable::parse(
            '2026-06-01T00:00:00Z'
        ),
    ]);

    $query = http_build_query([
        'user_id' => $this->auditor->user_id,
        'submission_id' => $this->submissionId,
        'action' => 'APPROVE_AI_SCORING',
        'entity_type' => 'evaluation',
        'date_from' => '2026-05-01',
        'date_to' => '2026-05-31',
    ]);

    $this->actingAs($this->admin)
        ->getJson("/api/audit-logs?{$query}")
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.log_id', $targetId);

    $this->getJson(
        '/api/audit-logs?date_to=2026-05-31'
    )
        ->assertOk()
        ->assertJsonCount(2, 'data');

    $this->getJson(
        '/api/audit-logs?date_from=2026-06-01'
    )
        ->assertOk()
        ->assertJsonCount(1, 'data');

    $this->assertDatabaseCount('audit_logs', 3);
});

it('creates the indexes required by module 14 queries', function () {
    $indexes = [
        [
            'audit_logs',
            'audit_logs_created_at_log_id_index',
        ],
        [
            'audit_logs',
            'audit_logs_user_id_created_at_index',
        ],
        [
            'audit_logs',
            'audit_logs_submission_id_created_at_index',
        ],
        [
            'audit_logs',
            'audit_logs_action_created_at_index',
        ],
        [
            'audit_logs',
            'audit_logs_entity_type_created_at_index',
        ],
        [
            'evaluations',
            'evaluations_type_status_evaluated_at_submission_id_index',
        ],
        [
            'submissions',
            'submissions_contractor_id_submission_id_index',
        ],
    ];

    foreach ($indexes as [$table, $index]) {
        expect(Schema::hasIndex($table, $index))
            ->toBeTrue();
    }
});

function insertModule14Evaluation(
    object $test,
    int $submissionId,
    string $type,
    array $attributes = []
): int {
    return DB::table('evaluations')->insertGetId(
        array_merge([
            'submission_id' => $submissionId,
            'assignment_id' => null,
            'template_id' => $test->template->template_id,
            'evaluator_id' => $type === 'HUMAN'
                ? $test->auditor->user_id
                : null,
            'type' => $type,
            'status' => 'COMPLETED',
            'score' => 80,
            'confidence' => $type === 'AI'
                ? 0.87
                : null,
            'recommendation' => null,
            'raw_response' => $type === 'AI'
                ? json_encode(['secret' => 'not exposed'])
                : null,
            'model_name' => $type === 'AI'
                ? 'test-model'
                : null,
            'model_version' => $type === 'AI'
                ? 'prompt-v1'
                : null,
            'inference_duration_sec' => $type === 'AI'
                ? 1.84
                : null,
            'evaluated_at' => CarbonImmutable::parse(
                '2026-05-03T09:00:00Z'
            ),
            'created_at' => now(),
            'updated_at' => now(),
        ], $attributes),
        'evaluation_id'
    );
}

function createModule14Submission(
    object $test,
    string $submissionNo
): int {
    return DB::table('submissions')->insertGetId([
        'submission_no' => $submissionNo,
        'contractor_id' => $test->contractorId,
        'job_type_id' => $test->template->job_type_id,
        'status' => 'EVALUATION',
        'submitted_at' => now(),
        'created_at' => now(),
        'updated_at' => now(),
    ], 'submission_id');
}

it('lists scoring history with evaluator privacy and stable ordering', function () {
    $aiId = insertModule14Evaluation(
        $this,
        $this->submissionId,
        'AI',
        [
            'evaluator_id' => $this->admin->user_id,
            'score' => 82,
            'evaluated_at' => CarbonImmutable::parse(
                '2026-05-03T09:00:00Z'
            ),
        ]
    );

    $humanId = insertModule14Evaluation(
        $this,
        $this->submissionId,
        'HUMAN',
        [
            'score' => 78,
            'evaluated_at' => CarbonImmutable::parse(
                '2026-05-04T09:00:00Z'
            ),
        ]
    );

    $draftId = insertModule14Evaluation(
        $this,
        $this->otherSubmissionId,
        'AI',
        [
            'status' => 'DRAFT',
            'score' => 70,
            'evaluated_at' => null,
        ]
    );

    $this->actingAs($this->admin)
        ->getJson('/api/audit/scoring')
        ->assertOk()
        ->assertJsonCount(3, 'data')
        ->assertJsonPath(
            'data.0.evaluation_id',
            $humanId
        )
        ->assertJsonPath(
            'data.0.evaluator.user_id',
            $this->auditor->user_id
        )
        ->assertJsonPath('data.0.score', 78)
        ->assertJsonPath(
            'data.0.evaluated_at',
            '2026-05-04T09:00:00Z'
        )
        ->assertJsonPath(
            'data.1.evaluation_id',
            $aiId
        )
        ->assertJsonPath('data.1.evaluator', null)
        ->assertJsonPath('data.1.confidence', 0.87)
        ->assertJsonPath(
            'data.1.inference_duration_sec',
            1.84
        )
        ->assertJsonPath(
            'data.2.evaluation_id',
            $draftId
        )
        ->assertJsonPath('data.2.evaluated_at', null)
        ->assertJsonMissingPath('data.0.raw_response')
        ->assertJsonMissingPath('data.1.raw_response')
        ->assertJsonMissingPath('data.2.raw_response')
        ->assertJsonPath('meta.page', 1)
        ->assertJsonPath('meta.limit', 10)
        ->assertJsonPath('meta.total', 3);

    $this->assertDatabaseCount('audit_logs', 0);
});

it('filters scoring history by type status contractor and UTC dates', function () {
    $targetId = insertModule14Evaluation(
        $this,
        $this->submissionId,
        'AI',
        [
            'score' => 82,
            'evaluated_at' => CarbonImmutable::parse(
                '2026-05-03T23:59:59Z'
            ),
        ]
    );

    insertModule14Evaluation(
        $this,
        $this->submissionId,
        'HUMAN',
        [
            'score' => 78,
            'evaluated_at' => CarbonImmutable::parse(
                '2026-05-04T00:00:00Z'
            ),
        ]
    );

    insertModule14Evaluation(
        $this,
        $this->otherSubmissionId,
        'AI',
        [
            'status' => 'DRAFT',
            'evaluated_at' => null,
        ]
    );

    $query = http_build_query([
        'type' => 'AI',
        'status' => 'COMPLETED',
        'contractor_id' => $this->contractorId,
        'date_from' => '2026-05-03',
        'date_to' => '2026-05-03',
    ]);

    $this->actingAs($this->admin)
        ->getJson("/api/audit/scoring?{$query}")
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath(
            'data.0.evaluation_id',
            $targetId
        );

    $this->getJson(
        '/api/audit/scoring?type=HUMAN'
    )
        ->assertOk()
        ->assertJsonCount(1, 'data');

    $this->getJson(
        '/api/audit/scoring?status=DRAFT'
    )
        ->assertOk()
        ->assertJsonCount(1, 'data');

    $this->getJson(
        "/api/audit/scoring?contractor_id={$this->otherContractorId}"
    )
        ->assertOk()
        ->assertJsonCount(1, 'data');

    $this->getJson(
        '/api/audit/scoring?date_to=2026-05-03'
    )
        ->assertOk()
        ->assertJsonCount(1, 'data');

    $this->getJson(
        '/api/audit/scoring?date_from=2026-05-04'
    )
        ->assertOk()
        ->assertJsonCount(1, 'data');

    $this->assertDatabaseCount('audit_logs', 0);
});

it('calculates agreement rate and groups results by model version', function () {
    insertModule14Evaluation(
        $this,
        $this->submissionId,
        'AI',
        [
            'score' => 82,
            'model_version' => 'prompt-v1',
            'inference_duration_sec' => 1.8,
            'evaluated_at' => CarbonImmutable::parse(
                '2026-05-03T09:00:00Z'
            ),
        ]
    );

    insertModule14Evaluation(
        $this,
        $this->submissionId,
        'HUMAN',
        [
            'score' => 78,
            'evaluated_at' => CarbonImmutable::parse(
                '2026-05-04T09:00:00Z'
            ),
        ]
    );

    insertModule14Evaluation(
        $this,
        $this->otherSubmissionId,
        'AI',
        [
            'score' => 60,
            'model_version' => 'prompt-v2',
            'inference_duration_sec' => 2.2,
            'evaluated_at' => CarbonImmutable::parse(
                '2026-05-05T09:00:00Z'
            ),
        ]
    );

    insertModule14Evaluation(
        $this,
        $this->otherSubmissionId,
        'HUMAN',
        [
            'score' => 75,
            'evaluated_at' => CarbonImmutable::parse(
                '2026-05-06T09:00:00Z'
            ),
        ]
    );

    $this->actingAs($this->admin)
        ->getJson('/api/audit/scoring/agreement-rate')
        ->assertOk()
        ->assertJsonPath('data.period.date_from', null)
        ->assertJsonPath('data.period.date_to', null)
        ->assertJsonPath('data.tolerance', 10)
        ->assertJsonPath('data.total_compared', 2)
        ->assertJsonPath('data.agreed', 1)
        ->assertJsonPath('data.agreement_rate', 50)
        ->assertJsonPath(
            'data.mean_absolute_difference',
            9.5
        )
        ->assertJsonPath(
            'data.average_inference_duration_sec',
            2
        )
        ->assertJsonPath(
            'data.by_model_version.0.model_version',
            'prompt-v1'
        )
        ->assertJsonPath(
            'data.by_model_version.0.total_compared',
            1
        )
        ->assertJsonPath(
            'data.by_model_version.0.agreement_rate',
            100
        )
        ->assertJsonPath(
            'data.by_model_version.1.model_version',
            'prompt-v2'
        )
        ->assertJsonPath(
            'data.by_model_version.1.total_compared',
            1
        )
        ->assertJsonPath(
            'data.by_model_version.1.agreement_rate',
            0
        );

    $this->assertDatabaseCount('audit_logs', 0);
});

it('uses inclusive tolerance and the latest evaluation time as pair date', function () {
    insertModule14Evaluation(
        $this,
        $this->submissionId,
        'AI',
        [
            'score' => 60,
            'model_version' => null,
            'evaluated_at' => CarbonImmutable::parse(
                '2026-05-31T23:59:59Z'
            ),
        ]
    );

    insertModule14Evaluation(
        $this,
        $this->submissionId,
        'HUMAN',
        [
            'score' => 75,
            'evaluated_at' => CarbonImmutable::parse(
                '2026-06-01T00:00:00Z'
            ),
        ]
    );

    $this->actingAs($this->admin)
        ->getJson(
            '/api/audit/scoring/agreement-rate'
            .'?tolerance=15'
            .'&date_from=2026-06-01'
            .'&date_to=2026-06-01'
        )
        ->assertOk()
        ->assertJsonPath('data.period.date_from', '2026-06-01')
        ->assertJsonPath('data.period.date_to', '2026-06-01')
        ->assertJsonPath('data.tolerance', 15)
        ->assertJsonPath('data.total_compared', 1)
        ->assertJsonPath('data.agreed', 1)
        ->assertJsonPath('data.agreement_rate', 100)
        ->assertJsonPath(
            'data.mean_absolute_difference',
            15
        )
        ->assertJsonPath(
            'data.by_model_version.0.model_version',
            null
        )
        ->assertJsonPath(
            'data.by_model_version.0.agreement_rate',
            100
        );

    $this->getJson(
        '/api/audit/scoring/agreement-rate'
        .'?date_to=2026-05-31'
    )
        ->assertOk()
        ->assertJsonPath('data.period.date_from', null)
        ->assertJsonPath('data.period.date_to', '2026-05-31')
        ->assertJsonPath('data.total_compared', 0)
        ->assertJsonPath('data.agreed', 0)
        ->assertJsonPath('data.agreement_rate', 0)
        ->assertJsonPath(
            'data.mean_absolute_difference',
            null
        )
        ->assertJsonPath(
            'data.average_inference_duration_sec',
            null
        )
        ->assertJsonCount(0, 'data.by_model_version');

    $this->assertDatabaseCount('audit_logs', 0);
});

it('excludes incomplete draft and null score pairs from agreement', function () {
    insertModule14Evaluation(
        $this,
        $this->submissionId,
        'AI',
        ['score' => 90]
    );

    insertModule14Evaluation(
        $this,
        $this->submissionId,
        'HUMAN',
        [
            'status' => 'DRAFT',
            'score' => 90,
        ]
    );

    insertModule14Evaluation(
        $this,
        $this->otherSubmissionId,
        'AI',
        ['score' => null]
    );

    insertModule14Evaluation(
        $this,
        $this->otherSubmissionId,
        'HUMAN',
        ['score' => 70]
    );

    $incompleteSubmissionId = createModule14Submission(
        $this,
        'AUDIT-INCOMPLETE-001'
    );

    insertModule14Evaluation(
        $this,
        $incompleteSubmissionId,
        'AI',
        ['score' => 85]
    );

    $validSubmissionId = createModule14Submission(
        $this,
        'AUDIT-VALID-001'
    );

    insertModule14Evaluation(
        $this,
        $validSubmissionId,
        'AI',
        [
            'score' => 83,
            'model_version' => 'valid-model',
            'inference_duration_sec' => 1.2,
        ]
    );

    insertModule14Evaluation(
        $this,
        $validSubmissionId,
        'HUMAN',
        ['score' => 80]
    );

    $this->actingAs($this->admin)
        ->getJson('/api/audit/scoring/agreement-rate')
        ->assertOk()
        ->assertJsonPath('data.total_compared', 1)
        ->assertJsonPath('data.agreed', 1)
        ->assertJsonPath('data.agreement_rate', 100)
        ->assertJsonPath(
            'data.mean_absolute_difference',
            3
        )
        ->assertJsonPath(
            'data.average_inference_duration_sec',
            1.2
        )
        ->assertJsonCount(1, 'data.by_model_version')
        ->assertJsonPath(
            'data.by_model_version.0.model_version',
            'valid-model'
        );

    $this->assertDatabaseCount('audit_logs', 0);
});
