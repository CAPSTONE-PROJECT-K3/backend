<?php

namespace App\Http\Controllers\Api;

use App\Http\Requests\ApproveAiEvaluationRequest;
use App\Http\Requests\CompleteManualEvaluationRequest;
use App\Http\Requests\ShowEvaluationRequest;
use App\Http\Requests\StoreManualEvaluationRequest;
use App\Http\Requests\UpdateManualEvaluationRequest;
use App\Models\Evaluation;
use App\Models\EvaluationDetail;
use App\Services\FinalScoreCalculator;
use App\Services\ManualEvaluationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

class EvaluationController extends ApiController
{
    public function __construct(
        private readonly FinalScoreCalculator $finalScoreCalculator,
        private readonly ManualEvaluationService $manualEvaluationService
    ) {}

    public function storeManual(
        StoreManualEvaluationRequest $request,
        int $id
    ): JsonResponse {
        $user = $request->user();

        if ($user === null) {
            return $this->error(
                'Autentikasi diperlukan',
                [],
                401
            );
        }

        if ($user->role !== 'auditor') {
            return $this->error(
                'Akses ditolak',
                [],
                403
            );
        }

        try {
            $result = $this->manualEvaluationService
                ->createDraft(
                    $id,
                    (int) $user->getAuthIdentifier(),
                    $request->validated()
                );
        } catch (InvalidArgumentException $exception) {
            return $this->error(
                $exception->getMessage(),
                [],
                422
            );
        }

        if ($result['error']) {
            return $this->error(
                $result['message'],
                [],
                $result['status']
            );
        }

        $evaluation = $result['evaluation'];

        return $this->success(
            [
                'evaluation_id' => $evaluation->evaluation_id,
                'submission_id' => $evaluation->submission_id,
                'type' => $evaluation->type,
                'status' => $evaluation->status,
                'score' => (float) $evaluation->score,
                'evaluator_id' => $evaluation->evaluator_id,
            ],
            'Penilaian manual berhasil disimpan sebagai draft',
            201
        );
    }

    public function updateManual(
        UpdateManualEvaluationRequest $request,
        int $id
    ): JsonResponse {
        $user = $request->user();

        if ($user === null) {
            return $this->error(
                'Autentikasi diperlukan',
                [],
                401
            );
        }

        if ($user->role !== 'auditor') {
            return $this->error(
                'Akses ditolak',
                [],
                403
            );
        }

        try {
            $result = $this->manualEvaluationService
                ->updateDraft(
                    $id,
                    (int) $user->getAuthIdentifier(),
                    $request->validated()
                );
        } catch (InvalidArgumentException $exception) {
            return $this->error(
                $exception->getMessage(),
                [],
                422
            );
        }

        if ($result['error']) {
            return $this->error(
                $result['message'],
                [],
                $result['status']
            );
        }

        $evaluation = $result['evaluation'];

        return $this->success(
            [
                'evaluation_id' => $evaluation->evaluation_id,
                'type' => $evaluation->type,
                'status' => $evaluation->status,
                'score' => (float) $evaluation->score,
                'updated_at' => $evaluation->updated_at
                    ?->utc()
                    ->toIso8601String(),
            ],
            'Penilaian manual berhasil diperbarui'
        );
    }

    public function completeManual(
        CompleteManualEvaluationRequest $request,
        int $id
    ): JsonResponse {
        $user = $request->user();

        if ($user === null) {
            return $this->error(
                'Autentikasi diperlukan',
                [],
                401
            );
        }

        if ($user->role !== 'auditor') {
            return $this->error(
                'Akses ditolak',
                [],
                403
            );
        }

        $result = $this->manualEvaluationService
            ->completeDraft(
                $id,
                (int) $user->getAuthIdentifier()
            );

        if ($result['error']) {
            return $this->error(
                $result['message'],
                [],
                $result['status']
            );
        }

        $evaluation = $result['evaluation'];

        return $this->success(
            [
                'evaluation_id' => $evaluation->evaluation_id,
                'type' => $evaluation->type,
                'status' => $evaluation->status,
                'score' => (float) $evaluation->score,
                'evaluated_at' => $evaluation->evaluated_at
                    ?->utc()
                    ->toIso8601String(),
                'submission_status' => $result['submission_status'],
            ],
            'Penilaian manual diselesaikan'
        );
    }

