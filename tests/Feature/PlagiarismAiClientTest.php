<?php

use App\Jobs\ProcessPlagiarismCheck;
use App\Models\DocumentType;
use App\Models\DocumentVersion;
use App\Models\JobType;
use App\Models\PlagiarismCheck;
use App\Models\Submission;
use App\Models\SubmissionDocument;
use App\Models\User;
use App\Services\Ai\PlagiarismAiClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use UnexpectedValueException;

uses(RefreshDatabase::class);

beforeEach(function () {
    Storage::fake('local');
    Http::preventStrayRequests();

    config()->set(
        'csms.ai.plagiarism.endpoint',
        'https://plagiarism-ai.test/analyze'
    );
    config()->set(
        'csms.ai.plagiarism.token',
        'test-service-token'
    );
    config()->set(
        'csms.ai.plagiarism.retry_attempts',
        3
    );
    config()->set(
        'csms.ai.plagiarism.retry_sleep_ms',
        0
    );

    $contractorId = DB::table('contractors')->insertGetId([
        'company_name' => 'PT AI Client Test',
        'is_active' => true,
        'created_at' => now(),
        'updated_at' => now(),
    ], 'contractor_id');

    $user = User::factory()->create([
        'contractor_id' => $contractorId,
        'is_active' => true,
    ]);

    $jobType = JobType::create([
        'name' => 'AI Client Job',
        'is_active' => true,
    ]);

    $documentType = DocumentType::create([
        'name' => 'HSE Plan AI',
        'requires_expiry' => false,
        'is_active' => true,
    ]);

    $submission = Submission::query()->create([
        'submission_no' => 'CSMS-2026-AI01',
        'contractor_id' => $contractorId,
        'job_type_id' => $jobType->job_type_id,
        'project_name' => 'Pengujian AI',
        'status' => 'DRAFT',
        'current_stage' => 'Penyusunan dokumen',
    ]);

    $document = SubmissionDocument::query()->create([
        'submission_id' => $submission->submission_id,
        'document_type_id' => $documentType
            ->document_type_id,
        'status' => 'PENDING',
    ]);

    $path = 'tests/hse-plan.pdf';

    Storage::disk('local')->put(
        $path,
        "%PDF-1.4\nAI client test"
    );

    $this->version = DocumentVersion::query()->create([
        'submission_document_id' => $document
            ->submission_document_id,
        'version_no' => 1,
        'file_name' => 'hse-plan.pdf',
        'file_path' => $path,
        'mime_type' => 'application/pdf',
        'file_size' => Storage::disk('local')->size($path),
        'uploaded_by' => $user->user_id,
        'uploaded_at' => now(),
    ]);

    $this->check = PlagiarismCheck::query()->create([
        'version_id' => $this->version->version_id,
        'status' => 'PENDING',
        'created_at' => now(),
    ]);
});

it('sends a private PDF and normalizes the AI response', function () {
    Http::fake([
        'https://plagiarism-ai.test/analyze' => Http::response([
            'success' => true,
            'data' => [
                'plagiarism_check_id' => $this->check->plagiarism_check_id,
                'version_id' => $this->version->version_id,
                'matched_version_id' => null,
                'similarity_score' => 42.75,
                'result_summary' => 'Kemiripan rendah',
                'model_name' => 'sentence-transformer',
                'model_version' => 'v1',
            ],
        ]),
    ]);

    $result = app(PlagiarismAiClient::class)
        ->analyze($this->version, $this->check->plagiarism_check_id);

    expect($result)->toBe([
        'matched_version_id' => null,
        'similarity_score' => 42.75,
        'result_summary' => 'Kemiripan rendah',
        'model_name' => 'sentence-transformer',
        'model_version' => 'v1',
    ]);

    $versionId = $this->version->version_id;
    $checkId = $this->check->plagiarism_check_id;

    Http::assertSent(function (Request $request) use (
        $versionId, $checkId
    ): bool {
        $parts = collect($request->data());

        return $request->url()
                === 'https://plagiarism-ai.test/analyze'
            && $request->hasHeader(
                'Authorization',
                'Bearer test-service-token'
            )
            && $request->hasFile(
                'file',
                filename: 'hse-plan.pdf'
            )
            && $parts->contains(
                fn (array $part): bool => $part['name'] === 'plagiarism_check_id'
                    && (string) $part['contents'] === (string) $checkId
            )
            && $parts->contains(
                fn (array $part): bool => $part['name'] === 'version_id'
                    && (string) $part['contents']
                        === (string) $versionId
            );
    });
});

it('rejects malformed AI output', function () {
    Http::fake([
        'https://plagiarism-ai.test/analyze' => Http::response([
            'data' => [
                'plagiarism_check_id' => $this->check->plagiarism_check_id,
                'version_id' => $this->version->version_id,
                'similarity_score' => 140,
                'result_summary' => 'Tidak valid',
                'model_name' => 'test-model',
                'model_version' => 'v1',
            ],
        ]),
    ]);

    expect(
        fn () => app(PlagiarismAiClient::class)
            ->analyze($this->version, $this->check->plagiarism_check_id)
    )->toThrow(
        UnexpectedValueException::class,
        'similarity_score dari layanan AI tidak valid'
    );
});

