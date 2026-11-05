<?php

namespace App\Services\Ai;

use App\Models\DocumentVersion;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use LogicException;
use Throwable;
use UnexpectedValueException;

class PlagiarismAiClient
{
    /**
     * @return array{
     *     matched_version_id: int|null,
     *     similarity_score: float,
     *     result_summary: string,
     *     model_name: string,
     *     model_version: string
     * }
     */
    public function analyze(DocumentVersion $version, int $plagiarismCheckId): array
    {
        $endpoint = config(
            'csms.ai.plagiarism.endpoint'
        );

        $token = config('csms.ai.plagiarism.token');

        if (
            ! is_string($endpoint)
            || trim($endpoint) === ''
        ) {
            throw new LogicException(
                'PLAGIARISM_AI_ENDPOINT wajib dikonfigurasi'
            );
        }

        if (! is_string($token) || trim($token) === '') {
            throw new LogicException(
                'PLAGIARISM_AI_TOKEN wajib dikonfigurasi'
            );
        }

        $version->loadMissing(
            'submissionDocument.submission'
        );

        $document = $version->submissionDocument;
        $submission = $document?->submission;

        if ($document === null || $submission === null) {
            throw new LogicException(
                'Relasi versi dokumen tidak lengkap'
            );
        }

        if (! Storage::disk('local')->exists(
            $version->file_path
        )) {
            throw new LogicException(
                'Berkas versi dokumen tidak ditemukan'
            );
        }

        $stream = Storage::disk('local')->readStream(
            $version->file_path
        );

        if (! is_resource($stream)) {
            throw new LogicException(
                'Berkas versi dokumen tidak dapat dibaca'
            );
        }

        try {
            $response = Http::withToken($token)
                ->acceptJson()
                ->connectTimeout(
                    (int) config(
                        'csms.ai.plagiarism.connect_timeout',
                        5
                    )
                )
                ->timeout(
                    (int) config(
                        'csms.ai.plagiarism.timeout',
                        120
                    )
                )
                ->retry(
                    (int) config(
                        'csms.ai.plagiarism.retry_attempts',
                        3
                    ),
                    (int) config(
                        'csms.ai.plagiarism.retry_sleep_ms',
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
                )
                ->attach(
                    'file',
                    $stream,
                    $version->file_name,
                    [
                        'Content-Type' => $version->mime_type
                            ?? 'application/pdf',
                    ]
                )
                ->post($endpoint, [
                    'plagiarism_check_id' => $plagiarismCheckId,
                    'version_id' => $version->version_id,
                    'submission_document_id' => $document
                        ->submission_document_id,
                    'submission_id' => $submission
                        ->submission_id,
                    'contractor_id' => $submission
                        ->contractor_id,
                ]);
        } finally {
            fclose($stream);
        }

        $json = $response->json();

        if (! is_array($json)) {
            throw new UnexpectedValueException(
                'Respons layanan plagiarisme bukan JSON yang valid'
            );
        }

        $payload = isset($json['data'])
            && is_array($json['data'])
                ? $json['data']
                : $json;

        foreach ([
            'plagiarism_check_id' => $plagiarismCheckId,
            'version_id' => $version->version_id,
        ] as $field => $expectedId) {
            if (($payload[$field] ?? null) !== $expectedId) {
                throw new UnexpectedValueException(
                    "{$field} dari layanan AI tidak sesuai request"
                );
            }
        }

        return $this->normalizeResponse($payload);
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function normalizeResponse(array $payload): array
    {
        $score = $payload['similarity_score'] ?? null;

        if (
            ! is_numeric($score)
            || (float) $score < 0
            || (float) $score > 100
        ) {
            throw new UnexpectedValueException(
                'similarity_score dari layanan AI tidak valid'
            );
        }

        $matchedVersionId = $payload[
            'matched_version_id'
        ] ?? null;

        if (
            $matchedVersionId !== null
            && filter_var(
                $matchedVersionId,
                FILTER_VALIDATE_INT
            ) === false
        ) {
            throw new UnexpectedValueException(
                'matched_version_id dari layanan AI tidak valid'
            );
        }

        foreach (
            ['result_summary', 'model_name', 'model_version'] as $requiredString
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

        return [
            'matched_version_id' => $matchedVersionId === null
                ? null
                : (int) $matchedVersionId,
            'similarity_score' => (float) $score,
            'result_summary' => trim(
                $payload['result_summary']
            ),
            'model_name' => trim($payload['model_name']),
            'model_version' => trim(
                $payload['model_version']
            ),
        ];
    }
}
