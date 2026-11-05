<?php

namespace App\Http\Controllers\Api;

use App\Http\Requests\TriggerAiEvaluationRequest;
use App\Models\Evaluation;
use App\Models\EvaluationTemplate;
use App\Services\EvaluationResultService;
use App\Services\LlmScoringService;
use DomainException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use InvalidArgumentException;
use UnexpectedValueException;

class AiEvaluationController extends ApiController
{
    public function __invoke(
        TriggerAiEvaluationRequest $request,
        int $id,
        LlmScoringService $llm,
        EvaluationResultService $results
    ): JsonResponse {
        $user = $request->user();

        if ($user->role?->name !== 'auditor') {
            return $this->error('Akses ditolak', [], 403);
        }

        $submission = DB::table('submissions')->where('submission_id', $id)->first();

        if ($submission === null) {
            return $this->error('Pengajuan tidak ditemukan', [], 404);
        }

        $assignment = DB::table('auditor_assignments')
            ->where('submission_id', $id)
            ->where('auditor_id', $user->getAuthIdentifier())
            ->whereIn('status', ['PENDING', 'IN_PROGRESS'])
            ->first();

        if ($assignment === null) {
            return $this->error('Pengajuan tidak ditugaskan kepada auditor', [], 403);
        }

        if ($submission->status !== 'EVALUATION') {
            return $this->error('Pengajuan tidak berada pada tahap evaluasi', [], 409);
        }

        $template = EvaluationTemplate::query()
            ->whereKey($request->validated('template_id'))
            ->where('job_type_id', $submission->job_type_id)
            ->where('is_active', true)
            ->first();

        if ($template === null) {
            return $this->error('Template harus aktif dan sesuai jenis pekerjaan', [], 422);
        }

        $criteria = $template->criteria()->orderByPivot('sort_order')->get();

        if ($criteria->isEmpty() || abs($criteria->sum('pivot.weight') - 100.0) > 0.001) {
            return $this->error('Template harus memiliki kriteria dengan total bobot 100', [], 422);
        }

        if (Validator::make(config('services.llm'), [
            'scoring_url' => ['required', 'url:http,https'],
            'api_token' => ['required', 'string'],
            'timeout' => ['required', 'integer', 'between:1,300'],
        ])->fails()) {
            return $this->error('Layanan LLM belum dikonfigurasi dengan benar', [], 503);
        }

        $lock = Cache::lock('ai-scoring:submission:'.$id, config('services.llm.timeout') + 30);

        if (! $lock->get()) {
            return $this->error('Auto-scoring pengajuan sedang diproses', [], 409);
        }

        try {
            if (Evaluation::query()->where('submission_id', $id)
                ->where('type', 'AI')->where('status', 'COMPLETED')->exists()) {
                return $this->error('Evaluasi AI yang sudah selesai tidak dapat dibuat ulang', [], 409);
            }

            // shortcut: teks berasal dari auditor, gunakan dokumen tersimpan saat modul unggah tersedia.
            $startedAt = hrtime(true);
            $result = $llm->score([
                'submission' => [
                    'submission_id' => $id,
                    'submission_no' => $submission->submission_no,
                    'job_type_id' => $submission->job_type_id,
                    'project_name' => $submission->project_name,
                    'project_location' => $submission->project_location,
                ],
                'template' => [
                    'template_id' => $template->template_id,
                    'name' => $template->name,
                    'version' => $template->version,
                    'criteria' => $criteria->map(fn ($criterion): array => [
                        'criterion_id' => $criterion->criterion_id,
                        'name' => $criterion->name,
                        'description' => $criterion->description,
                        'weight' => (float) $criterion->pivot->weight,
                    ])->all(),
                ],
                'documents' => $request->validated('documents'),
            ]);
            $duration = (hrtime(true) - $startedAt) / 1_000_000_000;

            $evaluation = DB::transaction(function () use ($id, $assignment, $template, $result, $duration, $results): Evaluation {
                DB::table('submissions')->where('submission_id', $id)->lockForUpdate()->first();
                $activeAssignment = DB::table('auditor_assignments')
                    ->where('assignment_id', $assignment->assignment_id)
                    ->where('auditor_id', $assignment->auditor_id)
                    ->whereIn('status', ['PENDING', 'IN_PROGRESS'])
                    ->lockForUpdate()->first();

                if ($activeAssignment === null) {
                    throw new DomainException('Penugasan auditor berubah selama auto-scoring');
                }

                return $results->saveAiDraft(
                    $id, $template->template_id, $result, $result,
                    $result['model_name'], $result['model_version'], $duration
                );
            });

            return $this->success([
                'evaluation_id' => $evaluation->evaluation_id,
                'submission_id' => $evaluation->submission_id,
                'type' => $evaluation->type,
                'status' => $evaluation->status,
                'score' => (float) $evaluation->score,
                'confidence' => $evaluation->confidence === null ? null : (float) $evaluation->confidence,
            ], 'Hasil auto-scoring berhasil disimpan sebagai draft');
        } catch (ConnectionException) {
            return $this->error('Layanan LLM tidak dapat dihubungi atau melewati batas waktu', [], 504);
        } catch (UnexpectedValueException $exception) {
            return $this->error($exception->getMessage(), [], 502);
        } catch (DomainException|InvalidArgumentException $exception) {
            return $this->error($exception->getMessage(), [], 409);
        } finally {
            $lock->release();
        }
    }
}
