<?php

namespace App\Services;

use App\Jobs\ProcessPlagiarismCheck;
use App\Models\DocumentVersion;
use App\Models\PlagiarismCheck;
use App\Models\Submission;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

class PlagiarismCheckService
{
    public function create(
        int $versionId,
        User $actor
    ): array {
        return DB::transaction(function () use (
            $versionId,
            $actor
        ): array {
            $version = DocumentVersion::query()
                ->with('submissionDocument.submission')
                ->whereKey($versionId)
                ->lockForUpdate()
                ->first();

            if (
                $version === null
                || $version->submissionDocument === null
                || $version->submissionDocument->submission
                    === null
            ) {
                return $this->error(
                    'Versi dokumen tidak ditemukan',
                    404
                );
            }

            $submission = $version
                ->submissionDocument
                ->submission;

            if (! $this->canRunCheck($actor, $submission)) {
                return $this->error('Akses ditolak', 403);
            }

            if (! in_array(
                strtolower((string) $version->mime_type),
                ['application/pdf', 'application/x-pdf'],
                true
            )) {
                return $this->error(
                    'Versi dokumen harus berupa PDF',
                    422
                );
            }

            if (! Storage::disk('local')->exists(
                $version->file_path
            )) {
                return $this->error(
                    'Berkas versi dokumen tidak tersedia',
                    422
                );
            }

            $alreadyExists = PlagiarismCheck::query()
                ->where('version_id', $versionId)
                ->exists();

            if ($alreadyExists) {
                return $this->error(
                    'Versi dokumen sudah memiliki hasil pengecekan',
                    409
                );
            }

            $now = now('UTC');

            $check = PlagiarismCheck::query()->create([
                'version_id' => $versionId,
                'status' => 'PENDING',
                'created_at' => $now,
            ]);

            DB::table('audit_logs')->insert([
                'user_id' => $actor->getAuthIdentifier(),
                'submission_id' => $submission->submission_id,
                'action' => 'RUN_PLAGIARISM_CHECK',
                'entity_type' => 'plagiarism_check',
                'entity_id' => $check->plagiarism_check_id,
                'description' => 'Pengecekan plagiarisme dijadwalkan',
                'created_at' => $now,
            ]);

            ProcessPlagiarismCheck::dispatch(
                $check->plagiarism_check_id
            )->afterCommit();

            return [
                'error' => false,
                'check' => $check->fresh(),
            ];
        });
    }

    public function detail(
        int $checkId,
        User $actor
    ): array {
        $check = PlagiarismCheck::query()
            ->with([
                'version.submissionDocument.submission',
                'matchedVersion.submissionDocument.documentType',
                'matchedVersion.submissionDocument.submission.contractor',
            ])
            ->find($checkId);

        if (
            $check === null
            || $check->version === null
            || $check->version->submissionDocument === null
            || $check->version
                ->submissionDocument
                ->submission === null
        ) {
            return $this->error(
                'Pengecekan plagiarisme tidak ditemukan',
                404
            );
        }

        $submission = $check
            ->version
            ->submissionDocument
            ->submission;

        if (! $this->isAssignedAuditor($actor, $submission)) {
            return $this->error('Akses ditolak', 403);
        }

        $matchedVersion = $check->matchedVersion;
        $matchedDocument = $matchedVersion
            ?->submissionDocument;
        $matchedSubmission = $matchedDocument
            ?->submission;

        return [
            'error' => false,
            'data' => [
                'plagiarism_check_id' => $check
                    ->plagiarism_check_id,
                'version_id' => $check->version_id,
                'status' => $check->status,
                'similarity_score' => $check
                    ->similarity_score === null
                    ? null
                    : (float) $check->similarity_score,
                'is_risk_flagged' => $this->riskFlag(
                    $check->similarity_score
                ),
                'matched' => $matchedVersion === null
                    ? null
                    : [
                        'version_id' => $matchedVersion
                            ->version_id,
                        'document_type' => $matchedDocument
                            ?->documentType
                            ?->name,
                        'contractor_name' => $matchedSubmission
                            ?->contractor
                            ?->company_name,
                        'submission_no' => $matchedSubmission
                            ?->submission_no,
                    ],
                'result_summary' => $check->result_summary,
                'model_name' => $check->model_name,
                'model_version' => $check->model_version,
                'checked_at' => $check->checked_at
                    ?->utc()
                    ->toIso8601String(),
            ],
        ];
    }

    public function summary(
        int $submissionId,
        User $actor
    ): array {
        $submission = Submission::query()
            ->find($submissionId);

        if ($submission === null) {
            return $this->error(
                'Pengajuan tidak ditemukan',
                404
            );
        }

        $role = $actor->role?->name;

        if (
            $role !== 'admin'
            && ! $this->isAssignedAuditor(
                $actor,
                $submission
            )
        ) {
            return $this->error('Akses ditolak', 403);
        }

        $documents = $submission->documents()
            ->with([
                'documentType',
                'latestVersion.plagiarismCheck',
            ])
            ->orderBy('submission_document_id')
            ->get();

        $items = $documents->map(function (
            $document
        ): ?array {
            $version = $document->latestVersion;
            $check = $version?->plagiarismCheck;

            if ($version === null || $check === null) {
                return null;
            }

            return [
                'submission_document_id' => $document
                    ->submission_document_id,
                'document_type' => $document
                    ->documentType?->name,
                'version_no' => $version->version_no,
                'plagiarism_check_id' => $check
                    ->plagiarism_check_id,
                'status' => $check->status,
                'similarity_score' => $check
                    ->similarity_score === null
                    ? null
                    : (float) $check->similarity_score,
                'is_risk_flagged' => $this->riskFlag(
                    $check->similarity_score
                ),
            ];
        })->filter()->values();

        return [
            'error' => false,
            'data' => [
                'submission_id' => $submission->submission_id,
                'flagged_count' => $items->filter(
                    fn (array $item): bool => $item['is_risk_flagged'] === true
                )->count(),
                'items' => $items->all(),
            ],
        ];
    }

    private function canRunCheck(
        User $actor,
        Submission $submission
    ): bool {
        if ($actor->role?->name === 'admin') {
            return true;
        }

        return $this->isAssignedAuditor(
            $actor,
            $submission
        );
    }

    private function isAssignedAuditor(
        User $actor,
        Submission $submission
    ): bool {
        if ($actor->role?->name !== 'auditor') {
            return false;
        }

        return $submission->assignments()
            ->where(
                'auditor_id',
                $actor->getAuthIdentifier()
            )
            ->where('status', '!=', 'CANCELLED')
            ->exists();
    }

    private function riskFlag(
        mixed $similarityScore
    ): ?bool {
        if ($similarityScore === null) {
            return null;
        }

        $threshold = config(
            'csms.plagiarism.risk_threshold'
        );

        if (! is_numeric($threshold)) {
            throw new \LogicException(
                'PLAGIARISM_RISK_THRESHOLD wajib dikonfigurasi'
            );
        }

        return (float) $similarityScore
            >= (float) $threshold;
    }

    private function error(
        string $message,
        int $status
    ): array {
        return [
            'error' => true,
            'message' => $message,
            'status' => $status,
        ];
    }
}
