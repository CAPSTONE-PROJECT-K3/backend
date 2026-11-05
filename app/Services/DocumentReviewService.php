<?php

namespace App\Services;

use App\Models\Submission;
use App\Models\SubmissionDocument;
use Illuminate\Support\Facades\DB;

class DocumentReviewService
{
    public function review(
        int $documentId,
        int $auditorId,
        array $data
    ): array {
        return DB::transaction(function () use (
            $documentId,
            $auditorId,
            $data
        ): array {
            $documentReference = SubmissionDocument::query()
                ->find($documentId);

            if ($documentReference === null) {
                return $this->error(
                    'Dokumen pengajuan tidak ditemukan',
                    404
                );
            }

            // Lock submission agar review beberapa dokumen tidak race.
            $submission = Submission::query()
                ->whereKey($documentReference->submission_id)
                ->lockForUpdate()
                ->first();

            $document = SubmissionDocument::query()
                ->whereKey($documentId)
                ->lockForUpdate()
                ->first();

            if ($submission === null || $document === null) {
                return $this->error(
                    'Dokumen pengajuan tidak ditemukan',
                    404
                );
            }

            $assignment = DB::table('auditor_assignments')
                ->where(
                    'submission_id',
                    $submission->submission_id
                )
                ->where('auditor_id', $auditorId)
                ->whereIn('status', [
                    'PENDING',
                    'IN_PROGRESS',
                ])
                ->lockForUpdate()
                ->first();

            if ($assignment === null) {
                return $this->error(
                    'Dokumen bukan bagian dari tugas auditor',
                    403
                );
            }

            if ($submission->status !== 'DOCUMENT_REVIEW') {
                return $this->error(
                    'Pengajuan tidak sedang dalam tahap verifikasi dokumen',
                    409
                );
            }

            $now = now('UTC');

            $document->update([
                'status' => $data['status'],
                'reviewer_id' => $auditorId,
                'reviewer_note' => $data['reviewer_note'] ?? null,
                'reviewed_at' => $now,
            ]);

            $summary = DB::table(
                'document_requirements as requirements'
            )
                ->leftJoin(
                    'submission_documents as documents',
                    function ($join) use ($submission): void {
                        $join->on(
                            'documents.document_type_id',
                            '=',
                            'requirements.document_type_id'
                        )->where(
                            'documents.submission_id',
                            $submission->submission_id
                        );
                    }
                )
                ->where(
                    'requirements.job_type_id',
                    $submission->job_type_id
                )
                ->where('requirements.is_required', true)
                ->selectRaw('COUNT(*) as total_required')
                ->selectRaw(
                    "SUM(CASE WHEN documents.status = 'VALID' THEN 1 ELSE 0 END) as total_valid"
                )
                ->first();

            $totalRequired = (int) (
                $summary?->total_required ?? 0
            );
            $totalValid = (int) ($summary?->total_valid ?? 0);

            $allRequiredValid = $totalRequired > 0
                && $totalRequired === $totalValid;

            if ($allRequiredValid) {
                $submission->update([
                    'status' => 'EVALUATION',
                    'current_stage' => 'Evaluasi',
                ]);

                DB::table('auditor_assignments')
                    ->where(
                        'assignment_id',
                        $assignment->assignment_id
                    )
                    ->update([
                        'status' => 'IN_PROGRESS',
                        'updated_at' => $now,
                    ]);

                DB::table('submission_status_history')->insert([
                    'submission_id' => $submission->submission_id,
                    'changed_by' => $auditorId,
                    'stage' => 'Evaluasi',
                    'status' => 'EVALUATION',
                    'note' => 'Seluruh dokumen wajib telah valid',
                    'changed_at' => $now,
                ]);
            }

            DB::table('audit_logs')->insert([
                'user_id' => $auditorId,
                'submission_id' => $submission->submission_id,
                'action' => 'REVIEW_DOCUMENT',
                'entity_type' => 'submission_document',
                'entity_id' => $document->submission_document_id,
                'description' => "Dokumen diverifikasi dengan status {$document->status}",
                'created_at' => $now,
            ]);

            return [
                'error' => false,
                'document' => $document->fresh(),
                'all_required_valid' => $allRequiredValid,
                'submission' => $submission->fresh(),
            ];
        });
    }

