<?php

namespace App\Http\Controllers\Api;

use App\Http\Requests\ReviewSubmissionDocumentRequest;
use App\Http\Requests\StoreDocumentVersionRequest;
use App\Http\Requests\StoreSubmissionDocumentRequest;
use App\Models\PlagiarismCheck;
use App\Models\Submission;
use App\Models\SubmissionDocument;
use App\Services\DocumentReviewService;
use App\Services\SubmissionDocumentService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

class SubmissionDocumentController extends ApiController
{
    public function __construct(
        private readonly SubmissionDocumentService $documentService,
        private readonly DocumentReviewService $reviewService
    ) {}

    public function destroy(Request $request, int $id): JsonResponse
    {
        $actor = $request->user();
        if ($actor?->role?->name !== 'contractor') {
            return $this->error('Akses ditolak', [], 403);
        }

        return DB::transaction(function () use ($actor, $id): JsonResponse {
            $document = SubmissionDocument::find($id);
            if ($document === null) {
                return $this->error('Dokumen tidak ditemukan', [], 404);
            }
            $submission = Submission::whereKey($document->submission_id)->lockForUpdate()->first();
            if ((int) $submission->contractor_id !== (int) $actor->contractor_id) {
                return $this->error('Akses ditolak', [], 403);
            }
            if ($submission->status !== 'DRAFT') {
                return $this->error('Hanya dokumen draft yang dapat dihapus. Gunakan unggah revisi untuk dokumen yang sudah dikirim.', [], 409);
            }
            $document = SubmissionDocument::whereKey($id)->lockForUpdate()->firstOrFail();
            $versions = $document->versions()->lockForUpdate()->get();
            if (PlagiarismCheck::whereIn('version_id', $versions->pluck('version_id'))->exists()
                || PlagiarismCheck::whereIn('matched_version_id', $versions->pluck('version_id'))->exists()) {
                return $this->error('Dokumen sudah dipakai dalam pemeriksaan', [], 409);
            }
            // Preserve legacy version history; those documents must be revised instead.
            if (Schema::hasTable('submission_document_versions')
                && DB::table('submission_document_versions')->where('document_id', $id)->exists()) {
                return $this->error('Dokumen lama harus diperbarui melalui unggah revisi', [], 409);
            }
            $document->versions()->delete();
            $document->delete();
            DB::table('audit_logs')->insert([
                'user_id' => $actor->getKey(), 'submission_id' => $submission->submission_id,
                'action' => 'DELETE_DRAFT_DOCUMENT', 'entity_type' => 'submission_document', 'entity_id' => $id,
                'description' => 'Dokumen dihapus dari draft pengajuan', 'created_at' => now('UTC'),
            ]);
            // Keep files until transaction commits; a failed deletion cannot lose document data.
            DB::afterCommit(function () use ($versions): void {
                foreach ($versions as $version) {
                    Storage::disk('local')->delete($version->file_path);
                }
            });

            return $this->success(null, 'Dokumen draft dihapus');
        });
    }

    public function versions(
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

        $result = $this->documentService->getVersions(
            $id,
            $user
        );

        if ($result['error']) {
            return $this->error(
                $result['message'],
                [],
                $result['status']
            );
        }

        return $this->success(
            $result['versions']->map(
                fn ($version): array => [
                    'version_id' => $version->version_id,
                    'version_no' => $version->version_no,
                    'file_name' => $version->file_name,
                    'file_size' => $version->file_size,
                    'uploaded_by' => [
                        'user_id' => $version->uploaded_by,
                        'name' => $version->uploader?->name,
                    ],
                    'uploaded_at' => $version->uploaded_at
                        ?->utc()
                        ->toIso8601String(),
                ]
            )->values()->all()
        );
    }

