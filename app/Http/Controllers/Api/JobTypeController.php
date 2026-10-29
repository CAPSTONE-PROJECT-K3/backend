<?php

namespace App\Http\Controllers\Api;

use App\Models\JobType;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class JobTypeController extends ApiController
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

        if (! in_array(
            $user->role?->name,
            ['admin', 'auditor', 'contractor'],
            true
        )) {
            return $this->error(
                'Akses ditolak',
                [],
                403
            );
        }
        $filters = $request->validate([
            'is_active' => [
                'sometimes',
                Rule::in(['true', 'false', '1', '0', true, false, 1, 0]),
            ],
        ]);

        $query = JobType::query();

        if ($user->role?->name === 'contractor') {
            $query->where('is_active', true);
        }

        if (array_key_exists('is_active', $filters)) {
            $query->where('is_active', $request->boolean('is_active'));
        }

        $jobTypes = $query
            ->orderBy('job_type_id')
            ->get()
            ->map(fn (JobType $jobType) => $this->jobTypeListData($jobType));

        return $this->success($jobTypes);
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
            'description' => 'nullable|string',
            'is_active' => 'prohibited',
        ]);

        if (JobType::where('name', $data['name'])->exists()) {
            return $this->duplicateNameResponse();
        }

        $jobType = JobType::create([
            ...$data,
            'is_active' => true,
        ]);

        return $this->success(
            $this->jobTypeMutationData($jobType),
            'Jenis pekerjaan berhasil dibuat',
            201
        );
    }

    public function update(Request $request, int $id)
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
        $jobType = JobType::query()->find($id);

        if ($jobType === null) {
            return $this->error(
                'Jenis pekerjaan tidak ditemukan',
                [],
                404
            );
        }

        $data = $request->validate([
            'name' => 'required|string|max:255',
            'description' => 'sometimes|nullable|string',
            'is_active' => 'required|boolean',
        ]);

        $duplicateExists = JobType::query()
            ->where('name', $data['name'])
            ->where('job_type_id', '!=', $jobType->job_type_id)
            ->exists();

        if ($duplicateExists) {
            return $this->duplicateNameResponse();
        }

        $jobType->update($data);

        return $this->success(
            $this->jobTypeMutationData($jobType),
            'Jenis pekerjaan berhasil diperbarui'
        );
    }

    private function jobTypeListData(JobType $jobType): array
    {
        return [
            'job_type_id' => $jobType->job_type_id,
            'name' => $jobType->name,
            'description' => $jobType->description,
            'is_active' => (bool) $jobType->is_active,
        ];
    }

    private function jobTypeMutationData(JobType $jobType): array
    {
        return [
            'job_type_id' => $jobType->job_type_id,
            'name' => $jobType->name,
            'is_active' => (bool) $jobType->is_active,
        ];
    }

    private function duplicateNameResponse()
    {
        return $this->error(
            'Jenis pekerjaan sudah tersedia.',
            [[
                'field' => 'name',
                'message' => 'Nama jenis pekerjaan sudah digunakan.',
            ]],
            409
        );
    }
}