    public function requestRevision(
        int $submissionId,
        int $auditorId,
        string $note
    ): array {
        return DB::transaction(function () use (
            $submissionId,
            $auditorId,
            $note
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

            $assignment = DB::table('auditor_assignments')
                ->where('submission_id', $submissionId)
                ->where('auditor_id', $auditorId)
                ->whereIn('status', [
                    'PENDING',
                    'IN_PROGRESS',
                ])
                ->lockForUpdate()
                ->first();

            if ($assignment === null) {
                return $this->error(
                    'Pengajuan bukan bagian dari tugas auditor',
                    403
                );
            }

            if ($submission->status !== 'DOCUMENT_REVIEW') {
                return $this->error(
                    'Pengajuan tidak sedang dalam tahap verifikasi dokumen',
                    409
                );
            }

            $documentsToRevise = SubmissionDocument::query()
                ->where('submission_id', $submissionId)
                ->whereIn('status', [
                    'INVALID',
                    'REVISION_REQUIRED',
                ])
                ->with('documentType')
                ->lockForUpdate()
                ->get();

            if ($documentsToRevise->isEmpty()) {
                return $this->error(
                    'Tidak ada dokumen yang memerlukan revisi',
                    422
                );
            }

            $now = now('UTC');

            $submission->update([
                'status' => 'REVISION',
                'current_stage' => 'Perbaikan dokumen',
            ]);

            DB::table('submission_status_history')->insert([
                'submission_id' => $submissionId,
                'changed_by' => $auditorId,
                'stage' => 'Perbaikan dokumen',
                'status' => 'REVISION',
                'note' => $note,
                'changed_at' => $now,
            ]);

            $documentNames = $documentsToRevise
                ->map(
                    fn (SubmissionDocument $document): string => $document->documentType?->name
                        ?? "Dokumen #{$document->document_type_id}"
                )
                ->implode(', ');

            $recipientIds = DB::table('users')
                ->join(
                    'roles',
                    'roles.id_role',
                    '=',
                    'users.role_id'
                )
                ->where(
                    'users.contractor_id',
                    $submission->contractor_id
                )
                ->where('users.is_active', true)
                ->where('roles.name', 'contractor')
                ->pluck('users.user_id');

            $notificationRows = [];
            $title = 'Revisi dokumen diperlukan';
            $message =
                "Pengajuan {$submission->submission_no} memerlukan revisi "
                ."dokumen: {$documentNames}. {$note}";

            foreach ($recipientIds as $recipientId) {
                $notificationRows[] = [
                    'user_id' => $recipientId,
                    'submission_id' => $submissionId,
                    'category' => 'SUBMISSION_STATUS',
                    'channel' => 'IN_APP',
                    'title' => $title,
                    'message' => $message,
                    'is_read' => false,
                    'delivery_status' => 'SENT',
                    'sent_at' => $now,
                    'created_at' => $now,
                ];

                $notificationRows[] = [
                    'user_id' => $recipientId,
                    'submission_id' => $submissionId,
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

            if ($notificationRows !== []) {
                DB::table('notifications')->insert(
                    $notificationRows
                );
            }

            DB::table('audit_logs')->insert([
                'user_id' => $auditorId,
                'submission_id' => $submissionId,
                'action' => 'REQUEST_REVISION',
                'entity_type' => 'submission',
                'entity_id' => $submissionId,
                'description' => "Revisi diminta untuk dokumen: {$documentNames}",
                'created_at' => $now,
            ]);

            return [
                'error' => false,
                'submission' => $submission->fresh(),
            ];
        });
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
