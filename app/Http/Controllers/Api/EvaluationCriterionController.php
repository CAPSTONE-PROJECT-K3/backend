<?php

namespace App\Http\Controllers\Api;

use App\Models\EvaluationCriterion;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class EvaluationCriterionController extends ApiController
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
            'evaluation_type' => ['sometimes', 'nullable', Rule::in(['HUMAN', 'AI'])],
            'is_active' => [
                'sometimes',
                Rule::in(['true', 'false', '1', '0', true, false, 1, 0]),
            ],
        ]);

        $query = EvaluationCriterion::query();

        if (array_key_exists('evaluation_type', $filters)) {
            $query->where('evaluation_type', $filters['evaluation_type']);
        }

        if (array_key_exists('is_active', $filters)) {
            $query->where('is_active', $request->boolean('is_active'));
        }

        $data = $query
            ->orderBy('criterion_id')
            ->get()
            ->map(fn (EvaluationCriterion $criterion) => [
                'criterion_id' => $criterion->criterion_id,
                'name' => $criterion->name,
                'evaluation_type' => $criterion->evaluation_type,
                'description' => $criterion->description,
                'is_active' => (bool) $criterion->is_active,
            ])
            ->values();

        return $this->success($data);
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
            'name' => 'required|string|max:255',
            'evaluation_type' => ['sometimes', 'nullable', Rule::in(['HUMAN', 'AI'])],
            'description' => 'nullable|string',
            'is_active' => 'prohibited',
        ]);

        $criterion = EvaluationCriterion::create([
            ...$data,
            'is_active' => $data['is_active'] ?? true,
        ]);

        return $this->success([
            'criterion_id' => $criterion->criterion_id,
            'name' => $criterion->name,
            'evaluation_type' => $criterion->evaluation_type,
            'is_active' => (bool) $criterion->is_active,
        ], 'Kriteria berhasil dibuat', 201);
    }

    public function update(
        Request $request,
        int $id
    ) {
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
        $criterion = EvaluationCriterion::query()->find($id);

        if ($criterion === null) {
            return $this->error(
                'Kriteria tidak ditemukan',
                [],
                404
            );
        }

        $data = $request->validate([
            'name' => 'sometimes|required|string|max:255',
            'evaluation_type' => ['sometimes', 'nullable', Rule::in(['HUMAN', 'AI'])],
            'description' => 'sometimes|nullable|string',
            'is_active' => 'sometimes|boolean',
        ]);

        $criterion->update($data);

        return $this->success([
            'criterion_id' => $criterion->criterion_id,
            'name' => $criterion->name,
            'evaluation_type' => $criterion->evaluation_type,
            'is_active' => (bool) $criterion->is_active,
        ], 'Kriteria berhasil diperbarui');
    }
}
