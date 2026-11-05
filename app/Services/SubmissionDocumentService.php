<?php

namespace App\Services;

use App\Models\DocumentVersion;
use App\Models\Submission;
use App\Models\SubmissionDocument;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Throwable;

class SubmissionDocumentService
{
    /**
     * @param  array{
     *     document_type_id: int,
     *     file: UploadedFile,
     *     valid_from?: string|null,
     *     valid_until?: string|null
     * }  $data
     */
    public function uploadInitial(
        int $submissionId,
        int $actorId,
        int $contractorId,
        array $data
    ): array {
        $storedPath = null;

        try {
            return DB::transaction(function () use (
                $submissionId,
                $actorId,
                $contractorId,
                $data,
                &$storedPath
            ): array {
                $submission = Submission::query()
                    ->whereKey($submissionId)
                    ->lockForUpdate()
                    ->first();

                if ($submission === null) {
                    return $this->error(
                        'Pengajuan tidak ditemukan',
                        404
                    );
                }

                if (
                    (int) $submission->contractor_id
                    !== $contractorId
                ) {
                    return $this->error('Akses ditolak', 403);
                }

                if (! in_array(
                    $submission->status,
                    ['DRAFT', 'REVISION'],
                    true
                )) {
                    return $this->error(
                        'Dokumen tidak dapat diunggah pada status pengajuan saat ini',
                        409
                    );
                }

                $documentType = DB::table('document_requirements')
                    ->join(
                        'document_types',
                        'document_types.document_type_id',
                        '=',
                        'document_requirements.document_type_id'
                    )
                    ->where(
                        'document_requirements.job_type_id',
                        $submission->job_type_id
                    )
                    ->where(
                        'document_requirements.document_type_id',
                        $data['document_type_id']
                    )
                    ->where('document_types.is_active', true)
                    ->select([
                        'document_types.document_type_id',
                        'document_types.requires_expiry',
                    ])
                    ->first();

                if ($documentType === null) {
                    return $this->error(
                        'Tipe dokumen tidak termasuk persyaratan jenis pekerjaan',
                        422
                    );
                }

                $dateError = $this->validateValidityDates(
                    (bool) $documentType->requires_expiry,
                    $data['valid_from'] ?? null,
                    $data['valid_until'] ?? null
                );

                if ($dateError !== null) {
                    return $dateError;
                }

                $alreadyExists = SubmissionDocument::query()
                    ->where('submission_id', $submissionId)
                    ->where(
                        'document_type_id',
                        $data['document_type_id']
                    )
                    ->exists();

                if ($alreadyExists) {
                    return $this->error(
                        'Dokumen untuk tipe tersebut sudah ada; gunakan endpoint versi',
                        409
                    );
                }

                $document = SubmissionDocument::query()->create([
                    'submission_id' => $submissionId,
                    'document_type_id' => $data['document_type_id'],
                    'status' => 'PENDING',
                    'valid_from' => $data['valid_from'] ?? null,
                    'valid_until' => $data['valid_until'] ?? null,
                ]);

                /** @var UploadedFile $file */
                $file = $data['file'];

                $storedPath = $file->storeAs(
                    "submissions/{$submissionId}/documents/{$document->submission_document_id}",
                    Str::uuid().'.pdf',
                    'local'
                );

                if ($storedPath === false) {
                    throw new \RuntimeException(
                        'Berkas gagal disimpan'
                    );
                }

                $now = now('UTC');

                $version = DocumentVersion::query()->create([
                    'submission_document_id' => $document
                        ->submission_document_id,
                    'version_no' => 1,
                    'file_name' => $file->getClientOriginalName(),
                    'file_path' => $storedPath,
                    'mime_type' => $file->getMimeType(),
                    'file_size' => $file->getSize(),
                    'uploaded_by' => $actorId,
                    'uploaded_at' => $now,
                ]);

                DB::table('audit_logs')->insert([
                    'user_id' => $actorId,
                    'submission_id' => $submissionId,
                    'action' => 'UPLOAD_DOCUMENT',
                    'entity_type' => 'submission_document',
                    'entity_id' => $document->submission_document_id,
                    'description' => 'Dokumen pengajuan diunggah',
                    'created_at' => $now,
                ]);

                return [
                    'error' => false,
                    'document' => $document->fresh(),
                    'version' => $version->fresh(),
                ];
            });
        } catch (Throwable $exception) {
            if (is_string($storedPath)) {
                Storage::disk('local')->delete($storedPath);
            }

            throw $exception;
        }
    }

