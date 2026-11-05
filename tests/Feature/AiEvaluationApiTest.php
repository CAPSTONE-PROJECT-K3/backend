<?php

use App\Models\Evaluation;
use App\Models\EvaluationCriterion;
use App\Models\EvaluationTemplate;
use App\Models\JobType;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

uses(RefreshDatabase::class);

beforeEach(function () {
    config(['services.llm' => [
        'scoring_url' => 'https://llm.test/score',
        'api_token' => 'server-secret',
        'timeout' => 60,
    ]]);
    Http::preventStrayRequests();

    $this->auditor = User::factory()->auditor()->create();
    $job = JobType::create(['name' => 'Scoring job', 'is_active' => true]);
    $this->template = EvaluationTemplate::create([
        'name' => 'Scoring template', 'job_type_id' => $job->job_type_id, 'version' => 1, 'is_active' => true,
    ]);
    $criteria = collect(['Kebijakan K3', 'Pelatihan K3'])->map(fn (string $name) => EvaluationCriterion::create([
        'name' => $name, 'description' => 'Nilai bukti '.$name, 'evaluation_type' => 'AI', 'is_active' => true,
    ]));
    $this->template->criteria()->attach([
        $criteria[0]->criterion_id => ['weight' => 40, 'sort_order' => 1],
        $criteria[1]->criterion_id => ['weight' => 60, 'sort_order' => 2],
    ]);
    DB::table('contractors')->insert(['contractor_id' => 1, 'company_name' => 'Scoring contractor']);
    DB::table('submissions')->insert([
        'submission_id' => 1, 'submission_no' => 'AI-1', 'contractor_id' => 1,
        'job_type_id' => $job->job_type_id, 'status' => 'EVALUATION', 'project_name' => 'Project A',
    ]);
    $this->assignmentId = DB::table('auditor_assignments')->insertGetId([
        'submission_id' => 1, 'auditor_id' => $this->auditor->user_id, 'status' => 'IN_PROGRESS',
    ], 'assignment_id');
    $this->payload = [
        'template_id' => $this->template->template_id,
        'documents' => [['name' => 'Kebijakan K3', 'content' => 'Pelatihan keselamatan dilakukan setiap bulan.']],
    ];
    $this->llmResult = [
        'submission_id' => 1,
        'template_id' => $this->template->template_id,
        'model_name' => 'csms-scorer',
        'model_version' => '1',
        'confidence' => 0.9,
        'recommendation' => 'Verifikasi bukti pelatihan.',
        'details' => [
            ['criterion_id' => $criteria[0]->criterion_id, 'score' => 70, 'note' => 'Bukti tersedia.', 'risk_flag' => 'LOW'],
            ['criterion_id' => $criteria[1]->criterion_id, 'score' => 90],
        ],
    ];
});

it('sends server criteria and documents to the LLM and saves an approvable draft', function () {
    Http::fake(['https://llm.test/score' => Http::response($this->llmResult)]);

    $response = $this->actingAs($this->auditor)->postJson('/api/submissions/1/evaluations/ai', $this->payload);

    $response->assertOk()->assertJsonPath('data.type', 'AI')->assertJsonPath('data.status', 'DRAFT')
        ->assertJsonPath('data.score', 82)->assertJsonPath('data.confidence', 0.9)
        ->assertJsonMissingPath('data.raw_response');
    Http::assertSent(fn (Request $request) => $request->url() === 'https://llm.test/score'
        && $request->method() === 'POST'
        && $request->hasHeader('Authorization', 'Bearer server-secret')
        && $request->hasHeader('Content-Type', 'application/json')
        && $request['submission']['submission_id'] === 1
        && $request['submission']['project_name'] === 'Project A'
        && $request['template']['template_id'] === $this->template->template_id
        && $request['template']['criteria'][0]['weight'] == 40
        && $request['template']['criteria'][1]['weight'] == 60
        && $request['template']['criteria'][0]['description'] === 'Nilai bukti Kebijakan K3'
        && $request['documents'] === $this->payload['documents']);
    Http::assertSentCount(1);
    $evaluation = Evaluation::findOrFail($response->json('data.evaluation_id'));
    expect($evaluation->raw_response)->toBe($this->llmResult);
    $this->assertDatabaseHas('evaluations', [
        'evaluation_id' => $evaluation->evaluation_id, 'assignment_id' => $this->assignmentId,
        'score' => 82, 'model_name' => 'csms-scorer', 'model_version' => '1',
    ]);
    $this->assertDatabaseHas('evaluation_details', [
        'evaluation_id' => $evaluation->evaluation_id,
        'criterion_id' => $this->llmResult['details'][0]['criterion_id'],
        'score' => 70, 'weight' => 40, 'note' => 'Bukti tersedia.', 'risk_flag' => 'LOW',
    ]);
    $this->assertDatabaseCount('evaluation_details', 2);
    $this->assertDatabaseHas('audit_logs', ['action' => 'AI_SCORING', 'user_id' => $this->auditor->user_id]);
    $this->assertDatabaseHas('submissions', ['submission_id' => 1, 'status' => 'EVALUATION']);
    $this->putJson('/api/evaluations/'.$evaluation->evaluation_id.'/approve')
        ->assertOk()->assertJsonPath('data.status', 'COMPLETED');
});