    public function download(
        Request $request,
        int $id
    ): JsonResponse|StreamedResponse {
        $user = $request->user();

        if ($user === null) {
            return $this->error(
                'Autentikasi diperlukan',
                [],
                401
            );
        }

        $result = $this->documentService->getDownload(
            $id,
            $user
        );

        if ($result['error']) {
            return $this->error(
                $result['message'],
                [],
                $result['status']
            );
        }

        $version = $result['version'];

        $downloadName = basename(
            str_replace(
                ["\r", "\n"],
                '',
                $version->file_name
            )
        );

        return Storage::disk('local')->download(
            $version->file_path,
            $downloadName,
            [
                'Content-Type' => $version->mime_type
                    ?? 'application/pdf',
            ]
        );
    }

    public function checklist(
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

        $result = $this->documentService->getChecklist(
            $id,
            $user
        );

        if ($result['error']) {
            return $this->error(
                $result['message'],
                [],
                $result['status']
            );
        }

        return $this->success($result['data']);
    }

    public function store(
        StoreSubmissionDocumentRequest $request,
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

        if (
            $user->role?->name !== 'contractor'
            || $user->contractor_id === null
        ) {
            return $this->error('Akses ditolak', [], 403);
        }

        $result = $this->documentService->uploadInitial(
            $id,
            (int) $user->getAuthIdentifier(),
            (int) $user->contractor_id,
            $request->validated()
        );

        if ($result['error']) {
            return $this->error(
                $result['message'],
                [],
                $result['status']
            );
        }

        $document = $result['document'];
        $version = $result['version'];

        return $this->success([
            'submission_document_id' => $document
                ->submission_document_id,
            'document_type_id' => $document->document_type_id,
            'status' => $document->status,
            'valid_from' => $document->valid_from?->format('Y-m-d'),
            'valid_until' => $document->valid_until?->format('Y-m-d'),
            'version' => [
                'version_id' => $version->version_id,
                'version_no' => $version->version_no,
                'file_name' => $version->file_name,
                'mime_type' => $version->mime_type,
                'file_size' => $version->file_size,
                'uploaded_at' => $version->uploaded_at
                    ?->utc()
                    ->toIso8601String(),
            ],
        ], 'Dokumen berhasil diunggah', 201);
    }

    public function storeVersion(
        StoreDocumentVersionRequest $request,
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

        if (
            $user->role?->name !== 'contractor'
            || $user->contractor_id === null
        ) {
            return $this->error('Akses ditolak', [], 403);
        }

        $result = $this->documentService->uploadVersion(
            $id,
            (int) $user->getAuthIdentifier(),
            (int) $user->contractor_id,
            $request->validated()
        );

        if ($result['error']) {
            return $this->error(
                $result['message'],
                [],
                $result['status']
            );
        }

        $document = $result['document'];
        $version = $result['version'];

        return $this->success([
            'submission_document_id' => $document
                ->submission_document_id,
            'status' => $document->status,
            'version' => [
                'version_id' => $version->version_id,
                'version_no' => $version->version_no,
                'file_name' => $version->file_name,
                'uploaded_at' => $version->uploaded_at
                    ?->utc()
                    ->toIso8601String(),
            ],
        ], 'Versi baru dokumen berhasil diunggah', 201);
    }

    public function review(
        ReviewSubmissionDocumentRequest $request,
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

        if ($user->role?->name !== 'auditor') {
            return $this->error('Akses ditolak', [], 403);
        }

        $result = $this->reviewService->review(
            $id,
            (int) $user->getAuthIdentifier(),
            $request->validated()
        );

        if ($result['error']) {
            return $this->error(
                $result['message'],
                [],
                $result['status']
            );
        }

        $document = $result['document'];
        $submission = $result['submission'];

        return $this->success([
            'submission_document_id' => $document->submission_document_id,
            'status' => $document->status,
            'reviewer_note' => $document->reviewer_note,
            'reviewed_at' => $document->reviewed_at
                ?->utc()
                ->toIso8601String(),
            'all_required_valid' => $result['all_required_valid'],
            'submission_status' => $submission->status,
        ], 'Dokumen berhasil diverifikasi');
    }
}