    /**
     * @param  array{
     *     file: UploadedFile,
     *     valid_from?: string|null,
     *     valid_until?: string|null
     * }  $data
     */
    public function uploadVersion(
        int $documentId,
        int $actorId,
        int $contractorId,
        array $data
    ): array {
        $storedPath = null;

        try {
            return DB::transaction(function () use (
                $documentId,
                $actorId,
                $contractorId,
                $data,
                &$storedPath
            ): array {
                $documentSnapshot = SubmissionDocument::query()
                    ->find($documentId);

                if ($documentSnapshot === null) {
                    return $this->error(
                        'Dokumen pengajuan tidak ditemukan',
                        404
                    );
                }

                $submission = Submission::query()
                    ->whereKey($documentSnapshot->submission_id)
                    ->lockForUpdate()
                    ->first();

                if ($submission === null) {
                    return $this->error(
                        'Pengajuan tidak ditemukan',
                        404
                    );
                }

                $document = SubmissionDocument::query()
                    ->whereKey($documentId)
                    ->lockForUpdate()
                    ->first();

                if ($document === null) {
                    return $this->error(
                        'Dokumen pengajuan tidak ditemukan',
                        404
                    );
                }

                if (
                    (int) $submission->contractor_id
                    !== $contractorId
                ) {
                    return $this->error('Akses ditolak', 403);
                }

                $canUploadVersion = $submission->status === 'DRAFT'
                    || in_array(
                        $document->status,
                        ['INVALID', 'REVISION_REQUIRED'],
                        true
                    );

                if (! $canUploadVersion) {
                    return $this->error(
                        'Versi baru tidak dapat diunggah pada status saat ini',
                        409
                    );
                }

                $documentType = DB::table('document_types')
                    ->where(
                        'document_type_id',
                        $document->document_type_id
                    )
                    ->first([
                        'document_type_id',
                        'requires_expiry',
                    ]);

                if ($documentType === null) {
                    return $this->error(
                        'Tipe dokumen tidak ditemukan',
                        404
                    );
                }

                $dateError = $this->validateValidityDates(
                    (bool) $documentType->requires_expiry,
                    $data['valid_from'] ?? null,
                    $data['valid_until'] ?? null
                );

                if ($dateError !== null) {
                    return $dateError;
                }

                $nextVersionNumber = (
                    (int) $document->versions()->max('version_no')
                ) + 1;

                /** @var UploadedFile $file */
                $file = $data['file'];

                $storedPath = $file->storeAs(
                    "submissions/{$submission->submission_id}/documents/{$documentId}",
                    Str::uuid().'.pdf',
                    'local'
                );

                if ($storedPath === false) {
                    throw new \RuntimeException(
                        'Berkas gagal disimpan'
                    );
                }

                $now = now('UTC');

                $version = DocumentVersion::query()->create([
                    'submission_document_id' => $documentId,
                    'version_no' => $nextVersionNumber,
                    'file_name' => $file->getClientOriginalName(),
                    'file_path' => $storedPath,
                    'mime_type' => $file->getMimeType(),
                    'file_size' => $file->getSize(),
                    'uploaded_by' => $actorId,
                    'uploaded_at' => $now,
                ]);

                $document->update([
                    'status' => 'PENDING',
                    'valid_from' => $data['valid_from'] ?? null,
                    'valid_until' => $data['valid_until'] ?? null,
                    'reviewer_id' => null,
                    'reviewer_note' => null,
                    'reviewed_at' => null,
                ]);

                DB::table('audit_logs')->insert([
                    'user_id' => $actorId,
                    'submission_id' => $submission->submission_id,
                    'action' => 'UPLOAD_DOCUMENT_VERSION',
                    'entity_type' => 'submission_document',
                    'entity_id' => $documentId,
                    'description' => 'Versi baru dokumen diunggah',
                    'created_at' => $now,
                ]);

                return [
                    'error' => false,
                    'document' => $document->fresh(),
                    'version' => $version->fresh(),
                ];
            });
        } catch (Throwable $exception) {
            if (is_string($storedPath)) {
                Storage::disk('local')->delete($storedPath);
            }

            throw $exception;
        }
    }

