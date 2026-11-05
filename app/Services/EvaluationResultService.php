<?php

namespace App\Services;

use App\Models\Evaluation;
use DomainException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

class EvaluationResultService
{
    /**
     * @param array{
     *     confidence?: float|null,
     *     recommendation?: string|null,
     *     details: list<array{
     *         criterion_id: int,
     *         score: int|float,
     *         note?: string|null,
     *         risk_flag?: string|null
     *     }>
     * } $result
     * @param  array<string, mixed>  $rawResponse
     */
    public function saveAiDraft(
        int $submissionId,
        int $templateId,
        array $result,
        array $rawResponse,
        string $modelName,
        string $modelVersion,
        float $inferenceDurationSec
    ): Evaluation {
        return DB::transaction(function () use (
            $submissionId,
            $templateId,
            $result,
            $rawResponse,
            $modelName,
            $modelVersion,
            $inferenceDurationSec
        ): Evaluation {
            $submission = DB::table('submissions')
                ->where('submission_id', $submissionId)
                ->lockForUpdate()
                ->first([
                    'submission_id',
                    'status',
                ]);

            if ($submission === null) {
                throw new DomainException(
                    'Pengajuan tidak ditemukan'
                );
            }

            if ($submission->status !== 'EVALUATION') {
                throw new DomainException(
                    'Pengajuan belum berada pada tahap evaluasi'
                );
            }

            $templateCriteria = DB::table(
                'evaluation_template_criteria'
            )
                ->where('template_id', $templateId)
                ->orderBy('sort_order')
                ->get([
                    'criterion_id',
                    'weight',
                ]);

            if ($templateCriteria->isEmpty()) {
                throw new InvalidArgumentException(
                    'Template tidak memiliki kriteria'
                );
            }

            $details = collect($result['details'] ?? []);

            foreach ($details as $detail) {
                if (
                    ! is_array($detail)
                    || ! isset(
                        $detail['criterion_id'],
                        $detail['score']
                    )
                ) {
                    throw new InvalidArgumentException(
                        'Format detail evaluasi tidak valid'
                    );
                }
            }

            $detailsByCriterion = $details->keyBy(
                fn (array $detail): int => (int) $detail['criterion_id']
            );

            if (
                $detailsByCriterion->count()
                !== $templateCriteria->count()
            ) {
                throw new InvalidArgumentException(
                    'Detail evaluasi harus sesuai seluruh kriteria template'
                );
            }

            $detailRows = [];
            $weightedScore = 0.0;
            $totalWeight = 0.0;

            foreach ($templateCriteria as $templateCriterion) {
                $criterionId = (int) $templateCriterion->criterion_id;
                $detail = $detailsByCriterion->get($criterionId);

                if ($detail === null) {
                    throw new InvalidArgumentException(
                        "Kriteria {$criterionId} tidak ditemukan pada hasil AI"
                    );
                }

                $score = (float) $detail['score'];
                $weight = (float) $templateCriterion->weight;

                if ($score < 0 || $score > 100) {
                    throw new InvalidArgumentException(
                        'Skor kriteria harus berada di antara 0 dan 100'
                    );
                }

                $weightedScore += $score * $weight;
                $totalWeight += $weight;

                $detailRows[] = [
                    'criterion_id' => $criterionId,
                    'score' => $score,
                    'weight' => $weight,
                    'note' => $detail['note'] ?? null,
                    'risk_flag' => $detail['risk_flag'] ?? null,
                ];
            }

            if (abs($totalWeight - 100.0) > 0.001) {
                throw new InvalidArgumentException(
                    'Total bobot template harus 100'
                );
            }

            $confidence = isset($result['confidence'])
                ? (float) $result['confidence']
                : null;

            if (
                $confidence !== null
                && ($confidence < 0 || $confidence > 1)
            ) {
                throw new InvalidArgumentException(
                    'Confidence harus berada di antara 0 dan 1'
                );
            }

            if ($inferenceDurationSec < 0) {
                throw new InvalidArgumentException(
                    'Durasi inferensi tidak boleh negatif'
                );
            }

            $assignmentId = DB::table('auditor_assignments')
                ->where('submission_id', $submissionId)
                ->whereIn('status', [
                    'PENDING',
                    'IN_PROGRESS',
                ])
                ->value('assignment_id');

            $evaluation = Evaluation::query()
                ->where('submission_id', $submissionId)
                ->where('type', 'AI')
                ->lockForUpdate()
                ->first();

            if ($evaluation?->status === 'COMPLETED') {
                throw new DomainException(
                    'Evaluasi AI yang sudah selesai tidak dapat dibuat ulang'
                );
            }

            $evaluationData = [
                'submission_id' => $submissionId,
                'assignment_id' => $assignmentId,
                'template_id' => $templateId,
                'evaluator_id' => null,
                'type' => 'AI',
                'status' => 'DRAFT',
                'rejected_at' => null,
                'rejection_note' => null,
                'score' => round($weightedScore / 100, 2),
                'confidence' => $confidence,
                'recommendation' => $result['recommendation'] ?? null,
                'raw_response' => $rawResponse,
                'model_name' => $modelName,
                'model_version' => $modelVersion,
                'inference_duration_sec' => $inferenceDurationSec,
                'evaluated_at' => null,
            ];

            if ($evaluation === null) {
                $evaluation = Evaluation::query()->create(
                    $evaluationData
                );
            } else {
                $evaluation->fill($evaluationData);
                $evaluation->save();
                $evaluation->details()->delete();
            }

            $evaluation->details()->createMany($detailRows);

            DB::table('audit_logs')->insert([
                'user_id' => auth()->id(),
                'submission_id' => $submissionId,
                'action' => 'AI_SCORING',
                'entity_type' => 'evaluation',
                'entity_id' => $evaluation->evaluation_id,
                'description' => 'Draft evaluasi AI disimpan',
                'created_at' => now('UTC'),
            ]);

            return $evaluation->fresh([
                'details.criterion',
            ]);
        });
    }
}