it('returns 401 before contacting the LLM for an anonymous request', function () {
    $this->postJson('/api/submissions/1/evaluations/ai', $this->payload)->assertUnauthorized();

    Http::assertNothingSent();
    $this->assertDatabaseCount('evaluations', 0);
});

it('returns 403 for users without an active assignment', function (string $role) {
    $user = match ($role) {
        'admin' => User::factory()->admin()->create(),
        'auditor' => User::factory()->auditor()->create(),
        'contractor' => User::factory()->create(),
    };

    $this->actingAs($user)->postJson('/api/submissions/1/evaluations/ai', $this->payload)->assertForbidden();

    Http::assertNothingSent();
    $this->assertDatabaseCount('evaluations', 0);
})->with(['contractor', 'admin', 'auditor']);

it('returns 404 for a missing submission', function () {
    $this->actingAs($this->auditor)->postJson('/api/submissions/999/evaluations/ai', $this->payload)->assertNotFound();

    Http::assertNothingSent();
});

it('returns 409 outside the evaluation stage', function () {
    DB::table('submissions')->where('submission_id', 1)->update(['status' => 'DOCUMENT_REVIEW']);

    $this->actingAs($this->auditor)->postJson('/api/submissions/1/evaluations/ai', $this->payload)
        ->assertConflict()->assertJsonPath('message', 'Pengajuan tidak berada pada tahap evaluasi');

    Http::assertNothingSent();
});

it('returns 422 for invalid scoring input', function (array $override) {
    $this->actingAs($this->auditor)->postJson('/api/submissions/1/evaluations/ai', array_replace($this->payload, $override))
        ->assertUnprocessable()->assertJsonPath('message', 'Data tidak valid.');

    Http::assertNothingSent();
    $this->assertDatabaseCount('evaluations', 0);
})->with([
    'missing template' => [['template_id' => null]],
    'unknown template' => [['template_id' => 999]],
    'empty documents' => [['documents' => []]],
    'empty text' => [['documents' => [['name' => 'Document', 'content' => '']]]],
    'oversized text' => [['documents' => [['name' => 'Document', 'content' => str_repeat('x', 100001)]]]],
    'document URL instead of text' => [['documents' => [['name' => 'Document', 'url' => 'https://example.test/private']]]],
    'client score' => [['score' => 100]],
    'client details' => [['details' => [['criterion_id' => 1, 'score' => 100]]]],
    'client status' => [['status' => 'COMPLETED']],
]);

it('returns 422 for an unusable template', function (string $reason) {
    match ($reason) {
        'inactive' => $this->template->update(['is_active' => false]),
        'wrong job' => $this->template->update(['job_type_id' => JobType::create(['name' => 'Other job', 'is_active' => true])->job_type_id]),
        'empty criteria' => $this->template->criteria()->detach(),
        'invalid weights' => DB::table('evaluation_template_criteria')->where('template_id', $this->template->template_id)->update(['weight' => 20]),
    };

    $this->actingAs($this->auditor)->postJson('/api/submissions/1/evaluations/ai', $this->payload)->assertUnprocessable();

    Http::assertNothingSent();
})->with(['inactive', 'wrong job', 'empty criteria', 'invalid weights']);

it('returns 503 when LLM configuration is invalid', function (string $key, mixed $value) {
    config(['services.llm.'.$key => $value]);

    $this->actingAs($this->auditor)->postJson('/api/submissions/1/evaluations/ai', $this->payload)->assertStatus(503);

    Http::assertNothingSent();
})->with([
    'missing URL' => ['scoring_url', null],
    'unsupported URL' => ['scoring_url', 'file:///etc/passwd'],
    'missing token' => ['api_token', ''],
    'unbounded timeout' => ['timeout', 0],
]);

it('returns 502 and saves nothing for invalid LLM results', function (string $field, mixed $value) {
    $result = $this->llmResult;
    data_set($result, $field, $value);
    Http::fake(['https://llm.test/score' => Http::response($result)]);

    $this->actingAs($this->auditor)->postJson('/api/submissions/1/evaluations/ai', $this->payload)
        ->assertStatus(502)->assertJsonPath('message', 'Respons layanan LLM tidak valid');

    Http::assertSentCount(1);
    $this->assertDatabaseCount('evaluations', 0);
    $this->assertDatabaseCount('evaluation_details', 0);
    $this->assertDatabaseCount('audit_logs', 0);
})->with([
    'wrong submission' => ['submission_id', 999],
    'wrong template' => ['template_id', 999],
    'missing model' => ['model_name', null],
    'missing criteria' => ['details', []],
    'unknown criterion' => ['details.0.criterion_id', 999],
    'duplicate criterion' => ['details.1.criterion_id', 1],
    'nonnumeric score' => ['details.0.score', 'invalid'],
    'numeric string score' => ['details.0.score', '80'],
    'score above range' => ['details.0.score', 101],
    'negative score' => ['details.0.score', -1],
    'invalid confidence' => ['confidence', 1.1],
    'invalid note' => ['details.0.note', ['unexpected']],
    'oversized risk flag' => ['details.0.risk_flag', str_repeat('x', 21)],
]);

