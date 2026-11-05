<?php

namespace App\Http\Controllers\Api;

use App\Models\DocumentType;
use App\Models\JobType;
use App\Models\Submission;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class DocumentRequirementController extends ApiController
{
    public function index(
        Request $request,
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

        $jobType = JobType::query()->find($id);

        if ($jobType === null) {
            return $this->error(
                'Jenis pekerjaan tidak ditemukan',
                [],
                404
            );
        }

        $requirements = $jobType
            ->documentTypes()
            ->orderBy('document_types.document_type_id')
            ->get()
            ->map(fn (DocumentType $documentType): array => [
                'document_type_id' => $documentType->document_type_id,
                'name' => $documentType->name,
                'is_required' => (bool) $documentType->pivot->is_required,
            ])
            ->values();

        return $this->success([
            'job_type_id' => $jobType->job_type_id,
            'requirements' => $requirements,
        ]);
    }

    public function update(
        Request $request,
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
            'requirements' => 'present|array',
            'requirements.*.document_type_id' => [
                'required',
                'integer',
                'distinct',
                'exists:document_types,document_type_id',
            ],
            'requirements.*.is_required' => [
                'required',
                'boolean',
            ],
        ]);

        $requirementRows = array_map(
            fn (array $requirement): array => [
                'job_type_id' => $jobType->job_type_id,
                'document_type_id' => $requirement['document_type_id'],
                'is_required' => $requirement['is_required'],
            ],
            $data['requirements']
        );

        DB::transaction(
            function () use (
                $jobType,
                $requirementRows,
                $user
            ): void {
                $documentTypes = DocumentType::query()
                    ->whereIn('document_type_id', array_column($requirementRows, 'document_type_id'))
                    ->orderBy('document_type_id')->lockForUpdate()->get()->keyBy('document_type_id');
                foreach ($requirementRows as $index => $requirement) {
                    if (! $documentTypes->get($requirement['document_type_id'])?->is_active) {
                        throw ValidationException::withMessages([
                            "requirements.{$index}.document_type_id" => 'Persyaratan hanya boleh menggunakan dokumen aktif.',
                        ]);
                    }
                }
                JobType::query()->whereKey($jobType->job_type_id)->lockForUpdate()->firstOrFail();
                if ($requirementRows === [] && Submission::query()->where('job_type_id', $jobType->job_type_id)
                    ->whereNotIn('status', ['APPROVED', 'REJECTED'])->exists()) {
                    throw ValidationException::withMessages([
                        'requirements' => 'Checklist tidak boleh dikosongkan selama masih ada pengajuan berjalan.',
                    ]);
                }
                DB::table('document_requirements')
                    ->where(
                        'job_type_id',
                        $jobType->job_type_id
                    )
                    ->delete();

                if ($requirementRows !== []) {
                    DB::table('document_requirements')
                        ->insert($requirementRows);
                }

                DB::table('audit_logs')->insert([
                    'user_id' => (int) $user->getAuthIdentifier(),
                    'submission_id' => null,
                    'action' => 'DOCUMENT_REQUIREMENTS_REPLACED',
                    'entity_type' => 'job_type',
                    'entity_id' => $jobType->job_type_id,
                    'description' => 'Persyaratan dokumen jenis pekerjaan diperbarui',
                    'created_at' => now('UTC'),
                ]);
            }
        );

        return $this->success(
            [
                'job_type_id' => $jobType->job_type_id,
                'total_requirements' => count($requirementRows),
            ],
            'Persyaratan dokumen berhasil diperbarui'
        );
    }
}