    public function show(
        ShowEvaluationRequest $request,
        int $id
    ): JsonResponse {
        $evaluation = Evaluation::query()
            ->with([
                'assignment:assignment_id,auditor_id',
                'evaluator:id,name',
                'details.criterion:criterion_id,name',
            ])
            ->withCount('findings')
            ->whereKey($id)
            ->first();

        if ($evaluation === null) {
            return $this->error(
                'Evaluasi tidak ditemukan',
                [],
                404
            );
        }

        $includeRaw = $request->boolean('include_raw');

        if ($includeRaw) {
            $user = $request->user();

            $isAdmin = $user?->role === 'admin';

            $isAssignedAuditor = $user !== null
                && $user->role === 'auditor'
                && $evaluation->assignment !== null
                && (int) $evaluation->assignment->auditor_id
                    === (int) $user->getAuthIdentifier();

            if (! $isAdmin && ! $isAssignedAuditor) {
                return $this->error(
                    'Akses raw response ditolak',
                    [],
                    403
                );
            }
        }

        $details = $evaluation->details
            ->sortBy('evaluation_detail_id')
            ->map(
                fn (EvaluationDetail $detail): array => [
                    'criterion_id' => $detail->criterion_id,
                    'name' => $detail->criterion?->name,
                    'score' => (float) $detail->score,
                    'weight' => (float) $detail->weight,
                    'note' => $detail->note,
                    'risk_flag' => $detail->risk_flag,
                ]
            )
            ->values()
            ->all();

        $data = [
            'evaluation_id' => $evaluation->evaluation_id,
            'submission_id' => $evaluation->submission_id,
            'type' => $evaluation->type,
            'evaluator' => $evaluation->evaluator === null
                ? null
                : [
                    'user_id' => $evaluation->evaluator->id,
                    'name' => $evaluation->evaluator->name,
                ],
            'status' => $evaluation->status,
            'score' => $evaluation->score !== null
                ? (float) $evaluation->score
                : null,
            'confidence' => $evaluation->confidence !== null
                ? (float) $evaluation->confidence
                : null,
            'recommendation' => $evaluation->recommendation,
            'model_name' => $evaluation->model_name,
            'model_version' => $evaluation->model_version,
            'inference_duration_sec' => $evaluation->inference_duration_sec !== null
                    ? (float) $evaluation->inference_duration_sec
                    : null,
            'details' => $details,
            'findings_count' => $evaluation->findings_count,
            'evaluated_at' => $evaluation->evaluated_at
                ?->utc()
                ->toIso8601String(),
        ];

        if ($includeRaw) {
            $data['raw_response'] = $evaluation->raw_response;
        }

        return $this->success($data);
    }

    public function indexBySubmission(int $id): JsonResponse
    {
        $submissionExists = DB::table('submissions')
            ->where('submission_id', $id)
            ->exists();

        if (! $submissionExists) {
            return $this->error(
                'Pengajuan tidak ditemukan',
                [],
                404
            );
        }

        $evaluations = Evaluation::query()
            ->where('submission_id', $id)
            ->get([
                'evaluation_id',
                'submission_id',
                'type',
                'status',
                'score',
            ])
            ->sortBy(
                fn (Evaluation $evaluation): int => $evaluation->type === 'AI' ? 0 : 1
            )
            ->values();

        $completedAi = $evaluations->first(
            fn (Evaluation $evaluation): bool => $evaluation->type === 'AI'
                && $evaluation->status === 'COMPLETED'
        );

        $completedManual = $evaluations->first(
            fn (Evaluation $evaluation): bool => $evaluation->type === 'HUMAN'
                && $evaluation->status === 'COMPLETED'
        );

        $aiScore = $completedAi !== null
            && $completedAi->score !== null
                ? (float) $completedAi->score
                : null;

        $manualScore = $completedManual !== null
            && $completedManual->score !== null
                ? (float) $completedManual->score
                : null;

        $scorePreview = $this->finalScoreCalculator->calculate(
            $aiScore,
            $manualScore
        );

        return $this->success([
            'submission_id' => $id,
            'evaluations' => $evaluations
                ->map(
                    fn (Evaluation $evaluation): array => [
                        'evaluation_id' => $evaluation->evaluation_id,
                        'type' => $evaluation->type,
                        'status' => $evaluation->status,
                        'score' => $evaluation->score !== null
                            ? (float) $evaluation->score
                            : null,
                    ]
                )
                ->all(),
            'score_preview' => $scorePreview,
        ]);
    }

    public function approve(
        ApproveAiEvaluationRequest $request,
        int $id
    ): JsonResponse {
        $user = $request->user();

        if ($user === null) {
            return $this->error(
                'Autentikasi diperlukan',
                [],
                401
            );
        }

        if ($user->role !== 'auditor') {
            return $this->error(
                'Akses ditolak',
                [],
                403
            );
        }

        $data = $request->validated();
        $actorId = (int) $user->getAuthIdentifier();

        $result = DB::transaction(function () use (
            $id,
            $data,
            $actorId
        ): array {
            $evaluation = Evaluation::query()
                ->whereKey($id)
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
                $evaluation->type !== 'AI'
                || $evaluation->status !== 'DRAFT'
            ) {
                return [
                    'error' => true,
                    'message' => 'Hanya draft evaluasi AI yang dapat disetujui',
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

            $now = now('UTC');

            $evaluation->update([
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
                    'updated_at' => $now,
                ]);

            DB::table('submission_status_history')->insert([
                'submission_id' => $evaluation->submission_id,
                'changed_by' => $actorId,
                'status' => 'FINAL_REVIEW',
                'note' => $data['note'] ?? null,
                'changed_at' => $now,
            ]);

            DB::table('audit_logs')->insert([
                'user_id' => $actorId,
                'submission_id' => $evaluation->submission_id,
                'action' => 'APPROVE_AI_SCORING',
                'entity_type' => 'evaluation',
                'entity_id' => $evaluation->evaluation_id,
                'description' => $data['note']
                    ?? 'Hasil auto-scoring disetujui',
                'created_at' => $now,
            ]);

            return [
                'error' => false,
                'evaluation' => $evaluation->fresh(),
            ];
        });

        if ($result['error']) {
            return $this->error(
                $result['message'],
                [],
                $result['status']
            );
        }

        $evaluation = $result['evaluation'];

        return $this->success(
            [
                'evaluation_id' => $evaluation->evaluation_id,
                'type' => $evaluation->type,
                'status' => $evaluation->status,
                'score' => (float) $evaluation->score,
                'evaluated_at' => $evaluation->evaluated_at
                    ?->utc()
                    ->toIso8601String(),
            ],
            'Hasil auto-scoring disetujui'
        );
    }
}