it('returns 502 for unsuccessful or non-JSON LLM responses without exposing the body', function (int $status, string $body) {
    Http::fake(['https://llm.test/score' => Http::response($body, $status)]);

    $response = $this->actingAs($this->auditor)->postJson('/api/submissions/1/evaluations/ai', $this->payload);

    $response->assertStatus(502)->assertDontSee('upstream-secret');
    Http::assertSentCount(1);
    $this->assertDatabaseCount('evaluations', 0);
})->with([
    'server error' => [500, 'upstream-secret'],
    'auth error' => [401, 'upstream-secret'],
    'rate limited' => [429, 'upstream-secret'],
    'redirect' => [302, 'upstream-secret'],
    'malformed JSON' => [200, '{upstream-secret'],
    'scalar JSON' => [200, '"upstream-secret"'],
]);

it('returns 504 on a failed connection and allows a subsequent request', function () {
    Http::fake(['https://llm.test/score' => Http::sequence()->pushFailedConnection()->push($this->llmResult)]);

    $this->actingAs($this->auditor)->postJson('/api/submissions/1/evaluations/ai', $this->payload)->assertStatus(504);

    $this->assertDatabaseCount('evaluations', 0);
    $this->postJson('/api/submissions/1/evaluations/ai', $this->payload)->assertOk();
    $this->assertDatabaseCount('evaluations', 1);
    Http::assertSentCount(2);
});

it('returns 409 while scoring is already in progress', function () {
    $lock = Cache::lock('ai-scoring:submission:1', 90);
    $lock->get();

    try {
        $this->actingAs($this->auditor)->postJson('/api/submissions/1/evaluations/ai', $this->payload)
            ->assertConflict()->assertJsonPath('message', 'Auto-scoring pengajuan sedang diproses');

        Http::assertNothingSent();
        $this->assertDatabaseCount('evaluations', 0);
    } finally {
        $lock->release();
    }
});

it('replaces drafts without duplicates and preserves the previous draft on an upstream failure', function () {
    $updatedResult = $this->llmResult;
    $updatedResult['details'][0]['score'] = 100;
    Http::fake(['https://llm.test/score' => Http::sequence()
        ->push($this->llmResult)->push('failed', 500)->push($updatedResult)]);
    $id = $this->actingAs($this->auditor)->postJson('/api/submissions/1/evaluations/ai', $this->payload)
        ->assertOk()->json('data.evaluation_id');

    $this->postJson('/api/submissions/1/evaluations/ai', $this->payload)->assertStatus(502);
    $this->assertDatabaseHas('evaluations', ['evaluation_id' => $id, 'score' => 82]);
    $this->assertDatabaseCount('audit_logs', 1);
    $this->postJson('/api/submissions/1/evaluations/ai', $this->payload)
        ->assertOk()->assertJsonPath('data.evaluation_id', $id)->assertJsonPath('data.score', 94);

    $this->assertDatabaseCount('evaluations', 1);
    $this->assertDatabaseCount('evaluation_details', 2);
    $this->assertDatabaseCount('audit_logs', 2);
    Http::assertSentCount(3);
});

it('returns 409 without calling the LLM again after AI approval', function () {
    Http::fake(['https://llm.test/score' => Http::response($this->llmResult)]);
    $id = $this->actingAs($this->auditor)->postJson('/api/submissions/1/evaluations/ai', $this->payload)
        ->assertOk()->json('data.evaluation_id');
    $this->putJson('/api/evaluations/'.$id.'/approve')->assertOk();

    $this->postJson('/api/submissions/1/evaluations/ai', $this->payload)->assertConflict();

    Http::assertSentCount(1);
    $this->assertDatabaseHas('evaluations', ['evaluation_id' => $id, 'status' => 'COMPLETED', 'score' => 82]);
});

it('returns 409 when the submission stage changes during inference', function () {
    Http::fake(['https://llm.test/score' => function () {
        DB::table('submissions')->where('submission_id', 1)->update(['status' => 'FINAL_REVIEW']);

        return Http::response($this->llmResult);
    }]);

    $this->actingAs($this->auditor)->postJson('/api/submissions/1/evaluations/ai', $this->payload)->assertConflict();

    Http::assertSentCount(1);
    $this->assertDatabaseCount('evaluations', 0);
});

it('returns 409 when the assignment changes during inference', function () {
    Http::fake(['https://llm.test/score' => function () {
        DB::table('auditor_assignments')->where('assignment_id', $this->assignmentId)->update(['status' => 'CANCELLED']);

        return Http::response($this->llmResult);
    }]);

    $this->actingAs($this->auditor)->postJson('/api/submissions/1/evaluations/ai', $this->payload)->assertConflict();

    Http::assertSentCount(1);
    $this->assertDatabaseCount('evaluations', 0);
});
