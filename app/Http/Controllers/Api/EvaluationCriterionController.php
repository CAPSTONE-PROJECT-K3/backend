<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\EvaluationCriterion;
use Illuminate\Http\Request;

class EvaluationCriterionController extends Controller
{
    public function index()
    {
        return response()->json(
            EvaluationCriterion::orderBy('criterion_id')
                ->paginate(10)
        );
    }

    public function store(Request $request)
    {
        $data = $request->validate([
            'name' => 'required|string|max:255',
            'evaluation_type' => 'required|string|max:255',
            'description' => 'nullable|string',
            'is_active' => 'sometimes|boolean',
        ]);

        $criterion = EvaluationCriterion::create($data);

        return response()->json([
            'message' => 'Criterion created successfully',
            'data' => $criterion,
        ], 201);
    }

    public function show(EvaluationCriterion $criterion)
    {
        return response()->json([
            'data' => $criterion,
        ]);
    }

    public function update(
        Request $request,
        EvaluationCriterion $criterion
    ) {
        $data = $request->validate([
            'name' => 'sometimes|required|string|max:255',
            'evaluation_type' => 'sometimes|required|string|max:255',
            'description' => 'sometimes|nullable|string',
            'is_active' => 'sometimes|boolean',
        ]);

        $criterion->update($data);

        return response()->json([
            'message' => 'Criterion updated successfully',
            'data' => $criterion,
        ]);
    }
}