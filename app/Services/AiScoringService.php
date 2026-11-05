<?php

namespace App\Services;

use App\Models\Evaluation;
use App\Models\EvaluationTemplate;
use App\Models\Submission;
use App\Models\SubmissionDocument;
use App\Models\User;
use App\Services\Ai\ScoringAiClient;
use DomainException;
use Illuminate\Support\Facades\DB;

class AiScoringService
{
    public function __construct(
        private readonly ScoringAiClient $aiClient,
        private readonly EvaluationResultService $resultService
    ) {}

    public function score(
        int $submissionId,
        User $actor,
        ?int $templateId
    ): array {
        $submission = Submission::query()
            ->find($submissionId);

        if ($submission === null) {
            return $this->error(
                'Pengajuan tidak ditemukan',
                404
            );
        }

        if (! $this->canRunScoring($actor, $submission)) {
            return $this->error('Akses ditolak', 403);
        }

        if ($submission->status !== 'EVALUATION') {
            return $this->error(
                'Pengajuan tidak berada pada tahap evaluasi',
                409
            );
        }

        $completedEvaluation = Evaluation::query()
            ->where('submission_id', $submissionId)
            ->where('type', 'AI')
            ->where('status', 'COMPLETED')
            ->exists();

        if ($completedEvaluation) {
            return $this->error(
                'Evaluasi AI yang sudah selesai tidak dapat dibuat ulang',
                409
            );
        }

        $templateQuery = EvaluationTemplate::query()
            ->where(
                'job_type_id',
                $submission->job_type_id
            )
            ->where('is_active', true);

        if ($templateId !== null) {
            $templateQuery->whereKey($templateId);
        } else {
            $templateQuery
                ->orderByDesc('version')
                ->orderByDesc('template_id');
        }

        $template = $templateQuery
            ->with('criteria')
            ->first();

        if ($template === null) {
            return $this->error(
                $templateId === null
                    ? 'Template evaluasi aktif tidak ditemukan'
                    : 'Template tidak aktif atau tidak sesuai jenis pekerjaan',
                422
            );
        }

        if ($template->criteria->isEmpty()) {
            return $this->error(
                'Template tidak memiliki kriteria',
                422
            );
        }

        if (abs($template->criteria->sum('pivot.weight') - 100.0) > 0.001) {
            return $this->error('Total bobot template harus 100', 422);
        }

        $hasInvalidRequiredDocument = DB::table(
            'document_requirements as requirements'
        )
            ->leftJoin(
                'submission_documents as documents',
                function ($join) use ($submissionId): void {
                    $join->on(
                        'documents.document_type_id',
                        '=',
                        'requirements.document_type_id'
                    )->where(
                        'documents.submission_id',
                        $submissionId
                    );
                }
            )
            ->where(
                'requirements.job_type_id',
                $submission->job_type_id
            )
            ->where('requirements.is_required', true)
            ->where(function ($query): void {
                $query
                    ->whereNull(
                        'documents.submission_document_id'
                    )
                    ->orWhere(
                        'documents.status',
                        '!=',
                        'VALID'
                    );
            })
            ->exists();

        if ($hasInvalidRequiredDocument) {
            return $this->error(
                'Semua dokumen wajib harus berstatus VALID',
                409
            );
        }

        $documents = SubmissionDocument::query()
            ->where('submission_id', $submissionId)
            ->where('status', 'VALID')
            ->with('latestVersion')
            ->orderBy('submission_document_id')
            ->get();

        if ($documents->isEmpty()) {
            return $this->error(
                'Tidak ada dokumen valid untuk dinilai',
                422
            );
        }

        $versions = $documents
            ->map(
                fn (SubmissionDocument $document) => $document->latestVersion
            )
            ->filter()
            ->values();

        if ($versions->count() !== $documents->count()) {
            return $this->error(
                'Dokumen valid tidak memiliki versi berkas',
                422
            );
        }

        $aiResult = $this->aiClient->analyze(
            $submission,
            $template,
            $versions
        );

        try {
            $evaluation = DB::transaction(function () use ($submissionId, $actor, $template, $aiResult): Evaluation {
                $currentSubmission = Submission::query()->whereKey($submissionId)->lockForUpdate()->first();

                if ($currentSubmission === null || $currentSubmission->status !== 'EVALUATION') {
                    throw new DomainException('Pengajuan tidak berada pada tahap evaluasi');
                }

                if ($actor->role?->name === 'auditor') {
                    $assignment = $currentSubmission->assignments()
                        ->where('auditor_id', $actor->getAuthIdentifier())
                        ->whereIn('status', ['PENDING', 'IN_PROGRESS'])
                        ->lockForUpdate()->first();

                    if ($assignment === null) {
                        throw new DomainException('Penugasan auditor berubah selama auto-scoring');
                    }
                }

                return $this->resultService->saveAiDraft(
                    $submissionId,
                    $template->template_id,
                    $aiResult['result'],
                    $aiResult['raw_response'],
                    $aiResult['model_name'],
                    $aiResult['model_version'],
                    $aiResult['inference_duration_sec']
                );
            });
        } catch (DomainException $exception) {
            return $this->error(
                $exception->getMessage(),
                409
            );
        }

        return [
            'error' => false,
            'evaluation' => $evaluation,
        ];
    }

    private function canRunScoring(
        User $actor,
        Submission $submission
    ): bool {
        if ($actor->role?->name === 'admin') {
            return true;
        }

        if ($actor->role?->name !== 'auditor') {
            return false;
        }

        return $submission->assignments()
            ->where(
                'auditor_id',
                $actor->getAuthIdentifier()
            )
            ->whereIn('status', [
                'PENDING',
                'IN_PROGRESS',
            ])
            ->exists();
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
