<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\EvaluationTemplate;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class EvaluationTemplateController extends Controller
{
    public function index()
    {
        $templates = EvaluationTemplate::with([
            'jobType',
            'criteria'
        ])
            ->orderBy('template_id')
            ->paginate(10);

        return response()->json($templates);
    }

    public function store(Request $request)
    {
        $data = $request->validate([
            'job_type_id' => [
                'required',
                'integer',
                Rule::exists('job_types', 'job_type_id')
                    ->where('is_active', true),
            ],
            'name' => 'required|string|max:255',
            'version' => 'sometimes|integer|min:1',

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
        ]);

        $template = DB::transaction(function () use ($data) {
            $template = EvaluationTemplate::create([
                'job_type_id' => $data['job_type_id'],
                'name' => $data['name'],
                'version' => $data['version'] ?? 1,
                'is_active' => false,
            ]);

            $criteriaData = [];

            foreach ($data['criteria'] as $index => $criterion) {
                $criteriaData[$criterion['criterion_id']] = [
                    'weight' => $criterion['weight'],
                    'sort_order' => $index + 1,
                ];
            }

            $template->criteria()->sync($criteriaData);

            return $template;
        });

        return response()->json([
            'message' => 'Evaluation template created successfully',
            'data' => $template->load(['jobType', 'criteria']),
        ], 201);
    }

    public function show(EvaluationTemplate $evaluationTemplate)
    {
        return response()->json([
            'data' => $evaluationTemplate->load([
                'jobType',
                'criteria'
            ]),
        ]);
    }

    public function update(
        Request $request,
        EvaluationTemplate $evaluationTemplate
    ) {
        if ($evaluationTemplate->is_active) {
            return response()->json([
                'message' => 'Deactivate the template before editing.',
            ], 409);
        }

        $data = $request->validate([
            'job_type_id' => [
                'sometimes',
                'required',
                'integer',
                Rule::exists('job_types', 'job_type_id')
                    ->where('is_active', true),
            ],
            'name' => 'sometimes|required|string|max:255',
            'version' => 'sometimes|integer|min:1',
            'is_active' => 'prohibited',

            'criteria' => 'sometimes|array|min:1',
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
        ]);

        DB::transaction(function () use ($evaluationTemplate, $data) {
            $attributes = collect($data)->only([
                'job_type_id',
                'name',
                'version',
            ])->all();

            $evaluationTemplate->update($attributes);

            if (array_key_exists('criteria', $data)) {
                $criteriaData = [];

                foreach ($data['criteria'] as $index => $criterion) {
                    $criteriaData[$criterion['criterion_id']] = [
                        'weight' => $criterion['weight'],
                        'sort_order' => $index + 1,
                    ];
                }

                $evaluationTemplate->criteria()->sync($criteriaData);
            }
        });

        return response()->json([
            'message' => 'Evaluation template updated successfully',
            'data' => $evaluationTemplate->refresh()
                ->load(['jobType', 'criteria']),
        ]);
    }

    public function activate(EvaluationTemplate $evaluationTemplate)
    {
        $evaluationTemplate->load(['jobType', 'criteria']);

        if (!$evaluationTemplate->jobType?->is_active) {
            return response()->json([
                'message' => 'Job type is inactive.',
            ], 422);
        }

        if ($evaluationTemplate->criteria->isEmpty()) {
            return response()->json([
                'message' => 'Template must have at least one criterion.',
            ], 422);
        }

        if ($evaluationTemplate->criteria->contains(
            fn ($criterion) => !$criterion->is_active
        )) {
            return response()->json([
                'message' => 'Template contains inactive criteria.',
            ], 422);
        }

        // Convert percentage weights to hundredths
        // to avoid floating-point summation errors.
        $totalWeight = $evaluationTemplate->criteria->sum(
            fn ($criterion) =>
                (int) round(((float) $criterion->pivot->weight) * 100)
        );

        if ($totalWeight !== 10000) {
            return response()->json([
                'message' => 'Total criterion weight must equal 100%.',
            ], 422);
        }

        $evaluationTemplate->update([
            'is_active' => true,
        ]);

        return response()->json([
            'message' => 'Evaluation template activated successfully',
            'data' => $evaluationTemplate->refresh()
                ->load(['jobType', 'criteria']),
        ]);
    }

    public function deactivate(EvaluationTemplate $evaluationTemplate)
    {
        $evaluationTemplate->update([
            'is_active' => false,
        ]);

        return response()->json([
            'message' => 'Evaluation template deactivated successfully',
            'data' => $evaluationTemplate->refresh(),
        ]);
    }

}