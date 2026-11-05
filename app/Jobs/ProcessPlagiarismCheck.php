<?php

namespace App\Jobs;

use App\Models\DocumentVersion;
use App\Models\PlagiarismCheck;
use App\Services\Ai\PlagiarismAiClient;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;
use UnexpectedValueException;

class ProcessPlagiarismCheck implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $timeout = 400;

    public bool $failOnTimeout = true;

    public function __construct(
        public readonly int $plagiarismCheckId
    ) {}

    public function backoff(): array
    {
        return [10, 30, 60];
    }

    public function handle(
        PlagiarismAiClient $client
    ): void {
        $version = DB::transaction(function () {
            $check = PlagiarismCheck::query()
                ->whereKey($this->plagiarismCheckId)
                ->lockForUpdate()
                ->first();

            if ($check === null) {
                return null;
            }

            if ($check->status === 'COMPLETED') {
                return null;
            }

            $check->update([
                'status' => 'PROCESSING',
                'result_summary' => null,
                'checked_at' => null,
            ]);

            return DocumentVersion::query()
                ->find($check->version_id);
        });

        if ($version === null) {
            return;
        }

        try {
            $result = $client->analyze($version, $this->plagiarismCheckId);

            $this->validateMatchedVersion(
                $version,
                $result['matched_version_id']
            );

            DB::transaction(function () use ($result): void {
                $check = PlagiarismCheck::query()
                    ->whereKey($this->plagiarismCheckId)
                    ->lockForUpdate()
                    ->first();

                if (
                    $check === null
                    || $check->status === 'COMPLETED'
                ) {
                    return;
                }

                $check->update([
                    'matched_version_id' => $result[
                        'matched_version_id'
                    ],
                    'similarity_score' => $result[
                        'similarity_score'
                    ],
                    'status' => 'COMPLETED',
                    'result_summary' => $result[
                        'result_summary'
                    ],
                    'model_name' => $result['model_name'],
                    'model_version' => $result[
                        'model_version'
                    ],
                    'checked_at' => now('UTC'),
                ]);
            });
        } catch (Throwable $exception) {
            PlagiarismCheck::query()
                ->whereKey($this->plagiarismCheckId)
                ->where('status', '!=', 'COMPLETED')
                ->update([
                    'status' => 'FAILED',
                    'result_summary' => Str::limit(
                        'Pengecekan gagal: '
                            .$exception->getMessage(),
                        1000
                    ),
                    'checked_at' => now('UTC'),
                ]);

            throw $exception;
        }
    }

    private function validateMatchedVersion(
        DocumentVersion $sourceVersion,
        ?int $matchedVersionId
    ): void {
        if ($matchedVersionId === null) {
            return;
        }

        if ($matchedVersionId === $sourceVersion->version_id) {
            throw new UnexpectedValueException(
                'Layanan AI tidak boleh mencocokkan versi dengan dirinya sendiri'
            );
        }

        $sourceContractorId = $this->contractorIdForVersion(
            $sourceVersion->version_id
        );

        $matchedContractorId = $this->contractorIdForVersion(
            $matchedVersionId
        );

        if ($matchedContractorId === null) {
            throw new UnexpectedValueException(
                'matched_version_id tidak ditemukan'
            );
        }

        if ($sourceContractorId === $matchedContractorId) {
            throw new UnexpectedValueException(
                'Dokumen pembanding harus berasal dari kontraktor lain'
            );
        }
    }

    private function contractorIdForVersion(
        int $versionId
    ): ?int {
        $contractorId = DB::table(
            'document_versions as versions'
        )
            ->join(
                'submission_documents as documents',
                'documents.submission_document_id',
                '=',
                'versions.submission_document_id'
            )
            ->join(
                'submissions',
                'submissions.submission_id',
                '=',
                'documents.submission_id'
            )
            ->where('versions.version_id', $versionId)
            ->value('submissions.contractor_id');

        return $contractorId === null
            ? null
            : (int) $contractorId;
    }
}