it('retries a server failure and then succeeds', function () {
    Http::fakeSequence()
        ->push(['message' => 'temporary failure'], 500)
        ->push([
            'data' => [
                'plagiarism_check_id' => $this->check->plagiarism_check_id,
                'version_id' => $this->version->version_id,
                'matched_version_id' => null,
                'similarity_score' => 10,
                'result_summary' => 'Aman',
                'model_name' => 'test-model',
                'model_version' => 'v1',
            ],
        ], 200);

    $result = app(PlagiarismAiClient::class)
        ->analyze($this->version, $this->check->plagiarism_check_id);

    expect($result['similarity_score'])->toBe(10.0);

    Http::assertSentCount(2);
});

it('does not retry an ordinary client error', function () {
    Http::fake([
        'https://plagiarism-ai.test/analyze' => Http::response([
            'message' => 'invalid input',
        ], 422),
    ]);

    expect(
        fn () => app(PlagiarismAiClient::class)
            ->analyze($this->version, $this->check->plagiarism_check_id)
    )->toThrow(RequestException::class);

    Http::assertSentCount(1);
});

it('stores completed plagiarism output from the job', function () {
    $client = Mockery::mock(PlagiarismAiClient::class);

    $client->shouldReceive('analyze')
        ->once()
        ->withArgs(
            fn (DocumentVersion $version, int $checkId): bool => $version->version_id
                    === $this->version->version_id
                && $checkId === $this->check->plagiarism_check_id
        )
        ->andReturn([
            'matched_version_id' => null,
            'similarity_score' => 42.75,
            'result_summary' => 'Kemiripan rendah',
            'model_name' => 'embedding-model',
            'model_version' => 'v1',
        ]);

    (new ProcessPlagiarismCheck(
        $this->check->plagiarism_check_id
    ))->handle($client);

    $this->assertDatabaseHas('plagiarism_checks', [
        'plagiarism_check_id' => $this
            ->check
            ->plagiarism_check_id,
        'version_id' => $this->version->version_id,
        'matched_version_id' => null,
        'similarity_score' => 42.75,
        'status' => 'COMPLETED',
        'result_summary' => 'Kemiripan rendah',
        'model_name' => 'embedding-model',
        'model_version' => 'v1',
    ]);

    expect($this->check->fresh()->checked_at)
        ->not->toBeNull();
});

it('does not process an already completed check again', function () {
    $this->check->update([
        'status' => 'COMPLETED',
        'similarity_score' => 25,
        'result_summary' => 'Sudah selesai',
        'model_name' => 'existing-model',
        'model_version' => 'v1',
        'checked_at' => now(),
    ]);

    $client = Mockery::mock(PlagiarismAiClient::class);

    $client->shouldNotReceive('analyze');

    (new ProcessPlagiarismCheck(
        $this->check->plagiarism_check_id
    ))->handle($client);

    expect($this->check->fresh()->similarity_score)
        ->toBe('25.00');
});

it('marks the check failed when the AI client fails', function () {
    $client = Mockery::mock(PlagiarismAiClient::class);

    $client->shouldReceive('analyze')
        ->once()
        ->andThrow(
            new RuntimeException('AI service unavailable')
        );

    expect(
        fn () => (new ProcessPlagiarismCheck(
            $this->check->plagiarism_check_id
        ))->handle($client)
    )->toThrow(
        RuntimeException::class,
        'AI service unavailable'
    );

    $check = $this->check->fresh();

    expect($check->status)
        ->toBe('FAILED')
        ->and($check->result_summary)
        ->toContain('AI service unavailable')
        ->and($check->checked_at)
        ->not->toBeNull();
});

it('rejects a plagiarism match against the same version', function () {
    $client = Mockery::mock(PlagiarismAiClient::class);

    $client->shouldReceive('analyze')
        ->once()
        ->andReturn([
            'matched_version_id' => $this->version->version_id,
            'similarity_score' => 100,
            'result_summary' => 'Self match',
            'model_name' => 'embedding-model',
            'model_version' => 'v1',
        ]);

    expect(
        fn () => (new ProcessPlagiarismCheck(
            $this->check->plagiarism_check_id
        ))->handle($client)
    )->toThrow(
        UnexpectedValueException::class,
        'Layanan AI tidak boleh mencocokkan versi dengan dirinya sendiri'
    );

    expect($this->check->fresh()->status)
        ->toBe('FAILED');
});

it('rejects missing or mismatched response IDs and fails the check', function (string $field, mixed $value) {
    $payload = [
        'plagiarism_check_id' => $this->check->plagiarism_check_id,
        'version_id' => $this->version->version_id,
        'matched_version_id' => null,
        'similarity_score' => 10,
        'result_summary' => 'Aman',
        'model_name' => 'test',
        'model_version' => 'v1',
    ];
    if ($value === null) {
        unset($payload[$field]);
    } else {
        $payload[$field] = $value;
    }

    Http::fake(['https://plagiarism-ai.test/analyze' => Http::response(['data' => $payload])]);

    expect(fn () => (new ProcessPlagiarismCheck($this->check->plagiarism_check_id))
        ->handle(app(PlagiarismAiClient::class)))
        ->toThrow(UnexpectedValueException::class, "{$field} dari layanan AI tidak sesuai request");

    expect($this->check->fresh()->status)->toBe('FAILED')
        ->and($this->check->fresh()->similarity_score)->toBeNull();
})->with([
    ['plagiarism_check_id', null],
    ['plagiarism_check_id', 99999],
    ['version_id', null],
    ['version_id', 99999],
]);
