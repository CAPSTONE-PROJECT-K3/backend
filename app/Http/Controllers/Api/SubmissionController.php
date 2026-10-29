<?php

namespace App\Http\Controllers\Api;

use App\Http\Requests\StoreSubmissionRequest;
use App\Http\Requests\UpdateSubmissionStatusRequest;
use App\Http\Requests\UploadSubmissionDocumentRequest;
use App\Models\Submission;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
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
            $submission->update($request->validated());

            return $this->success($submission->fresh(), 'Pengajuan berhasil diperbarui');
        });
    }

    public function upload(UploadSubmissionDocumentRequest $request, int $id): JsonResponse
    {
        $path = null;
        $disk = Storage::disk('local');

        try {
            return DB::transaction(function () use ($request, $id, $disk, &$path): JsonResponse {
                $submission = $this->accessible($request)->lockForUpdate()->findOrFail($id);
                if ($request->user()->role?->name !== 'contractor') {
                    return $this->error('Akses ditolak', [], 403);
                }
                if (! in_array($submission->status, ['DRAFT', 'REVISION'], true)) {
                    return $this->error('Berkas hanya dapat diunggah saat draft atau revisi', [], 409);
                }
                $file = $request->file('file');
                $path = $disk->putFile("submissions/{$id}", $file, ['visibility' => 'private']);
                if ($path === false) {
                    $path = null;

                    return $this->error('Berkas gagal disimpan. Silakan coba lagi.', [], 503);
                }
                $documentId = DB::table('submission_documents')->insertGetId([
                    'submission_id' => $id,
                    'uploaded_by' => $request->user()->getAuthIdentifier(),
                    'document_type' => $request->validated('document_type'),
                    'original_name' => Str::limit(basename($file->getClientOriginalName()), 255, ''),
                    'disk' => 'local',
                    'path' => $path,
                    'mime_type' => $file->getMimeType(),
                    'size' => $file->getSize(),
                    'created_at' => now('UTC'),
                    'updated_at' => now('UTC'),
                ], 'document_id');
                $document = DB::table('submission_documents')->where('document_id', $documentId)
                    ->first($this->documentColumns());

                return $this->success($document, 'Berkas berhasil diunggah', 201);
            });
        } catch (Throwable $exception) {
            if ($path !== null) {
                $disk->delete($path);
            }
            throw $exception;
        }
    }

    public function download(Request $request, int $id, int $documentId): StreamedResponse
    {
        $this->accessible($request)->findOrFail($id);
        $document = DB::table('submission_documents')->where('submission_id', $id)
            ->where('document_id', $documentId)->first();
        abort_if($document === null, 404, 'Berkas tidak ditemukan');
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
            'history' => DB::table('submission_status_history')->where('submission_id', $id)
                ->orderBy('changed_at')->orderBy('history_id')->get()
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
        return ['document_id', 'submission_id', 'document_type', 'original_name', 'mime_type', 'size', 'uploaded_by', 'created_at'];
    }
}
