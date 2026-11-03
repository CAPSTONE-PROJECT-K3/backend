<?php

namespace App\Http\Controllers\Api;

use App\Models\DocumentType;
use App\Models\JobType;
use App\Models\Submission;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class DocumentTypeController extends ApiController
{
    public function index(Request $request): JsonResponse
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
                Rule::in([
                    'true',
                    'false',
                    '1',
                    '0',
                    true,
                    false,
                    1,
                    0,
                ]),
            ],
        ]);

        $query = DocumentType::query();

        if (array_key_exists('is_active', $filters)) {
            $query->where(
                'is_active',
                $request->boolean('is_active')
            );
        }

        $documentTypes = $query
            ->orderBy('document_type_id')
            ->get()
            ->map(fn (DocumentType $documentType): array => [
                'document_type_id' => $documentType->document_type_id,
                'name' => $documentType->name,
                'category' => $documentType->category,
                'requires_expiry' => (bool) $documentType->requires_expiry,
                'is_active' => (bool) $documentType->is_active,
            ])
            ->values();

        return $this->success($documentTypes);
    }

    public function store(Request $request): JsonResponse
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
            'category' => 'nullable|string|max:255',
            'description' => 'nullable|string',
            'requires_expiry' => 'sometimes|boolean',
            'is_active' => 'prohibited',
        ]);

        $documentType = DB::transaction(
            function () use ($data, $user): DocumentType {
                $documentType = DocumentType::query()->create([
                    'name' => $data['name'],
                    'category' => $data['category'] ?? null,
                    'description' => $data['description'] ?? null,
                    'requires_expiry' => $data['requires_expiry'] ?? false,
                    'is_active' => true,
                ]);

                DB::table('audit_logs')->insert([
                    'user_id' => (int) $user->getAuthIdentifier(),
                    'submission_id' => null,
                    'action' => 'DOCUMENT_TYPE_CREATED',
                    'entity_type' => 'document_type',
                    'entity_id' => $documentType->document_type_id,
                    'description' => "Tipe dokumen {$documentType->name} dibuat",
                    'created_at' => now('UTC'),
                ]);

                return $documentType;
            }
        );

        return $this->success(
            $this->mutationData($documentType),
            'Tipe dokumen berhasil dibuat',
            201
        );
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

        $documentType = DocumentType::query()->find($id);

        if ($documentType === null) {
            return $this->error(
                'Tipe dokumen tidak ditemukan',
                [],
                404
            );
        }

        $data = $request->validate([
            'name' => 'required|string|max:255',
            'category' => 'nullable|string|max:255',
            'description' => 'nullable|string',
            'requires_expiry' => 'required|boolean',
            'is_active' => 'required|boolean',
        ]);

        DB::transaction(
            function () use (&$documentType, $data, $user): void {
                // Serialize deactivation with changes to document requirements.
                $documentType = DocumentType::query()->whereKey($documentType->document_type_id)->lockForUpdate()->firstOrFail();
                if (! $data['is_active'] && DB::table('document_requirements')
                    ->where('document_type_id', $documentType->document_type_id)->where('is_required', true)->exists()) {
                    throw ValidationException::withMessages([
                        'is_active' => 'Dokumen masih menjadi persyaratan wajib. Ubah persyaratannya sebelum menonaktifkan dokumen.',
                    ]);
                }
                if (! $data['is_active']) {
                    // Lock document types before job types, matching requirement updates.
                    $jobTypes = JobType::query()->whereIn('job_type_id', DB::table('document_requirements')
                        ->where('document_type_id', $documentType->document_type_id)->select('job_type_id'))
                        ->orderBy('job_type_id')->lockForUpdate()->get();
                    foreach ($jobTypes as $jobType) {
                        $hasAlternative = $jobType->documentTypes()->where('document_types.is_active', true)
                            ->where('document_types.document_type_id', '!=', $documentType->document_type_id)->exists();
                        if (! $hasAlternative && Submission::query()->where('job_type_id', $jobType->job_type_id)
                            ->whereNotIn('status', ['APPROVED', 'REJECTED'])->exists()) {
                            throw ValidationException::withMessages([
                                'is_active' => 'Dokumen ini adalah pilihan unggah aktif terakhir untuk pengajuan berjalan.',
                            ]);
                        }
                    }
                }
                $documentType->update($data);

                DB::table('audit_logs')->insert([
                    'user_id' => (int) $user->getAuthIdentifier(),
                    'submission_id' => null,
                    'action' => 'DOCUMENT_TYPE_UPDATED',
                    'entity_type' => 'document_type',
                    'entity_id' => $documentType->document_type_id,
                    'description' => "Tipe dokumen {$documentType->name} diperbarui",
                    'created_at' => now('UTC'),
                ]);
            }
        );

        return $this->success(
            $this->mutationData($documentType),
            'Tipe dokumen berhasil diperbarui'
        );
    }

    /**
     * @return array<string, int|string|bool>
     */
    private function mutationData(
        DocumentType $documentType
    ): array {
        return [
            'document_type_id' => $documentType->document_type_id,
            'name' => $documentType->name,
            'requires_expiry' => (bool) $documentType->requires_expiry,
            'is_active' => (bool) $documentType->is_active,
        ];
    }
}