    public function getVersions(
        int $documentId,
        User $actor
    ): array {
        $document = SubmissionDocument::query()
            ->with('submission')
            ->find($documentId);

        if ($document === null) {
            return $this->error(
                'Dokumen pengajuan tidak ditemukan',
                404
            );
        }

        if (! $this->canAccess($actor, $document->submission)) {
            return $this->error('Akses ditolak', 403);
        }

        return [
            'error' => false,
            'versions' => $document->versions()
                ->with('uploader')
                ->orderByDesc('version_no')
                ->get(),
        ];
    }

    public function getDownload(
        int $versionId,
        User $actor
    ): array {
        $version = DocumentVersion::query()
            ->with('submissionDocument.submission')
            ->find($versionId);

        if (
            $version === null
            || $version->submissionDocument === null
            || $version->submissionDocument->submission === null
        ) {
            return $this->error(
                'Versi dokumen tidak ditemukan',
                404
            );
        }

        $submission = $version
            ->submissionDocument
            ->submission;

        if (! $this->canAccess($actor, $submission)) {
            return $this->error('Akses ditolak', 403);
        }

        if (! Storage::disk('local')->exists($version->file_path)) {
            return $this->error(
                'Berkas dokumen tidak ditemukan',
                404
            );
        }

        DB::table('audit_logs')->insert([
            'user_id' => $actor->getAuthIdentifier(),
            'submission_id' => $submission->submission_id,
            'action' => 'DOWNLOAD_DOCUMENT',
            'entity_type' => 'document_version',
            'entity_id' => $version->version_id,
            'description' => 'Berkas dokumen diunduh',
            'created_at' => now('UTC'),
        ]);

        return [
            'error' => false,
            'version' => $version,
        ];
    }

