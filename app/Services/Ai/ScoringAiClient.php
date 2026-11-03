<?php

namespace App\Services\Ai;

use App\Models\DocumentVersion;
use App\Models\EvaluationTemplate;
use App\Models\Submission;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use LogicException;
use Throwable;
use UnexpectedValueException;

class ScoringAiClient
{
    /**
     * @param  Collection<int, DocumentVersion>  $versions
     * @return array{
     *     result: array{
     *         confidence: float|null,
     *         recommendation: string|null,
     *         details: array<int, array{
     *             criterion_id: int,
     *             score: float,
     *             note: string|null,
     *             risk_flag: string|null
     *         }>
     *     },
     *     raw_response: array<string, mixed>,
     *     model_name: string,
     *     model_version: string,
     *     inference_duration_sec: float
     * }
     */
    public function analyze(
        Submission $submission,
        EvaluationTemplate $template,
        Collection $versions
    ): array {
        $endpoint = config('csms.ai.scoring.endpoint');
        $token = config('csms.ai.scoring.token');

        if (
            ! is_string($endpoint)
            || trim($endpoint) === ''
        ) {
            throw new LogicException(
                'SCORING_AI_ENDPOINT wajib dikonfigurasi'
            );
        }

        if (! is_string($token) || trim($token) === '') {
            throw new LogicException(
                'SCORING_AI_TOKEN wajib dikonfigurasi'
            );
        }

        $template->loadMissing('criteria');

        if ($template->criteria->isEmpty()) {
            throw new LogicException(
                'Template evaluasi tidak memiliki kriteria'
            );
        }

        if ($versions->isEmpty()) {
            throw new LogicException(
                'Tidak ada dokumen valid untuk dinilai'
            );
        }

        $criteria = $template->criteria
            ->sortBy('pivot.sort_order')
            ->values()
            ->map(
                fn ($criterion): array => [
                    'criterion_id' => $criterion->criterion_id,
                    'name' => $criterion->name,
                    'description' => $criterion->description,
                    'evaluation_type' => $criterion
                        ->evaluation_type,
                    'weight' => (float) $criterion
                        ->pivot
                        ->weight,
                    'sort_order' => (int) $criterion
                        ->pivot
                        ->sort_order,
                ]
            )
            ->all();

        $request = Http::withToken($token)
            ->acceptJson()
            ->connectTimeout(
                (int) config(
                    'csms.ai.scoring.connect_timeout',
                    5
                )
            )
            ->timeout(
                (int) config(
                    'csms.ai.scoring.timeout',
                    120
                )
            )
            ->retry(
                (int) config(
                    'csms.ai.scoring.retry_attempts',
                    3
                ),
                (int) config(
                    'csms.ai.scoring.retry_sleep_ms',
                    500
                ),
                function (Throwable $exception): bool {
                    if (
                        $exception
                        instanceof ConnectionException
                    ) {
                        return true;
                    }

                    if (
                        ! $exception
                        instanceof RequestException
                    ) {
                        return false;
                    }

                    $status = $exception
                        ->response
                        ->status();

                    return $status === 429
                        || $status >= 500;
                }
            );

        $streams = [];
        $documentMetadata = [];

        try {
            foreach (
                $versions->values() as $index => $version
            ) {
                $version->loadMissing(
                    'submissionDocument.documentType'
                );

                if (! in_array(
                    strtolower((string) $version->mime_type),
                    ['application/pdf', 'application/x-pdf'],
                    true
                )) {
                    throw new LogicException(
                        "Versi dokumen {$version->version_id} bukan PDF"
                    );
                }

                if (! Storage::disk('local')->exists(
                    $version->file_path
                )) {
                    throw new LogicException(
                        "Berkas versi {$version->version_id} tidak ditemukan"
                    );
                }

                $stream = Storage::disk('local')->readStream(
                    $version->file_path
                );

                if (! is_resource($stream)) {
                    throw new LogicException(
                        "Berkas versi {$version->version_id} tidak dapat dibaca"
                    );
                }

                $streams[] = $stream;

                $request = $request->attach(
                    "documents[{$index}]",
                    $stream,
                    $version->file_name,
                    [
                        'Content-Type' => $version->mime_type
                            ?? 'application/pdf',
                    ]
                );

                $documentMetadata[] = [
                    'index' => $index,
                    'version_id' => $version->version_id,
                    'submission_document_id' => $version
                        ->submission_document_id,
                    'document_type' => $version
                        ->submissionDocument
                        ?->documentType
                        ?->name,
                    'file_name' => $version->file_name,
                ];
            }

            $startedAt = microtime(true);

            $response = $request->post($endpoint, [
                'submission_id' => $submission->submission_id,
                'submission_no' => $submission->submission_no,
                'template_id' => $template->template_id,
                'template_name' => $template->name,
                'criteria' => json_encode(
                    $criteria,
                    JSON_THROW_ON_ERROR
                ),
                'document_metadata' => json_encode(
                    $documentMetadata,
                    JSON_THROW_ON_ERROR
                ),
            ]);

            $duration = microtime(true) - $startedAt;
        } finally {
            foreach ($streams as $stream) {
                if (is_resource($stream)) {
                    fclose($stream);
                }
            }
        }

        $rawResponse = $response->json();

        if (! is_array($rawResponse)) {
            throw new UnexpectedValueException(
                'Respons layanan scoring AI bukan JSON object'
            );
        }

        $payload = isset($rawResponse['data'])
            && is_array($rawResponse['data'])
                ? $rawResponse['data']
                : $rawResponse;

        $normalized = $this->normalize($payload);

        return [
            'result' => [
                'confidence' => $normalized['confidence'],
                'recommendation' => $normalized[
                    'recommendation'
                ],
                'details' => $normalized['details'],
            ],
            'raw_response' => $rawResponse,
            'model_name' => $normalized['model_name'],
            'model_version' => $normalized[
                'model_version'
            ],
            'inference_duration_sec' => round(
                $duration,
                3
            ),
        ];
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function normalize(array $payload): array
    {
        foreach (
            ['model_name', 'model_version'] as $requiredString
        ) {
            if (
                ! isset($payload[$requiredString])
                || ! is_string($payload[$requiredString])
                || trim($payload[$requiredString]) === ''
            ) {
                throw new UnexpectedValueException(
                    "{$requiredString} dari layanan AI tidak valid"
                );
            }
        }

        $confidence = $payload['confidence'] ?? null;

        if (
            $confidence !== null
            && (
                ! is_numeric($confidence)
                || (float) $confidence < 0
                || (float) $confidence > 1
            )
        ) {
            throw new UnexpectedValueException(
                'confidence dari layanan AI tidak valid'
            );
        }

        $recommendation = $payload[
            'recommendation'
        ] ?? null;

        if (
            $recommendation !== null
            && ! is_string($recommendation)
        ) {
            throw new UnexpectedValueException(
                'recommendation dari layanan AI tidak valid'
            );
        }

        $details = $payload['details'] ?? null;

        if (! is_array($details) || $details === []) {
            throw new UnexpectedValueException(
                'details dari layanan AI tidak valid'
            );
        }

        $normalizedDetails = [];

        foreach ($details as $detail) {
            if (! is_array($detail)) {
                throw new UnexpectedValueException(
                    'Detail scoring AI tidak valid'
                );
            }

            $criterionId = filter_var(
                $detail['criterion_id'] ?? null,
                FILTER_VALIDATE_INT
            );

            $score = $detail['score'] ?? null;

            if ($criterionId === false || $criterionId < 1) {
                throw new UnexpectedValueException(
                    'criterion_id dari layanan AI tidak valid'
                );
            }

            if (
                ! is_numeric($score)
                || (float) $score < 0
                || (float) $score > 100
            ) {
                throw new UnexpectedValueException(
                    'score dari layanan AI tidak valid'
                );
            }

            $note = $detail['note'] ?? null;
            $riskFlag = $detail['risk_flag'] ?? null;

            if ($note !== null && ! is_string($note)) {
                throw new UnexpectedValueException(
                    'note dari layanan AI tidak valid'
                );
            }

            if (
                $riskFlag !== null
                && ! is_string($riskFlag)
            ) {
                throw new UnexpectedValueException(
                    'risk_flag dari layanan AI tidak valid'
                );
            }

            $normalizedDetails[] = [
                'criterion_id' => (int) $criterionId,
                'score' => (float) $score,
                'note' => $note,
                'risk_flag' => $riskFlag,
            ];
        }

        return [
            'confidence' => $confidence === null
                ? null
                : (float) $confidence,
            'recommendation' => $recommendation,
            'details' => $normalizedDetails,
            'model_name' => trim($payload['model_name']),
            'model_version' => trim(
                $payload['model_version']
            ),
        ];
    }
}
