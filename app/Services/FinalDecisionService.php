<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

class FinalDecisionService
{
    public function __construct(
        private readonly FinalScoreCalculator $scoreCalculator
    ) {}

    /**
     * @param array{
     *     decision: string,
     *     note?: string|null,
     *     reason?: string|null,
     *     qualification?: array{
     *         level: string,
     *         valid_from: string,
     *         valid_until: string
     *     }
     * } $data
     */
    public function create(
        int $submissionId,
        int $actorId,
        array $data
    ): array {
        return DB::transaction(function () use (
            $submissionId,
            $actorId,
            $data
        ): array {
            $submission = DB::table('submissions')
                ->where('submission_id', $submissionId)
                ->lockForUpdate()
                ->first();

            if ($submission === null) {
                return $this->error(
                    'Pengajuan tidak ditemukan',
                    404
                );
            }

            $decisionExists = DB::table('decisions')
                ->where('submission_id', $submissionId)
                ->exists();

            if ($decisionExists) {
                return $this->error(
                    'Keputusan akhir sudah tersedia',
                    409
                );
            }

            if ($submission->status !== 'FINAL_REVIEW') {
                return $this->error(
                    'Pengajuan tidak berada pada tahap tinjauan akhir',
                    409
                );
            }

            $assignment = DB::table('auditor_assignments')
                ->where('submission_id', $submissionId)
                ->where('auditor_id', $actorId)
                ->whereIn('status', [
                    'PENDING',
                    'IN_PROGRESS',
                ])
                ->lockForUpdate()
                ->first();

            if ($assignment === null) {
                return $this->error(
                    'Pengajuan bukan bagian dari tugas aktif auditor',
                    403
                );
            }

            $manualEvaluation = DB::table('evaluations')
                ->where('submission_id', $submissionId)
                ->where('type', 'HUMAN')
                ->where('status', 'COMPLETED')
                ->lockForUpdate()
                ->first();

            if (
                $manualEvaluation === null
                || $manualEvaluation->score === null
            ) {
                return $this->error(
                    'Penilaian manual belum diselesaikan',
                    409
                );
            }

            $aiEvaluation = DB::table('evaluations')
                ->where('submission_id', $submissionId)
                ->where('type', 'AI')
                ->where('status', 'COMPLETED')
                ->lockForUpdate()
                ->first();

            $aiScore = $aiEvaluation?->score !== null
                ? (float) $aiEvaluation->score
                : null;

            $manualScore = (float) $manualEvaluation->score;

            try {
                $score = $this->scoreCalculator->calculate(
                    $aiScore,
                    $manualScore
                );
            } catch (InvalidArgumentException $exception) {
                return $this->error(
                    $exception->getMessage(),
                    422
                );
            }

            $now = now('UTC');

            $decisionId = DB::table('decisions')->insertGetId([
                'submission_id' => $submissionId,
                'decided_by' => $actorId,
                'decision' => $data['decision'],
                'ai_score' => $score['ai_score'],
                'manual_score' => $score['manual_score'],
                'final_score' => $score['final_score'],
                'note' => $data['note'] ?? null,
                'reason' => $data['reason'] ?? null,
                'decided_at' => $now,
            ], 'decision_id');

            $qualification = null;

            if ($data['decision'] !== 'REJECTED') {
                $qualificationId = DB::table(
                    'contractor_qualifications'
                )->insertGetId([
                    'decision_id' => $decisionId,
                    'level' => $data['qualification']['level'],
                    'score' => $score['final_score'],
                    'valid_from' => $data['qualification']['valid_from'],
                    'valid_until' => $data['qualification']['valid_until'],
                    'created_at' => $now,
                ], 'qualification_id');

                $qualification = DB::table(
                    'contractor_qualifications'
                )
                    ->where(
                        'qualification_id',
                        $qualificationId
                    )
                    ->first();
            }

            $submissionStatus = $data['decision'] === 'REJECTED'
                ? 'REJECTED'
                : 'APPROVED';

            DB::table('submissions')
                ->where('submission_id', $submissionId)
                ->update([
                    'status' => $submissionStatus,
                    'updated_at' => $now,
                ]);

            DB::table('auditor_assignments')
                ->where(
                    'assignment_id',
                    $assignment->assignment_id
                )
                ->update([
                    'status' => 'COMPLETED',
                    'updated_at' => $now,
                ]);

            DB::table('submission_status_history')->insert([
                'submission_id' => $submissionId,
                'changed_by' => $actorId,
                'status' => $submissionStatus,
                'note' => $data['note']
                    ?? $data['reason']
                    ?? 'Keputusan akhir ditetapkan',
                'changed_at' => $now,
            ]);

            DB::table('audit_logs')->insert([
                'user_id' => $actorId,
                'submission_id' => $submissionId,
                'action' => 'FINAL_DECISION',
                'entity_type' => 'decision',
                'entity_id' => $decisionId,
                'description' => "Keputusan akhir {$data['decision']} ditetapkan",
                'created_at' => $now,
            ]);

            $this->createNotifications(
                (int) $submission->contractor_id,
                $submissionId,
                $submission->submission_no,
                $data['decision'],
                $now
            );

            return [
                'error' => false,
                'decision' => DB::table('decisions')
                    ->where('decision_id', $decisionId)
                    ->first(),
                'qualification' => $qualification,
                'submission_status' => $submissionStatus,
            ];
        });
    }

    private function createNotifications(
        int $contractorId,
        int $submissionId,
        string $submissionNumber,
        string $decision,
        mixed $now
    ): void {
        $recipientIds = DB::table('users')
            ->join(
                'roles',
                'roles.id_role',
                '=',
                'users.role_id'
            )
            ->where('users.contractor_id', $contractorId)
            ->where('users.is_active', true)
            ->where('roles.name', 'contractor')
            ->pluck('users.user_id');

        $rows = [];

        foreach ($recipientIds as $recipientId) {
            $title = 'Hasil evaluasi CSMS tersedia';
            $message =
                "Pengajuan {$submissionNumber} dinyatakan {$decision}";

            $rows[] = [
                'user_id' => $recipientId,
                'submission_id' => $submissionId,
                'category' => 'EVALUATION_RESULT',
                'channel' => 'IN_APP',
                'title' => $title,
                'message' => $message,
                'is_read' => false,
                'delivery_status' => 'SENT',
                'sent_at' => $now,
                'created_at' => $now,
            ];

            $rows[] = [
                'user_id' => $recipientId,
                'submission_id' => $submissionId,
                'category' => 'EVALUATION_RESULT',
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
        int $status
    ): array {
        return [
            'error' => true,
            'message' => $message,
            'status' => $status,
        ];
    }
}
