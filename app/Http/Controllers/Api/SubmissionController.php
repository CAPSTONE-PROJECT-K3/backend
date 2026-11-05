<?php

namespace App\Http\Controllers\Api;

use App\Http\Requests\StoreSubmissionRequest;
use App\Http\Requests\UpdateSubmissionStatusRequest;
use App\Http\Requests\UploadDocumentVersionRequest;
use App\Http\Requests\UploadSubmissionDocumentRequest;
use App\Models\JobType;
use App\Models\Submission;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

class SubmissionController extends ApiController
{
    private function accessible(Request $request): Builder
    {
        $user = $request->user();
        $query = Submission::query();

        return match ($user->role?->name) {
            'admin' => $query,
            'contractor' => $query->where('contractor_id', $user->contractor_id ?? 0),
            'auditor' => $query->whereExists(fn ($assignment) => $assignment
                ->selectRaw('1')->from('auditor_assignments')
                ->whereColumn('auditor_assignments.submission_id', 'submissions.submission_id')
                ->where('auditor_id', $user->getAuthIdentifier())
                ->whereIn('status', ['PENDING', 'IN_PROGRESS', 'COMPLETED'])),
            default => $query->whereRaw('1 = 0'),
        };
    }

    public function index(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'page' => ['sometimes', 'integer', 'min:1'],
            'limit' => ['sometimes', 'integer', 'min:1', 'max:100'],
            'status' => ['sometimes', 'in:DRAFT,SUBMITTED,DOCUMENT_REVIEW,REVISION,EVALUATION,FINAL_REVIEW,APPROVED,REJECTED'],
        ]);
        $query = $this->accessible($request);
        if (isset($filters['status'])) {
            $query->where('status', $filters['status']);
        }
        $paginator = $query->orderByDesc('submission_id')->paginate($filters['limit'] ?? 10);

        return $this->success($paginator->items(), meta: $this->paginationMeta($paginator));
    }

    public function store(StoreSubmissionRequest $request): JsonResponse
    {
        $user = $request->user();
        if ($user->role?->name !== 'contractor' || $user->contractor_id === null) {
            return $this->error('Hanya kontraktor terdaftar yang dapat membuat pengajuan', [], 403);
        }

        $submission = DB::transaction(function () use ($request, $user): Submission {
            $this->validateChecklist($request->integer('job_type_id'));
            $submission = Submission::create([
                ...$request->validated(),
                'contractor_id' => $user->contractor_id,
                'submission_no' => 'CSMS-'.now('UTC')->format('Ymd').'-'.Str::ulid(),
                'status' => 'DRAFT',
                'current_stage' => 'UPLOAD',
            ]);
            $this->recordStatus($submission, $request, 'Pengajuan dibuat');

            return $submission;
        });

        return $this->success($submission, 'Draft pengajuan berhasil dibuat', 201);
    }

    public function show(Request $request, int $id): JsonResponse
    {
        $submission = $this->accessible($request)->findOrFail($id);
        $submission->current_stage = Submission::stageFor($submission->status);
        $data = $submission->toArray();
        $data['documents'] = DB::table('submission_documents')->where('submission_id', $id)
            ->orderBy('document_id')->get($this->documentColumns());

        return $this->success($data);
    }

    public function update(StoreSubmissionRequest $request, int $id): JsonResponse
    {
        return DB::transaction(function () use ($request, $id): JsonResponse {
            $submission = $this->accessible($request)->lockForUpdate()->findOrFail($id);
            if ($request->user()->role?->name !== 'contractor') {
                return $this->error('Akses ditolak', [], 403);
            }
            if (! in_array($submission->status, ['DRAFT', 'REVISION'], true)) {
                return $this->error('Pengajuan hanya dapat diubah saat draft atau revisi', [], 409);
            }
            $this->validateChecklist($request->integer('job_type_id'));
            if ($request->integer('job_type_id') !== (int) $submission->job_type_id
                && ($submission->status !== 'DRAFT'
                    || DB::table('submission_documents')->where('submission_id', $id)->exists())) {
                return $this->error('Jenis pekerjaan hanya dapat diubah saat draft dan sebelum dokumen diunggah', [], 409);
            }
            $submission->update($request->validated());

            return $this->success($submission->fresh(), 'Pengajuan berhasil diperbarui');
        });
    }

    private function validateChecklist(int $jobTypeId): void
    {
        // Configuration writers acquire this same lock before changing the checklist.
        $jobType = JobType::query()->lockForUpdate()->findOrFail($jobTypeId);
        $requirements = DB::table('document_requirements as requirements')
            ->join('document_types as types', 'types.document_type_id', '=', 'requirements.document_type_id')
            ->where('requirements.job_type_id', $jobTypeId);
        if (! $jobType->is_active || ! (clone $requirements)->where('types.is_active', true)->exists()) {
            throw ValidationException::withMessages([
                'job_type_id' => 'Jenis pekerjaan harus aktif dan memiliki persyaratan dokumen aktif. Hubungi admin.',
            ]);
        }
        if ((clone $requirements)->where('requirements.is_required', true)->where('types.is_active', false)->exists()) {
            throw ValidationException::withMessages([
                'job_type_id' => 'Persyaratan dokumen wajib masih memuat dokumen nonaktif. Hubungi admin.',
            ]);
        }
    }

    public function upload(UploadSubmissionDocumentRequest $request, int $id): JsonResponse
    {
        return $this->storeDocument($request, $id);
    }

    public function uploadVersion(UploadDocumentVersionRequest $request, int $documentId): JsonResponse
    {
        $document = DB::table('submission_documents')->where('document_id', $documentId)->first();
        abort_if($document === null, 404, 'Berkas tidak ditemukan');

        return $this->storeDocument($request, $document->submission_id, $documentId);
    }

    private function storeDocument(UploadSubmissionDocumentRequest $request, int $id, ?int $documentId = null): JsonResponse
    {
        $path = null;
        $disk = Storage::disk('local');

        try {
            return DB::transaction(function () use ($request, $id, $disk, &$path, $documentId): JsonResponse {
                $submission = $this->accessible($request)->lockForUpdate()->findOrFail($id);
                if ($request->user()->role?->name !== 'contractor') {
                    return $this->error('Akses ditolak', [], 403);
                }
                if (! in_array($submission->status, ['DRAFT', 'REVISION'], true)) {
                    return $this->error('Berkas hanya dapat diunggah saat draft atau revisi', [], 409);
                }
                if ($documentId === null) {
                    $typeId = $request->validated('document_type_id');
                    $type = DB::table('document_types')->where('document_type_id', $typeId)->where('is_active', true)->first();
                    if ($type === null || ! DB::table('document_requirements')->where('job_type_id', $submission->job_type_id)->where('document_type_id', $typeId)->exists()) {
                        return $this->error('Jenis dokumen tidak termasuk checklist aktif pengajuan');
                    }
                    if (DB::table('submission_documents')->where('submission_id', $id)->where('document_type_id', $typeId)->exists()) {
                        return $this->error('Dokumen sudah ada. Unggah versi baru menggunakan document_id.', [], 409);
                    }
                }
                $file = $request->file('file');
                $path = $disk->putFile("submissions/{$id}", $file, ['visibility' => 'private']);
                if ($path === false) {
                    $path = null;

                    return $this->error('Berkas gagal disimpan. Silakan coba lagi.', [], 503);
                }
                $metadata = [
                    'uploaded_by' => $request->user()->getAuthIdentifier(),
                    'original_name' => Str::limit(basename($file->getClientOriginalName()), 255, ''),
                    'disk' => 'local',
                    'path' => $path,
                    'mime_type' => $file->getMimeType(),
                    'size' => $file->getSize(),
                    'updated_at' => now('UTC'),
                ];
                if ($documentId === null) {
                    $documentId = DB::table('submission_documents')->insertGetId([
                        ...$metadata,
                        'submission_id' => $id,
                        'document_type_id' => $typeId,
                        'document_type' => Str::limit($type->name, 100, ''),
                        'created_at' => now('UTC'),
                    ], 'document_id');
                } else {
                    DB::table('submission_documents')->where('document_id', $documentId)->update($metadata);
                }
                DB::table('submission_document_versions')->insert([
                    ...$metadata,
                    'document_id' => $documentId,
                    'version_no' => (DB::table('submission_document_versions')->where('document_id', $documentId)->max('version_no') ?? 0) + 1,
                    'created_at' => now('UTC'),
                ]);
                $document = DB::table('submission_documents')->where('document_id', $documentId)
                    ->first($this->documentColumns());

                $document->latest_version = $this->documentVersions($documentId)->first();

                return $this->success($document, 'Berkas berhasil diunggah', 201);
            });
        } catch (Throwable $exception) {
            if ($path !== null) {
                $disk->delete($path);
            }
            throw $exception;
        }
    }

    public function checklist(Request $request, int $id): JsonResponse
    {
        $submission = $this->accessible($request)->findOrFail($id);
        $documents = DB::table('submission_documents')->where('submission_id', $id)
            ->orderByDesc('document_id')->get($this->documentColumns())->unique('document_type_id')->keyBy('document_type_id');
        $versions = DB::table('submission_document_versions')->whereIn('document_id', $documents->pluck('document_id'))
            ->orderByDesc('version_no')->get($this->versionColumns())->unique('document_id')->keyBy('document_id');
        $items = DB::table('document_requirements as requirements')
            ->join('document_types as types', 'types.document_type_id', '=', 'requirements.document_type_id')
            ->where('requirements.job_type_id', $submission->job_type_id)
            ->orderBy('types.document_type_id')
            ->get(['types.document_type_id', 'types.name', 'requirements.is_required'])
            ->map(function (object $item) use ($documents, $versions): object {
                $item->is_required = (bool) $item->is_required;
                $item->submission_document = $documents->get($item->document_type_id);
                if ($item->submission_document !== null) {
                    $item->submission_document->latest_version = $versions->get($item->submission_document->document_id);
                }

                return $item;
            });

        return $this->success(['submission_id' => $id, 'items' => $items]);
    }

    public function versions(Request $request, int $documentId): JsonResponse
    {
        $document = DB::table('submission_documents')->where('document_id', $documentId)->first();
        abort_if($document === null, 404, 'Berkas tidak ditemukan');
        $this->accessible($request)->findOrFail($document->submission_id);

        return $this->success($this->documentVersions($documentId));
    }

    private function versionColumns(): array
    {
        return ['version_id', 'document_id', 'version_no', 'original_name as file_name', 'mime_type', 'size', 'uploaded_by', 'created_at as uploaded_at'];
    }

    private function documentVersions(int $documentId): Collection
    {
        return DB::table('submission_document_versions')->where('document_id', $documentId)
            ->orderByDesc('version_no')->get($this->versionColumns());
    }

    public function download(Request $request, int $id, int $documentId): StreamedResponse
    {
        $this->accessible($request)->findOrFail($id);
        $document = DB::table('submission_documents')->where('submission_id', $id)
            ->where('document_id', $documentId)->first();
        abort_if($document === null, 404, 'Berkas tidak ditemukan');
        $filters = $request->validate(['version' => ['sometimes', 'integer', 'min:1']]);
        if (isset($filters['version'])) {
            $document = DB::table('submission_document_versions')->where('document_id', $documentId)
                ->where('version_no', $filters['version'])->first();
            abort_if($document === null, 404, 'Versi berkas tidak ditemukan');
        }
        $disk = Storage::disk($document->disk);
        abort_unless($disk->exists($document->path), 404, 'Berkas tidak ditemukan');

        return $disk->download($document->path, $document->original_name, ['X-Content-Type-Options' => 'nosniff']);
    }

    public function submit(Request $request, int $id): JsonResponse
    {
        return DB::transaction(function () use ($request, $id): JsonResponse {
            $submission = $this->accessible($request)->lockForUpdate()->findOrFail($id);
            if ($request->user()->role?->name !== 'contractor') {
                return $this->error('Akses ditolak', [], 403);
            }
            if (! in_array($submission->status, ['DRAFT', 'REVISION'], true)) {
                return $this->error('Pengajuan sudah dikirim', [], 409);
            }
            if (! DB::table('submission_documents')->where('submission_id', $id)->exists()) {
                return $this->error('Unggah minimal satu berkas sebelum mengirim pengajuan');
            }
            $missing = DB::table('document_requirements')->where('job_type_id', $submission->job_type_id)
                ->where('is_required', true)
                ->whereNotIn('document_type_id', DB::table('submission_documents')->where('submission_id', $id)->whereNotNull('document_type_id')->select('document_type_id'))
                ->pluck('document_type_id');
            if ($missing->isNotEmpty()) {
                return $this->error('Lengkapi seluruh dokumen wajib sebelum mengirim pengajuan', ['document_type_id' => $missing->all()]);
            }
            $nextStatus = $submission->status === 'REVISION' && DB::table('auditor_assignments')
                ->where('submission_id', $id)->whereIn('status', ['PENDING', 'IN_PROGRESS'])->exists()
                ? 'DOCUMENT_REVIEW' : 'SUBMITTED';
            $submission->update([
                'status' => $nextStatus,
                'current_stage' => 'VERIFICATION',
                'submitted_at' => now('UTC'),
            ]);
            $this->recordStatus($submission, $request, 'Pengajuan dikirim');

            return $this->success($submission->fresh(), 'Pengajuan berhasil dikirim');
        });
    }

    public function updateStatus(UpdateSubmissionStatusRequest $request, int $id): JsonResponse
    {
        return DB::transaction(function () use ($request, $id): JsonResponse {
            $submission = $this->accessible($request)->lockForUpdate()->findOrFail($id);
            $role = $request->user()->role?->name;
            $status = $request->validated('status');
            if (! in_array($role, ['admin', 'auditor'], true)
                || ($role !== 'admin' && in_array($status, ['APPROVED', 'REJECTED'], true))) {
                return $this->error('Akses ditolak', [], 403);
            }
            if ($role === 'auditor' && ! DB::table('auditor_assignments')
                ->where('submission_id', $id)->where('auditor_id', $request->user()->getAuthIdentifier())
                ->whereIn('status', ['PENDING', 'IN_PROGRESS'])->exists()) {
                return $this->error('Penugasan aktif diperlukan', [], 403);
            }
            $allowed = match ($submission->status) {
                'DOCUMENT_REVIEW' => ['REVISION', 'EVALUATION'],
                'FINAL_REVIEW' => ['APPROVED', 'REJECTED'],
                default => [],
            };
            if (! in_array($status, $allowed, true)) {
                return $this->error('Perpindahan status tidak diizinkan', [], 409);
            }
            $submission->update(['status' => $status, 'current_stage' => Submission::stageFor($status)]);
            $this->recordStatus($submission, $request, $request->validated('note'));

            return $this->success($submission->fresh(), 'Status pengajuan berhasil diperbarui');
        });
    }

    public function status(Request $request, int $id): JsonResponse
    {
        $submission = $this->accessible($request)->findOrFail($id);
        $stage = Submission::stageFor($submission->status);
        $stages = ['UPLOAD' => 'Unggah', 'VERIFICATION' => 'Verifikasi', 'EVALUATION' => 'Evaluasi', 'DECISION' => 'Keputusan'];
        $currentIndex = array_search($stage, array_keys($stages), true);
        $tracking = [];
        foreach ($stages as $key => $label) {
            $index = array_search($key, array_keys($stages), true);
            $tracking[] = [
                'stage' => $key,
                'label' => $label,
                'status' => $index < $currentIndex || in_array($submission->status, ['APPROVED', 'REJECTED'], true)
                    ? 'COMPLETED' : ($key === $stage ? 'IN_PROGRESS' : 'PENDING'),
            ];
        }

        return $this->success([
            'submission_id' => $id,
            'submission_no' => $submission->submission_no,
            'status' => $submission->status,
            'current_stage' => $stage,
            'tracking' => $tracking,
            'history' => DB::table('submission_status_history as history')
                ->leftJoin('users', 'users.user_id', '=', 'history.changed_by')
                ->where('history.submission_id', $id)
                ->orderBy('history.changed_at')->orderBy('history.history_id')
                ->get(['history.*', 'users.name as changed_by_name'])
                ->map(function (object $entry): object {
                    $entry->stage = Submission::stageFor($entry->status);

                    return $entry;
                }),
        ]);
    }

    private function recordStatus(Submission $submission, Request $request, ?string $note): void
    {
        DB::table('submission_status_history')->insert([
            'submission_id' => $submission->submission_id,
            'changed_by' => $request->user()->getAuthIdentifier(),
            'stage' => Submission::stageFor($submission->status),
            'status' => $submission->status,
            'note' => $note,
            'changed_at' => now('UTC'),
        ]);
    }

    private function documentColumns(): array
    {
        return ['document_id', 'submission_id', 'document_type_id', 'document_type', 'original_name', 'mime_type', 'size', 'uploaded_by', 'created_at'];
    }
}