    public function getChecklist(
        int $submissionId,
        User $actor
    ): array {
        $submission = Submission::query()
            ->find($submissionId);

        if ($submission === null) {
            return $this->error(
                'Pengajuan tidak ditemukan',
                404
            );
        }

        if (! $this->canAccess($actor, $submission)) {
            return $this->error('Akses ditolak', 403);
        }

        $requirements = DB::table('document_requirements')
            ->join(
                'document_types',
                'document_types.document_type_id',
                '=',
                'document_requirements.document_type_id'
            )
            ->where(
                'document_requirements.job_type_id',
                $submission->job_type_id
            )
            ->orderBy('document_types.document_type_id')
            ->get([
                'document_types.document_type_id',
                'document_types.name',
                'document_types.requires_expiry',
                'document_requirements.is_required',
            ]);

        $documents = SubmissionDocument::query()
            ->where('submission_id', $submissionId)
            ->with([
                'latestVersion.plagiarismCheck',
            ])
            ->get()
            ->keyBy('document_type_id');

        $items = $requirements->map(function (
            object $requirement
        ) use ($documents): array {
            $document = $documents->get(
                $requirement->document_type_id
            );

            if ($document === null) {
                return [
                    'document_type_id' => $requirement
                        ->document_type_id,
                    'name' => $requirement->name,
                    'is_required' => (bool) $requirement
                        ->is_required,
                    'requires_expiry' => (bool) $requirement
                        ->requires_expiry,
                    'submission_document' => null,
                ];
            }

            $latestVersion = $document->latestVersion;
            $plagiarismCheck = $latestVersion
                ?->plagiarismCheck;

            $similarityScore = $plagiarismCheck
                ?->similarity_score;

            $isRiskFlagged = null;

            if ($similarityScore !== null) {
                $threshold = config(
                    'csms.plagiarism.risk_threshold'
                );

                if (! is_numeric($threshold)) {
                    throw new \LogicException(
                        'PLAGIARISM_RISK_THRESHOLD wajib dikonfigurasi'
                    );
                }

                $isRiskFlagged = (float) $similarityScore
                    >= (float) $threshold;
            }

            return [
                'document_type_id' => $requirement
                    ->document_type_id,
                'name' => $requirement->name,
                'is_required' => (bool) $requirement->is_required,
                'requires_expiry' => (bool) $requirement
                    ->requires_expiry,
                'submission_document' => [
                    'submission_document_id' => $document
                        ->submission_document_id,
                    'status' => $document->status,
                    'valid_until' => $document->valid_until
                        ?->format('Y-m-d'),
                    'reviewer_note' => $document->reviewer_note,
                    'similarity_score' => $similarityScore === null
                        ? null
                        : (float) $similarityScore,
                    'is_risk_flagged' => $isRiskFlagged,
                    'latest_version' => $latestVersion === null
                        ? null
                        : [
                            'version_no' => $latestVersion
                                ->version_no,
                            'file_name' => $latestVersion
                                ->file_name,
                            'uploaded_at' => $latestVersion
                                ->uploaded_at
                                ?->utc()
                                ->toIso8601String(),
                        ],
                ],
            ];
        });

        $requiredItems = $items->filter(
            fn (array $item): bool => $item['is_required']
        );

        $requiredTotal = $requiredItems->count();

        $uploaded = $requiredItems->filter(
            fn (array $item): bool => $item[
                'submission_document'
            ] !== null
        )->count();

        return [
            'error' => false,
            'data' => [
                'submission_id' => $submission->submission_id,
                'items' => $items->values()->all(),
                'summary' => [
                    'required_total' => $requiredTotal,
                    'uploaded' => $uploaded,
                    'complete' => $uploaded === $requiredTotal,
                ],
            ],
        ];
    }

    private function canAccess(
        User $actor,
        Submission $submission
    ): bool {
        $role = $actor->role?->name;

        if ($role === 'admin') {
            return true;
        }

        if ($role === 'contractor') {
            return $actor->contractor_id !== null
                && (int) $actor->contractor_id
                    === (int) $submission->contractor_id;
        }

        if ($role === 'auditor') {
            return $submission->assignments()
                ->where(
                    'auditor_id',
                    $actor->getAuthIdentifier()
                )
                ->where('status', '!=', 'CANCELLED')
                ->exists();
        }

        return false;
    }

    private function validateValidityDates(
        bool $requiresExpiry,
        ?string $validFrom,
        ?string $validUntil
    ): ?array {
        if ($requiresExpiry && $validUntil === null) {
            return $this->error(
                'valid_until wajib untuk tipe dokumen ini',
                422
            );
        }

        if ($validUntil === null) {
            return null;
        }

        $until = Carbon::parse($validUntil, 'UTC')->startOfDay();

        if ($until->lessThanOrEqualTo(today('UTC'))) {
            return $this->error(
                'valid_until harus setelah hari ini',
                422
            );
        }

        if (
            $validFrom !== null
            && $until->lessThanOrEqualTo(
                Carbon::parse($validFrom, 'UTC')->startOfDay()
            )
        ) {
            return $this->error(
                'valid_until harus setelah valid_from',
                422
            );
        }

        return null;
    }

    private function error(string $message, int $status): array
    {
        return [
            'error' => true,
            'message' => $message,
            'status' => $status,
        ];
    }
}
