<?php

namespace App\Services;

use App\Jobs\ProcessPlagiarismCheck;
use App\Models\PlagiarismCheck;
use App\Models\Submission;
use App\Models\SubmissionDocument;
use Illuminate\Support\Facades\DB;

class SubmissionWorkflowService
{
    public function submit(
        int $submissionId,
        int $actorId,
        int $contractorId
    ): array {
        return DB::transaction(function () use (
            $submissionId,
            $actorId,
            $contractorId
        ): array {
            $submission = Submission::query()
                ->whereKey($submissionId)
                ->lockForUpdate()
                ->first();

            if ($submission === null) {
                return $this->error(
                    'Pengajuan tidak ditemukan',
                    404
                );
            }

            if (
                (int) $submission->contractor_id
                !== $contractorId
            ) {
                return $this->error('Akses ditolak', 403);
            }

            if (! in_array(
                $submission->status,
                ['DRAFT', 'REVISION'],
                true
            )) {
                return $this->error(
                    'Pengajuan tidak dapat dikirim pada status saat ini',
                    409
                );
            }

            $missingDocuments = DB::table(
                'document_requirements as requirements'
            )
                ->join(
                    'document_types as types',
                    'types.document_type_id',
                    '=',
                    'requirements.document_type_id'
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
                ->whereNull(
                    'documents.submission_document_id'
                )
                ->orderBy('types.document_type_id')
                ->get([
                    'types.document_type_id',
                    'types.name',
                ])
                ->map(
                    fn (object $type): array => [
                        'document_type_id' => (int) $type
                            ->document_type_id,
                        'name' => $type->name,
                    ]
                )
                ->values()
                ->all();

            if ($missingDocuments !== []) {
                return $this->error(
                    'Dokumen wajib belum lengkap',
                    422,
                    [
                        'missing_documents' => $missingDocuments,
                    ]
                );
            }

            if ($submission->status === 'REVISION') {
                $unrevisedDocuments = SubmissionDocument::query()
                    ->where('submission_id', $submissionId)
                    ->whereIn('status', [
                        'INVALID',
                        'REVISION_REQUIRED',
                    ])
                    ->with('documentType')
                    ->get()
                    ->map(
                        fn (SubmissionDocument $document): array => [
                            'submission_document_id' => $document
                                ->submission_document_id,
                            'document_type_id' => $document
                                ->document_type_id,
                            'name' => $document
                                ->documentType?->name,
                        ]
                    )
                    ->values()
                    ->all();

                if ($unrevisedDocuments !== []) {
                    return $this->error(
                        'Dokumen yang diminta revisi belum diunggah ulang',
                        422,
                        [
                            'unrevised_documents' => $unrevisedDocuments,
                        ]
                    );
                }
            }

            $now = now('UTC');
            $isRevision = $submission->status === 'REVISION';

            $submission->update([
                'status' => $isRevision
                    ? 'DOCUMENT_REVIEW'
                    : 'SUBMITTED',
                'current_stage' => $isRevision
                    ? 'Verifikasi dokumen'
                    : 'Menunggu verifikasi',
                'submitted_at' => $isRevision
                    ? $submission->submitted_at
                    : $now,
            ]);

            DB::table('submission_status_history')->insert([
                'submission_id' => $submissionId,
                'changed_by' => $actorId,
                'stage' => $submission->current_stage,
                'status' => $submission->status,
                'note' => null,
                'changed_at' => $now,
            ]);

            DB::table('audit_logs')->insert([
                'user_id' => $actorId,
                'submission_id' => $submissionId,
                'action' => 'SUBMIT_SUBMISSION',
                'entity_type' => 'submission',
                'entity_id' => $submissionId,
                'description' => $isRevision
                    ? 'Revisi pengajuan CSMS dikirim'
                    : 'Pengajuan CSMS dikirim',
                'created_at' => $now,
            ]);

            $this->notifyAdmins(
                $submission,
                $isRevision,
                $now
            );

            $documents = SubmissionDocument::query()
                ->where('submission_id', $submissionId)
                ->with('latestVersion')
                ->get();

            foreach ($documents as $document) {
                $version = $document->latestVersion;

                if ($version === null) {
                    continue;
                }

                $check = PlagiarismCheck::query()
                    ->firstOrCreate(
                        ['version_id' => $version->version_id],
                        [
                            'status' => 'PENDING',
                            'created_at' => $now,
                        ]
                    );

                $shouldDispatch = $check->wasRecentlyCreated
                    || $check->status === 'FAILED';

                if (! $shouldDispatch) {
                    continue;
                }

                if ($check->status === 'FAILED') {
                    $check->update([
                        'status' => 'PENDING',
                        'result_summary' => null,
                        'checked_at' => null,
                    ]);
                }

                ProcessPlagiarismCheck::dispatch(
                    $check->plagiarism_check_id
                )->afterCommit();
            }

            return [
                'error' => false,
                'submission' => $submission->fresh(),
            ];
        });
    }

    private function notifyAdmins(
        Submission $submission,
        bool $isRevision,
        mixed $now
    ): void {
        $adminIds = DB::table('users')
            ->join(
                'roles',
                'roles.id_role',
                '=',
                'users.role_id'
            )
            ->where('roles.name', 'admin')
            ->where('users.is_active', true)
            ->pluck('users.user_id');

        $title = $isRevision
            ? 'Revisi pengajuan CSMS dikirim'
            : 'Pengajuan CSMS baru';

        $message = $isRevision
            ? "Revisi pengajuan {$submission->submission_no} telah dikirim"
            : "Pengajuan {$submission->submission_no} menunggu verifikasi";

        $rows = [];

        foreach ($adminIds as $adminId) {
            $rows[] = [
                'user_id' => $adminId,
                'submission_id' => $submission
                    ->submission_id,
                'category' => 'SUBMISSION_STATUS',
                'channel' => 'IN_APP',
                'title' => $title,
                'message' => $message,
                'is_read' => false,
                'delivery_status' => 'SENT',
                'sent_at' => $now,
                'created_at' => $now,
            ];

            $rows[] = [
                'user_id' => $adminId,
                'submission_id' => $submission
                    ->submission_id,
                'category' => 'SUBMISSION_STATUS',
                'channel' => 'EMAIL',
                'title' => $title,
                'message' => $message,
                'is_read' => false,
                'delivery_status' => 'PENDING',
                'sent_at' => null,
                'created_at' => $now,
            ];
        }

        if ($rows !== []) {
            DB::table('notifications')->insert($rows);
        }
    }

    private function error(
        string $message,
        int $status,
        array $errors = []
    ): array {
        return [
            'error' => true,
            'message' => $message,
            'status' => $status,
            'errors' => $errors,
        ];
    }
}
