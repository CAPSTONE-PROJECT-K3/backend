<?php

namespace App\Http\Controllers\Api;

use App\Models\EvaluationTemplate;
use App\Models\JobType;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class ContractEvaluationTemplateController extends ApiController
{
    public function index(Request $request)
    {
        $user = $request->user();

        if ($user === null) {
            return $this->error(
                'Autentikasi diperlukan',
                [],
                401
            );
        }

        if (! in_array($user->role?->name, ['admin', 'auditor'], true)) {
            return $this->error(
                'Akses ditolak',
                [],
                403
            );
        }
        $filters = $request->validate([
            'job_type_id' => 'sometimes|integer',
            'is_active' => [
                'sometimes',
                Rule::in(['true', 'false', '1', '0', true, false, 1, 0]),
            ],
        ]);

        $query = EvaluationTemplate::query()->withCount('criteria');

        if (array_key_exists('job_type_id', $filters)) {
            $query->where('job_type_id', $filters['job_type_id']);
        }

        if (array_key_exists('is_active', $filters)) {
            $query->where('is_active', $request->boolean('is_active'));
        }

        $data = $query
            ->orderBy('template_id')
            ->get()
            ->map(fn (EvaluationTemplate $template) => [
                'template_id' => $template->template_id,
                'job_type_id' => $template->job_type_id,
                'name' => $template->name,
                'version' => (int) $template->version,
                'is_active' => (bool) $template->is_active,
                'total_criteria' => (int) $template->criteria_count,
            ])
            ->values();

        return $this->success($data);
    }

    public function show(Request $request, int $id)
    {
        $user = $request->user();

        if ($user === null) {
            return $this->error(
                'Autentikasi diperlukan',
                [],
                401
            );
        }

        if (! in_array($user->role?->name, ['admin', 'auditor'], true)) {
            return $this->error(
                'Akses ditolak',
                [],
                403
            );
        }

        $evaluationTemplate = EvaluationTemplate::query()->find($id);

        if ($evaluationTemplate === null) {
            return $this->error(
                'Template evaluasi tidak ditemukan',
                [],
                404
            );
        }

        $evaluationTemplate->load('criteria');

        return $this->success($this->templateData($evaluationTemplate));
    }

    public function store(Request $request)
    {
        $user = $request->user();

        if ($user === null) {
            return $this->error(
                'Autentikasi diperlukan',
                [],
                401
            );
        }

        if ($user->role?->name !== 'admin') {
            return $this->error(
                'Akses ditolak',
                [],
                403
            );
        }
        $data = $request->validate([
            'job_type_id' => [
                'required',
                'integer',
                Rule::exists('job_types', 'job_type_id')
                    ->where('is_active', true),
            ],
            'name' => 'required|string|max:255',
            'version' => 'prohibited',
            'is_active' => 'prohibited',
            'criteria' => 'required|array|min:1',
            'criteria.*.criterion_id' => [
                'required',
                'integer',
                'distinct',
                Rule::exists('evaluation_criteria', 'criterion_id')
                    ->where('is_active', true),
            ],
            'criteria.*.weight' => [
                'required',
                'numeric',
                'gt:0',
                'lte:100',
                'decimal:0,2',
            ],
            'criteria.*.sort_order' => [
                'required',
                'integer',
                'min:1',
                'distinct',
            ],
        ]);

        $weightTotal = collect($data['criteria'])
            ->sum(fn (array $criterion) => $this->weightInHundredths($criterion['weight']));

        if ($weightTotal !== 10000) {
            return $this->error(
                'Total bobot kriteria harus sama dengan 100%.',
                [[
                    'field' => 'criteria',
                    'message' => 'Total bobot kriteria harus sama dengan 100%.',
                ]]
            );
        }

        $template = DB::transaction(function () use ($data) {
            JobType::query()
                ->whereKey($data['job_type_id'])
                ->lockForUpdate()
                ->firstOrFail();

            $nextVersion = ((int) EvaluationTemplate::query()
                ->where('job_type_id', $data['job_type_id'])
                ->max('version')) + 1;

            EvaluationTemplate::query()
                ->where('job_type_id', $data['job_type_id'])
                ->update(['is_active' => false]);

            $template = EvaluationTemplate::create([
                'job_type_id' => $data['job_type_id'],
                'name' => $data['name'],
                'version' => $nextVersion,
                'is_active' => true,
            ]);

            $criteriaData = [];

            foreach ($data['criteria'] as $criterion) {
                $criteriaData[$criterion['criterion_id']] = [
                    'weight' => $criterion['weight'],
                    'sort_order' => $criterion['sort_order'],
                ];
            }

            $template->criteria()->sync($criteriaData);

            return $template->load('criteria');
        });

        return $this->success(
            $this->templateData($template),
            'Template berhasil dibuat',
            201
        );
    }

    public function status(Request $request, string $id): JsonResponse
    {
        $user = $request->user();

        if ($user === null) {
            return $this->error(
                'Autentikasi diperlukan',
                [],
                401
            );
        }

        if ($user->role?->name !== 'admin') {
            return $this->error(
                'Akses ditolak',
                [],
                403
            );
        }
        $evaluationTemplate = EvaluationTemplate::query()->findOrFail($id);

        $data = $request->validate([
            'is_active' => 'required|boolean',
        ]);

        DB::transaction(function () use ($evaluationTemplate, $data) {
            if ($data['is_active']) {
                EvaluationTemplate::query()
                    ->where('job_type_id', $evaluationTemplate->job_type_id)
                    ->where('template_id', '!=', $evaluationTemplate->template_id)
                    ->update(['is_active' => false]);
            }

            $evaluationTemplate->update([
                'is_active' => $data['is_active'],
            ]);
        });

        return $this->success([
            'template_id' => $evaluationTemplate->template_id,
            'is_active' => (bool) $evaluationTemplate->fresh()->is_active,
        ], 'Status template diperbarui');
    }

    private function templateData(EvaluationTemplate $template): array
    {
        return [
            'template_id' => $template->template_id,
            'job_type_id' => $template->job_type_id,
            'name' => $template->name,
            'version' => (int) $template->version,
            'is_active' => (bool) $template->is_active,
            'criteria' => $template->criteria
                ->sortBy(fn ($criterion) => $criterion->pivot->sort_order)
                ->values()
                ->map(fn ($criterion) => [
                    'criterion_id' => $criterion->criterion_id,
                    'name' => $criterion->name,
                    'weight' => (float) $criterion->pivot->weight,
                    'sort_order' => (int) $criterion->pivot->sort_order,
                ])
                ->all(),
        ];
    }

    private function weightInHundredths(int|float|string $weight): int
    {
        return (int) round(((float) $weight) * 100);
    }
}
