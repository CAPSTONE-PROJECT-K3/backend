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
                    'weight' => (float) $criterion
                        ->pivot
                        ->weight,
                ]
            )
            ->all();

        $request = Http::withHeaders(['X-AI-Service-Secret' => $token])
            ->acceptJson()
            ->withoutRedirecting()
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
                function (?Throwable $exception): bool {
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

        $documents = [];

        foreach ($versions as $version) {
            $version->loadMissing('submissionDocument.documentType');

            if (! in_array(
                strtolower((string) $version->mime_type),
                ['application/pdf', 'application/x-pdf'],
                true
            )) {
                throw new LogicException(
                    "Versi dokumen {$version->version_id} bukan PDF"
                );
            }

            $disk = Storage::disk('local');

            if (! $disk->exists($version->file_path)) {
                throw new LogicException(
                    "Berkas versi {$version->version_id} tidak ditemukan"
                );
            }

            if ($disk->size($version->file_path) > 20 * 1024 * 1024) {
                throw new LogicException(
                    "Berkas versi {$version->version_id} melebihi 20 MB"
                );
            }

            $content = $disk->get($version->file_path);

            if (! is_string($content) || $content === '') {
                throw new LogicException(
                    "Berkas versi {$version->version_id} tidak dapat dibaca"
                );
            }

            $documents[] = [
                'document_id' => $version->submission_document_id,
                'document_type' => $version->submissionDocument?->documentType?->name,
                'file_name' => $version->file_name,
                'content_base64' => base64_encode($content),
            ];
        }

        $startedAt = microtime(true);

        $response = $request->post($endpoint, [
            'submission_id' => $submission->submission_id,
            'template_id' => $template->template_id,
            'criteria' => $criteria,
            'documents' => $documents,
        ]);

        $duration = microtime(true) - $startedAt;

        if (! $response->successful()) {
            throw new UnexpectedValueException('Layanan scoring AI mengembalikan status tidak valid');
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

        $result = $payload['result'] ?? $payload;

        if (! is_array($result)) {
            throw new UnexpectedValueException('result dari layanan AI tidak valid');
        }

        $confidence = $result['confidence'] ?? null;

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

        $recommendation = $result[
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

        $details = $result['details'] ?? null;

        if (! is_array($details) || $details === []) {
            throw new UnexpectedValueException(
                'details dari layanan AI tidak valid'
            );
        }

        $normalizedDetails = [];
        $criterionIds = [];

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

            if (in_array($criterionId, $criterionIds, true)) {
                throw new UnexpectedValueException('criterion_id duplikat dari layanan AI');
            }

            $criterionIds[] = $criterionId;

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
                && (! is_string($riskFlag) || mb_strlen($riskFlag) > 20)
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
