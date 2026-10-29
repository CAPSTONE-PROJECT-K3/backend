<?php

namespace App\Services;

use App\Models\Evaluation;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

class ManualEvaluationService
{
    /**
     * @param array{
     *     template_id: int,
     *     recommendation?: string|null,
     *     details: list<array{
     *         criterion_id: int,
     *         score: int|float,
     *         note?: string|null,
     *         risk_flag?: string|null
     *     }>
     * } $data
     * @return array<string, mixed>
     */
    public function createDraft(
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
                ->first([
                    'submission_id',
                    'job_type_id',
                    'status',
                ]);

            if ($submission === null) {
                return [
                    'error' => true,
                    'message' => 'Pengajuan tidak ditemukan',
                    'status' => 404,
                ];
            }

            if ($submission->status !== 'EVALUATION') {
                return [
                    'error' => true,
                    'message' => 'Pengajuan tidak berada pada tahap evaluasi',
                    'status' => 409,
                ];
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
                return [
                    'error' => true,
                    'message' => 'Pengajuan tidak ditugaskan kepada auditor',
                    'status' => 403,
                ];
            }

            $existingEvaluation = Evaluation::query()
                ->where('submission_id', $submissionId)
                ->where('type', 'HUMAN')
                ->lockForUpdate()
                ->first();

            if ($existingEvaluation !== null) {
                return [
                    'error' => true,
                    'message' => 'Penilaian manual sudah tersedia',
                    'status' => 409,
                ];
            }

            $templateExists = DB::table(
                'evaluation_templates'
            )
                ->where(
                    'template_id',
                    $data['template_id']
                )
                ->where(
                    'job_type_id',
                    $submission->job_type_id
                )
                ->exists();

            if (! $templateExists) {
                return [
                    'error' => true,
                    'message' => 'Template tidak sesuai jenis pekerjaan',
                    'status' => 422,
                ];
            }

            $prepared = $this->prepareDetails(
                $data['template_id'],
                $data['details']
            );

            $evaluation = Evaluation::query()->create([
                'submission_id' => $submissionId,
                'assignment_id' => $assignment->assignment_id,
                'template_id' => $data['template_id'],
                'evaluator_id' => $actorId,
                'type' => 'HUMAN',
                'status' => 'DRAFT',
                'score' => $prepared['score'],
                'recommendation' => $data['recommendation'] ?? null,
                'evaluated_at' => null,
            ]);

            $evaluation->details()->createMany(
                $prepared['rows']
            );

            return [
                'error' => false,
                'evaluation' => $evaluation->fresh([
                    'details',
                ]),
            ];
        });
    }

    /**
     * @param array{
     *     recommendation?: string|null,
     *     details?: list<array{
     *         criterion_id: int,
     *         score: int|float,
     *         note?: string|null,
     *         risk_flag?: string|null
     *     }>
     * } $data
     * @return array<string, mixed>
     */
    public function updateDraft(
        int $evaluationId,
        int $actorId,
        array $data
    ): array {
        if ($data === []) {
            return [
                'error' => true,
                'message' => 'Minimal satu field harus dikirim',
                'status' => 422,
            ];
        }

        return DB::transaction(function () use (
            $evaluationId,
            $actorId,
            $data
        ): array {
            $evaluation = Evaluation::query()
                ->whereKey($evaluationId)
                ->lockForUpdate()
                ->first();

            if ($evaluation === null) {
                return [
                    'error' => true,
                    'message' => 'Evaluasi tidak ditemukan',
                    'status' => 404,
                ];
            }

            if (
                $evaluation->type !== 'HUMAN'
                || $evaluation->status !== 'DRAFT'
            ) {
                return [
                    'error' => true,
                    'message' => 'Hanya draft penilaian manual yang dapat diubah',
                    'status' => 409,
                ];
            }

            if ((int) $evaluation->evaluator_id !== $actorId) {
                return [
                    'error' => true,
                    'message' => 'Penilaian hanya dapat diubah oleh pembuatnya',
                    'status' => 403,
                ];
            }

            if (array_key_exists('recommendation', $data)) {
                $evaluation->recommendation =
                    $data['recommendation'];
            }

            if (isset($data['details'])) {
                $prepared = $this->prepareDetails(
                    $evaluation->template_id,
                    $data['details']
                );

                foreach ($prepared['rows'] as $row) {
                    $criterionId = $row['criterion_id'];
                    unset($row['criterion_id']);

                    $evaluation->details()->updateOrCreate(
                        [
                            'criterion_id' => $criterionId,
                        ],
                        $row
                    );
                }

                $weightedScore = (float) DB::table(
                    'evaluation_details'
                )
                    ->where(
                        'evaluation_id',
                        $evaluation->evaluation_id
                    )
                    ->selectRaw(
                        'COALESCE(SUM(score * weight), 0) AS weighted_score'
                    )
                    ->value('weighted_score');

                $evaluation->score = round(
                    $weightedScore / 100,
                    2
                );
            }

            $evaluation->save();

            return [
                'error' => false,
                'evaluation' => $evaluation->fresh([
                    'details',
                ]),
            ];
        });
    }

    public function completeDraft(
        int $evaluationId,
        int $actorId
    ): array {
        return DB::transaction(function () use (
            $evaluationId,
            $actorId
        ): array {
            $evaluation = Evaluation::query()
                ->whereKey($evaluationId)
                ->lockForUpdate()
                ->first();

            if ($evaluation === null) {
                return [
                    'error' => true,
                    'message' => 'Evaluasi tidak ditemukan',
                    'status' => 404,
                ];
            }

            if (
                $evaluation->type !== 'HUMAN'
                || $evaluation->status !== 'DRAFT'
            ) {
                return [
                    'error' => true,
                    'message' => 'Hanya draft penilaian manual yang dapat diselesaikan',
                    'status' => 409,
                ];
            }

            $assignment = DB::table('auditor_assignments')
                ->where(
                    'assignment_id',
                    $evaluation->assignment_id
                )
                ->lockForUpdate()
                ->first();

            if (
                $assignment === null
                || (int) $assignment->auditor_id !== $actorId
            ) {
                return [
                    'error' => true,
                    'message' => 'Evaluasi bukan bagian dari tugas auditor',
                    'status' => 403,
                ];
            }

            if (! in_array(
                $assignment->status,
                ['PENDING', 'IN_PROGRESS'],
                true
            )) {
                return [
                    'error' => true,
                    'message' => 'Penugasan sudah tidak aktif',
                    'status' => 409,
                ];
            }

            $submission = DB::table('submissions')
                ->where(
                    'submission_id',
                    $evaluation->submission_id
                )
                ->lockForUpdate()
                ->first();

            if ($submission === null) {
                return [
                    'error' => true,
                    'message' => 'Pengajuan tidak ditemukan',
                    'status' => 404,
                ];
            }

            if ($submission->status !== 'EVALUATION') {
                return [
                    'error' => true,
                    'message' => 'Pengajuan tidak berada pada tahap evaluasi',
                    'status' => 409,
                ];
            }

            $templateCriterionIds = DB::table(
                'evaluation_template_criteria'
            )
                ->where('template_id', $evaluation->template_id)
                ->pluck('criterion_id')
                ->map(fn ($id): int => (int) $id)
                ->sort()
                ->values();

            $detailCriterionIds = DB::table('evaluation_details')
                ->where(
                    'evaluation_id',
                    $evaluation->evaluation_id
                )
                ->lockForUpdate()
                ->pluck('criterion_id')
                ->map(fn ($id): int => (int) $id)
                ->sort()
                ->values();

            if (
                $templateCriterionIds->isEmpty()
                || $templateCriterionIds->all()
                    !== $detailCriterionIds->all()
            ) {
                return [
                    'error' => true,
                    'message' => 'Semua kriteria template harus dinilai',
                    'status' => 422,
                ];
            }

            $totalWeight = (float) DB::table(
                'evaluation_details'
            )
                ->where(
                    'evaluation_id',
                    $evaluation->evaluation_id
                )
                ->sum('weight');

            if (abs($totalWeight - 100.0) > 0.001) {
                return [
                    'error' => true,
                    'message' => 'Total bobot evaluasi harus 100',
                    'status' => 422,
                ];
            }

            $weightedScore = (float) DB::table(
                'evaluation_details'
            )
                ->where(
                    'evaluation_id',
                    $evaluation->evaluation_id
                )
                ->selectRaw(
                    'SUM(score * weight) AS weighted_score'
                )
                ->value('weighted_score');

            $now = now('UTC');

            $evaluation->update([
                'score' => round($weightedScore / 100, 2),
                'status' => 'COMPLETED',
                'evaluated_at' => $now,
            ]);

            DB::table('submissions')
                ->where(
                    'submission_id',
                    $evaluation->submission_id
                )
                ->update([
                    'status' => 'FINAL_REVIEW',
                    'current_stage' => 'DECISION',
                    'updated_at' => $now,
                ]);

            DB::table('submission_status_history')->insert([
                'submission_id' => $evaluation->submission_id,
                'changed_by' => $actorId,
                'status' => 'FINAL_REVIEW',
                'stage' => 'DECISION',
                'note' => 'Penilaian manual diselesaikan',
                'changed_at' => $now,
            ]);

            DB::table('audit_logs')->insert([
                'user_id' => $actorId,
                'submission_id' => $evaluation->submission_id,
                'action' => 'COMPLETE_MANUAL_SCORING',
                'entity_type' => 'evaluation',
                'entity_id' => $evaluation->evaluation_id,
                'description' => 'Penilaian manual diselesaikan',
                'created_at' => $now,
            ]);

            return [
                'error' => false,
                'evaluation' => $evaluation->fresh(),
                'submission_status' => 'FINAL_REVIEW',
            ];
        });
    }

    /**
     * @param list<array{
     *     criterion_id: int,
     *     score: int|float,
     *     note?: string|null,
     *     risk_flag?: string|null
     * }> $details
     * @return array{
     *     rows: list<array<string, mixed>>,
     *     score: float
     * }
     */
    private function prepareDetails(
        int $templateId,
        array $details
    ): array {
        $templateCriteria = DB::table(
            'evaluation_template_criteria'
        )
            ->where('template_id', $templateId)
            ->get([
                'criterion_id',
                'weight',
            ])
            ->keyBy(
                fn (object $criterion): int => (int) $criterion->criterion_id
            );

        if ($templateCriteria->isEmpty()) {
            throw new InvalidArgumentException(
                'Template tidak memiliki kriteria'
            );
        }

        $totalWeight = (float) $templateCriteria->sum(
            'weight'
        );

        if (abs($totalWeight - 100.0) > 0.001) {
            throw new InvalidArgumentException(
                'Total bobot template harus 100'
            );
        }

        $rows = [];
        $weightedScore = 0.0;
        $usedCriteria = [];

        foreach ($details as $detail) {
            $criterionId = (int) $detail['criterion_id'];

            if (isset($usedCriteria[$criterionId])) {
                throw new InvalidArgumentException(
                    'Kriteria evaluasi tidak boleh duplikat'
                );
            }

            $templateCriterion = $templateCriteria->get(
                $criterionId
            );

            if ($templateCriterion === null) {
                throw new InvalidArgumentException(
                    "Kriteria {$criterionId} tidak termasuk template"
                );
            }

            $score = (float) $detail['score'];
            $weight = (float) $templateCriterion->weight;

            if ($score < 0 || $score > 100) {
                throw new InvalidArgumentException(
                    'Skor harus berada di antara 0 dan 100'
                );
            }

            $weightedScore += $score * $weight;
            $usedCriteria[$criterionId] = true;

            $rows[] = [
                'criterion_id' => $criterionId,
                'score' => $score,
                'weight' => $weight,
                'note' => $detail['note'] ?? null,
                'risk_flag' => $detail['risk_flag'] ?? null,
            ];
        }

        return [
            'rows' => $rows,
            'score' => round($weightedScore / 100, 2),
        ];
    }
}
