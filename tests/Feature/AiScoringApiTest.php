<?php

use App\Models\DocumentType;
use App\Models\DocumentVersion;
use App\Models\Evaluation;
use App\Models\EvaluationCriterion;
use App\Models\EvaluationTemplate;
use App\Models\JobType;
use App\Models\Submission;
use App\Models\SubmissionDocument;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

beforeEach(function () {
    Storage::fake('local');
    Http::preventStrayRequests();

    config()->set(
        'csms.ai.scoring.endpoint',
        'https://scoring-ai.test/evaluate'
    );
    config()->set(
        'csms.ai.scoring.token',
        'scoring-test-token'
    );
    config()->set(
        'csms.ai.scoring.retry_sleep_ms',
        0
    );

    $this->contractorId = DB::table('contractors')
        ->insertGetId([
            'company_name' => 'PT Scoring Test',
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

    $this->otherAuditor = User::factory()->auditor()->create([
        'is_active' => true,
    ]);

    $this->jobType = JobType::create([
        'name' => 'AI Scoring Job',
        'is_active' => true,
    ]);

    $this->criterionA = EvaluationCriterion::create([
        'name' => 'Kelengkapan HSE Plan',
        'evaluation_type' => 'AI',
        'description' => 'Periksa kelengkapan HSE Plan',
        'is_active' => true,
    ]);

    $this->criterionB = EvaluationCriterion::create([
        'name' => 'Kesesuaian JSA',
        'evaluation_type' => 'AI',
        'description' => 'Periksa kesesuaian JSA',
        'is_active' => true,
    ]);

    $this->template = EvaluationTemplate::create([
        'job_type_id' => $this->jobType->job_type_id,
        'name' => 'Template AI Scoring',
        'version' => 1,
        'is_active' => true,
    ]);

    $this->template->criteria()->attach([
        $this->criterionA->criterion_id => [
            'weight' => 40,
            'sort_order' => 1,
        ],
        $this->criterionB->criterion_id => [
            'weight' => 60,
            'sort_order' => 2,
        ],
    ]);

    $this->submission = Submission::query()->create([
        'submission_no' => 'CSMS-2026-SCORE',
        'contractor_id' => $this->contractorId,
        'job_type_id' => $this->jobType->job_type_id,
        'project_name' => 'AI Scoring Project',
        'status' => 'EVALUATION',
        'current_stage' => 'Evaluasi',
        'submitted_at' => now(),
    ]);

    $this->assignmentId = DB::table(
        'auditor_assignments'
    )->insertGetId([
        'submission_id' => $this->submission->submission_id,
        'auditor_id' => $this->auditor->user_id,
        'assigned_at' => now(),
        'priority' => 'MEDIUM',
        'status' => 'IN_PROGRESS',
        'created_at' => now(),
        'updated_at' => now(),
    ], 'assignment_id');

    $this->documentType = DocumentType::create([
        'name' => 'HSE Plan Scoring',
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

    $this->document = SubmissionDocument::query()->create([
        'submission_id' => $this->submission->submission_id,
        'document_type_id' => $this
            ->documentType
            ->document_type_id,
        'status' => 'VALID',
    ]);

    $path = 'tests/scoring-hse-plan.pdf';

    Storage::disk('local')->put(
        $path,
        "%PDF-1.4\nScoring AI test"
    );

    $this->version = DocumentVersion::query()->create([
        'submission_document_id' => $this
            ->document
            ->submission_document_id,
        'version_no' => 1,
        'file_name' => 'scoring-hse-plan.pdf',
        'file_path' => $path,
        'mime_type' => 'application/pdf',
        'file_size' => Storage::disk('local')->size($path),
        'uploaded_by' => $this->contractorUser->user_id,
        'uploaded_at' => now(),
    ]);

    $this->validAiResponse = fn (
        float $scoreA = 80,
        float $scoreB = 70
    ): array => [
        'success' => true,
        'data' => [
            'confidence' => 0.87,
            'recommendation' => 'Layak dengan catatan',
            'model_name' => 'claude',
            'model_version' => 'prompt-v3',
            'details' => [
                [
                    'criterion_id' => $this
                        ->criterionA
                        ->criterion_id,
                    'score' => $scoreA,
                    'note' => 'HSE Plan lengkap',
                    'risk_flag' => null,
                ],
                [
                    'criterion_id' => $this
                        ->criterionB
                        ->criterion_id,
                    'score' => $scoreB,
                    'note' => 'JSA perlu perhatian',
                    'risk_flag' => 'MEDIUM',
                ],
            ],
        ],
    ];
});

it('creates an AI scoring draft from private PDFs', function () {
    Http::fake([
        'https://scoring-ai.test/evaluate' => Http::response(
            ($this->validAiResponse)(),
            200
        ),
    ]);

    $response = $this
        ->actingAs($this->auditor)
        ->postJson(
            "/api/submissions/{$this->submission->submission_id}/evaluations/ai"
        );

    $response
        ->assertCreated()
        ->assertJsonPath('success', true)
        ->assertJsonPath(
            'message',
            'Rekomendasi auto-scoring berhasil dibuat'
        )
        ->assertJsonPath(
            'data.template_id',
            $this->template->template_id
        )
        ->assertJsonPath('data.type', 'AI')
        ->assertJsonPath('data.status', 'DRAFT')
        ->assertJsonPath('data.score', 74)
        ->assertJsonPath('data.confidence', 0.87)
        ->assertJsonCount(2, 'data.details')
        ->assertJsonMissingPath('data.raw_response');

    $evaluationId = $response->json(
        'data.evaluation_id'
    );

    $this->assertDatabaseHas('evaluations', [
        'evaluation_id' => $evaluationId,
        'submission_id' => $this->submission->submission_id,
        'template_id' => $this->template->template_id,
        'assignment_id' => $this->assignmentId,
        'type' => 'AI',
        'status' => 'DRAFT',
        'score' => 74,
        'model_name' => 'claude',
        'model_version' => 'prompt-v3',
    ]);

    $this->assertDatabaseCount('evaluation_details', 2);

    $this->assertDatabaseHas('audit_logs', [
        'user_id' => $this->auditor->user_id,
        'submission_id' => $this->submission->submission_id,
        'action' => 'AI_SCORING',
        'entity_type' => 'evaluation',
        'entity_id' => $evaluationId,
    ]);

    Http::assertSent(function (Request $request): bool {
        return $request->hasHeader('X-AI-Service-Secret', 'scoring-test-token')
            && $request->isJson()
            && array_keys($request->data()) === ['submission_id', 'template_id', 'criteria', 'documents']
            && $request['documents'][0]['document_id'] === $this->document->submission_document_id
            && $request['documents'][0]['document_type'] === $this->documentType->name
            && $request['documents'][0]['file_name'] === 'scoring-hse-plan.pdf'
            && base64_decode($request['documents'][0]['content_base64'], true)
                === Storage::disk('local')->get($this->version->file_path);
    });
});

it('enforces assignment role and evaluation lifecycle', function () {
    $url = "/api/submissions/{$this->submission->submission_id}/evaluations/ai";

    $this->actingAs($this->contractorUser)
        ->postJson($url)
        ->assertForbidden();

    $this->actingAs($this->otherAuditor)
        ->postJson($url)
        ->assertForbidden();

    $this->submission->update([
        'status' => 'DOCUMENT_REVIEW',
    ]);

    $this->actingAs($this->contractorUser)
        ->postJson($url)
        ->assertForbidden();

    $this->actingAs($this->otherAuditor)
        ->postJson($url)
        ->assertForbidden();

    $this->actingAs($this->admin)
        ->postJson($url)
        ->assertConflict()
        ->assertJsonPath(
            'message',
            'Pengajuan tidak berada pada tahap evaluasi'
        );

    Http::assertNothingSent();

    $this->assertDatabaseCount('evaluations', 0);
});

it('returns bad gateway for an invalid AI response', function () {
    Http::fake([
        'https://scoring-ai.test/evaluate' => Http::response([
            'data' => [
                'confidence' => 0.9,
                'model_name' => 'claude',
                'model_version' => 'broken',
                'details' => [
                    [
                        'criterion_id' => $this
                            ->criterionA
                            ->criterion_id,
                        'score' => 80,
                    ],
                ],
            ],
        ]),
    ]);

    $this
        ->actingAs($this->auditor)
        ->postJson(
            "/api/submissions/{$this->submission->submission_id}/evaluations/ai"
        )
        ->assertStatus(502)
        ->assertJsonPath(
            'message',
            'Respons layanan auto-scoring tidak valid'
        );

    $this->assertDatabaseCount('evaluations', 0);
    $this->assertDatabaseCount('evaluation_details', 0);
});

it('allows an admin to select an explicit active template', function () {
    Http::fake([
        'https://scoring-ai.test/evaluate' => Http::response(
            ($this->validAiResponse)(),
            200
        ),
    ]);

    $this
        ->actingAs($this->admin)
        ->postJson(
            "/api/submissions/{$this->submission->submission_id}/evaluations/ai",
            [
                'template_id' => $this
                    ->template
                    ->template_id,
            ]
        )
        ->assertCreated()
        ->assertJsonPath(
            'data.template_id',
            $this->template->template_id
        )
        ->assertJsonPath('data.score', 74);

    $this->assertDatabaseHas('evaluations', [
        'submission_id' => $this->submission->submission_id,
        'type' => 'AI',
        'status' => 'DRAFT',
    ]);

    Http::assertSentCount(1);
});

it('replaces an existing AI draft when scoring is regenerated', function () {
    Http::fakeSequence()
        ->push(($this->validAiResponse)(80, 70), 200)
        ->push(($this->validAiResponse)(50, 50), 200);

    $url = "/api/submissions/{$this->submission->submission_id}/evaluations/ai";

    $firstResponse = $this
        ->actingAs($this->auditor)
        ->postJson($url)
        ->assertCreated()
        ->assertJsonPath('data.score', 74);

    $secondResponse = $this
        ->actingAs($this->auditor)
        ->postJson($url)
        ->assertCreated()
        ->assertJsonPath('data.score', 50);

    expect(
        $secondResponse->json('data.evaluation_id')
    )->toBe(
        $firstResponse->json('data.evaluation_id')
    );

    $this->assertDatabaseCount('evaluations', 1);
    $this->assertDatabaseCount('evaluation_details', 2);

    $this->assertDatabaseHas('evaluations', [
        'evaluation_id' => $firstResponse->json(
            'data.evaluation_id'
        ),
        'score' => 50,
        'status' => 'DRAFT',
    ]);

    Http::assertSentCount(2);
});

it('rejects regeneration after the AI evaluation is completed', function () {
    Evaluation::query()->create([
        'submission_id' => $this->submission->submission_id,
        'assignment_id' => $this->assignmentId,
        'template_id' => $this->template->template_id,
        'evaluator_id' => null,
        'type' => 'AI',
        'status' => 'COMPLETED',
        'score' => 74,
        'confidence' => 0.87,
        'recommendation' => 'Sudah disetujui',
        'model_name' => 'claude',
        'model_version' => 'prompt-v3',
        'inference_duration_sec' => 1.2,
        'evaluated_at' => now(),
    ]);

    $this
        ->actingAs($this->auditor)
        ->postJson(
            "/api/submissions/{$this->submission->submission_id}/evaluations/ai"
        )
        ->assertConflict()
        ->assertJsonPath(
            'message',
            'Evaluasi AI yang sudah selesai tidak dapat dibuat ulang'
        );

    Http::assertNothingSent();

    $this->assertDatabaseCount('evaluations', 1);
});

it('retries a scoring server failure before succeeding', function () {
    Http::fakeSequence()
        ->push(['message' => 'temporary failure'], 500)
        ->push(($this->validAiResponse)(), 200);

    $this->actingAs($this->auditor)
        ->postJson(
            "/api/submissions/{$this->submission->submission_id}/evaluations/ai"
        )
        ->assertCreated()
        ->assertJsonPath('data.status', 'DRAFT');

    Http::assertSentCount(2);
});

it('does not retry an ordinary scoring client error', function () {
    Http::fake([
        'https://scoring-ai.test/evaluate' => Http::response(
            ['message' => 'invalid input'],
            422
        ),
    ]);

    $this->actingAs($this->auditor)
        ->postJson(
            "/api/submissions/{$this->submission->submission_id}/evaluations/ai"
        )
        ->assertStatus(502)
        ->assertJsonPath(
            'message',
            'Gagal menghubungi layanan auto-scoring'
        );

    Http::assertSentCount(1);

    $this->assertDatabaseCount('evaluations', 0);
});

it('accepts the native scoring service response', function () {
    $legacy = ($this->validAiResponse)()['data'];
    $response = [
        'result' => array_intersect_key($legacy, array_flip(['confidence', 'recommendation', 'details'])),
        'raw_response' => ['skipped_documents' => []],
        'model_name' => $legacy['model_name'],
        'model_version' => $legacy['model_version'],
        'inference_duration_sec' => 1.25,
        'score' => 74,
        'recommendation_level' => 'MEDIUM',
    ];
    Http::fake(['*' => Http::response($response)]);

    $this->actingAs($this->auditor)
        ->postJson("/api/submissions/{$this->submission->submission_id}/evaluations/ai")
        ->assertCreated()
        ->assertJsonPath('data.confidence', 0.87)
        ->assertJsonCount(2, 'data.details');

    $this->assertDatabaseHas('evaluations', [
        'submission_id' => $this->submission->submission_id,
        'score' => 74,
        'status' => 'DRAFT',
    ]);
});

it('rejects a malformed native result without saving an evaluation', function () {
    $legacy = ($this->validAiResponse)()['data'];
    Http::fake(['*' => Http::response([
        'result' => 'invalid',
        'model_name' => $legacy['model_name'],
        'model_version' => $legacy['model_version'],
    ])]);

    $this->actingAs($this->auditor)
        ->postJson("/api/submissions/{$this->submission->submission_id}/evaluations/ai")
        ->assertStatus(502);

    $this->assertDatabaseCount('evaluations', 0);
});

it('does not send documents larger than the AI service limit', function () {
    Storage::disk('local')->put($this->version->file_path, str_repeat('x', 20 * 1024 * 1024 + 1));

    $this->actingAs($this->auditor)
        ->postJson("/api/submissions/{$this->submission->submission_id}/evaluations/ai")
        ->assertStatus(502);

    Http::assertNothingSent();
    $this->assertDatabaseCount('evaluations', 0);
});

it('requires authentication before sending PDFs', function () {
    $this->postJson("/api/submissions/{$this->submission->submission_id}/evaluations/ai")
        ->assertUnauthorized();
    Http::assertNothingSent();
});

it('rejects client supplied scoring data', function (string $field, mixed $value) {
    $this->actingAs($this->auditor)
        ->postJson("/api/submissions/{$this->submission->submission_id}/evaluations/ai", [$field => $value])
        ->assertUnprocessable();
    Http::assertNothingSent();
})->with([
    'document text' => ['documents', [['name' => 'Injected', 'content' => 'Unverified']]],
    'score' => ['score', 100],
    'details' => ['details', [['criterion_id' => 1, 'score' => 100]]],
    'status' => ['status', 'COMPLETED'],
    'unknown template' => ['template_id', 999],
]);

it('rejects invalid template weights before calling AI', function () {
    $this->template->criteria()->updateExistingPivot($this->criterionA->criterion_id, ['weight' => 10]);
    $this->actingAs($this->auditor)
        ->postJson("/api/submissions/{$this->submission->submission_id}/evaluations/ai")
        ->assertUnprocessable();
    Http::assertNothingSent();
});

it('rejects concurrent scoring for the same submission', function () {
    $lock = Cache::lock('ai-scoring:submission:'.$this->submission->submission_id, 90);
    expect($lock->get())->toBeTrue();
    try {
        $this->actingAs($this->auditor)
            ->postJson("/api/submissions/{$this->submission->submission_id}/evaluations/ai")
            ->assertConflict();
        Http::assertNothingSent();
    } finally {
        $lock->release();
    }
});

it('releases the scoring lock after a connection failure', function () {
    config(['csms.ai.scoring.retry_attempts' => 1]);
    Http::fake(['*' => Http::sequence()->pushFailedConnection()->push(($this->validAiResponse)())]);
    $url = "/api/submissions/{$this->submission->submission_id}/evaluations/ai";
    $this->actingAs($this->auditor)->postJson($url)->assertStatus(502);
    $this->assertDatabaseCount('evaluations', 0);
    $this->postJson($url)->assertCreated();
    Http::assertSentCount(2);
});

it('does not save results when assignment or stage changes during inference', function (string $change) {
    Http::fake(['*' => function () use ($change) {
        if ($change === 'assignment') {
            DB::table('auditor_assignments')->where('assignment_id', $this->assignmentId)->update(['status' => 'CANCELLED']);
        } else {
            $this->submission->update(['status' => 'FINAL_REVIEW']);
        }

        return Http::response(($this->validAiResponse)());
    }]);
    $this->actingAs($this->auditor)
        ->postJson("/api/submissions/{$this->submission->submission_id}/evaluations/ai")
        ->assertConflict();
    $this->assertDatabaseCount('evaluations', 0);
    $this->assertDatabaseCount('evaluation_details', 0);
    Http::assertSentCount(1);
})->with(['assignment', 'stage']);

it('rejects invalid results without saving partial data', function (string $field, mixed $value) {
    $response = ($this->validAiResponse)();
    data_set($response['data'], $field, $value);
    Http::fake(['*' => Http::response($response)]);
    $this->actingAs($this->auditor)
        ->postJson("/api/submissions/{$this->submission->submission_id}/evaluations/ai")
        ->assertStatus(502);
    $this->assertDatabaseCount('evaluations', 0);
    $this->assertDatabaseCount('evaluation_details', 0);
})->with([
    'missing model' => ['model_name', null],
    'empty criteria' => ['details', []],
    'unknown criterion' => ['details.0.criterion_id', 999],
    'duplicate criterion' => ['details.1.criterion_id', 1],
    'nonnumeric score' => ['details.0.score', 'invalid'],
    'score above range' => ['details.0.score', 101],
    'negative score' => ['details.0.score', -1],
    'invalid confidence' => ['confidence', 1.1],
    'invalid note' => ['details.0.note', ['unexpected']],
    'oversized risk flag' => ['details.0.risk_flag', str_repeat('x', 21)],
]);

it('rejects redirects and invalid JSON without exposing the upstream body', function (int $status, string $body) {
    Http::fake(['*' => Http::response($body, $status)]);
    $this->actingAs($this->auditor)
        ->postJson("/api/submissions/{$this->submission->submission_id}/evaluations/ai")
        ->assertStatus(502)->assertDontSee('upstream-secret');
    $this->assertDatabaseCount('evaluations', 0);
})->with([
    'redirect' => [302, 'upstream-secret'],
    'malformed JSON' => [200, '{upstream-secret'],
    'scalar JSON' => [200, '"upstream-secret"'],
]);

it('preserves the existing draft when regeneration fails upstream', function () {
    config(['csms.ai.scoring.retry_attempts' => 1]);
    Http::fake(['*' => Http::sequence()->push(($this->validAiResponse)())->push('upstream-secret', 500)]);
    $url = "/api/submissions/{$this->submission->submission_id}/evaluations/ai";
    $id = $this->actingAs($this->auditor)->postJson($url)->assertCreated()->json('data.evaluation_id');

    $this->postJson($url)->assertStatus(502)->assertDontSee('upstream-secret');
    $this->assertDatabaseHas('evaluations', ['evaluation_id' => $id, 'score' => 74, 'status' => 'DRAFT']);
    $this->assertDatabaseCount('evaluations', 1);
    $this->assertDatabaseCount('evaluation_details', 2);
    Http::assertSentCount(2);
});
