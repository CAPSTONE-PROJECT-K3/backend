<?php

namespace App\Http\Controllers\Api;

use App\Http\Requests\IndexSubmissionsRequest;
use App\Http\Requests\RequestSubmissionRevisionRequest;
use App\Http\Requests\StoreSubmissionRequest;
use App\Http\Requests\UpdateSubmissionRequest;
use App\Models\Submission;
use App\Models\User;
use App\Services\DocumentReviewService;
use App\Services\SubmissionService;
use App\Services\SubmissionWorkflowService;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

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

    public function __construct(
        private readonly SubmissionService $submissionService,
        private readonly SubmissionWorkflowService $workflowService,
        private readonly DocumentReviewService $documentReviewService
    ) {}

    public function store(
        StoreSubmissionRequest $request
    ): JsonResponse {
        $user = $request->user();

        if ($user === null) {
            return $this->error('Autentikasi diperlukan', [], 401);
        }

        if (
            $user->role?->name !== 'contractor'
            || $user->contractor_id === null
        ) {
            return $this->error('Akses ditolak', [], 403);
        }

        $result = $this->submissionService->create(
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

        return $this->success(
            $this->submissionData($result['submission']),
            'Pengajuan draft berhasil dibuat',
            201
        );
    }

    public function index(
        IndexSubmissionsRequest $request
    ): JsonResponse {
        $user = $request->user();

        if ($user === null) {
            return $this->error('Autentikasi diperlukan', [], 401);
        }

        $role = $user->role?->name;

        if (! in_array($role, ['admin', 'auditor', 'contractor'], true)) {
            return $this->error('Akses ditolak', [], 403);
        }

        $filters = $request->validated();

        $query = Submission::query()->with([
            'contractor',
            'jobType',
        ]);

        if ($role === 'contractor') {
            if ($user->contractor_id === null) {
                return $this->error('Akses ditolak', [], 403);
            }

            $query->where(
                'contractor_id',
                $user->contractor_id
            );
        }

        if ($role === 'auditor') {
            $query->whereHas(
                'assignments',
                fn ($assignmentQuery) => $assignmentQuery
                    ->where(
                        'auditor_id',
                        $user->getAuthIdentifier()
                    )
                    ->where('status', '!=', 'CANCELLED')
            );
        }

        if (isset($filters['status'])) {
            $query->where('status', $filters['status']);
        }

        if (isset($filters['contractor_id'])) {
            $query->where(
                'contractor_id',
                $filters['contractor_id']
            );
        }

        if (isset($filters['job_type_id'])) {
            $query->where(
                'job_type_id',
                $filters['job_type_id']
            );
        }

        if (isset($filters['date_from'])) {
            $query->whereDate(
                'submitted_at',
                '>=',
                $filters['date_from']
            );
        }

        if (isset($filters['date_to'])) {
            $query->whereDate(
                'submitted_at',
                '<=',
                $filters['date_to']
            );
        }

        if (
            isset($filters['search'])
            && $filters['search'] !== ''
        ) {
            $search = $filters['search'];

            $query->where(function ($searchQuery) use ($search): void {
                $searchQuery
                    ->where('submission_no', 'like', "%{$search}%")
                    ->orWhere('project_name', 'like', "%{$search}%")
                    ->orWhereHas(
                        'contractor',
                        fn ($contractorQuery) => $contractorQuery
                            ->where(
                                'company_name',
                                'like',
                                "%{$search}%"
                            )
                    );
            });
        }

        $paginator = $query
            ->orderByDesc('created_at')
            ->orderByDesc('submission_id')
            ->paginate(
                perPage: $filters['limit'] ?? 10,
                page: $filters['page'] ?? 1
            );

        $paginator->getCollection()->transform(
            fn (Submission $submission): array => [
                'submission_id' => $submission->submission_id,
                'submission_no' => $submission->submission_no,
                'contractor_name' => $submission
                    ->contractor?->company_name,
                'job_type' => $submission->jobType?->name,
                'project_name' => $submission->project_name,
                'status' => $submission->status,
                'submitted_at' => $submission->submitted_at
                    ?->utc()
                    ->toIso8601String(),
            ]
        );

        return $this->success(
            $paginator->items(),
            meta: $this->paginationMeta($paginator)
        );
    }

    public function show(
        Request $request,
        int $id
    ): JsonResponse {
        $user = $request->user();

        if ($user === null) {
            return $this->error('Autentikasi diperlukan', [], 401);
        }

        $submission = Submission::query()
            ->with(['contractor', 'jobType'])
            ->find($id);

        if ($submission === null) {
            return $this->error(
                'Pengajuan tidak ditemukan',
                [],
                404
            );
        }

        if (! $this->canAccess($user, $submission)) {
            return $this->error('Akses ditolak', [], 403);
        }

        $summary = DB::table('document_requirements as requirements')
            ->leftJoin(
                'submission_documents as documents',
                function ($join) use ($submission): void {
                    $join->on(
                        'documents.document_type_id',
                        '=',
                        'requirements.document_type_id'
                    )->where(
                        'documents.submission_id',
                        $submission->submission_id
                    );
                }
            )
            ->where(
                'requirements.job_type_id',
                $submission->job_type_id
            )
            ->where('requirements.is_required', true)
            ->selectRaw('COUNT(*) as total_required')
            ->selectRaw(
                'SUM(CASE WHEN documents.submission_document_id IS NOT NULL THEN 1 ELSE 0 END) as uploaded'
            )
            ->selectRaw(
                "SUM(CASE WHEN documents.status = 'VALID' THEN 1 ELSE 0 END) as valid"
            )
            ->first();

        $assignment = DB::table(
            'auditor_assignments as assignments'
        )
            ->join(
                'users',
                'users.user_id',
                '=',
                'assignments.auditor_id'
            )
            ->where(
                'assignments.submission_id',
                $submission->submission_id
            )
            ->whereIn('assignments.status', [
                'PENDING',
                'IN_PROGRESS',
            ])
            ->orderByDesc('assignments.assignment_id')
            ->select([
                'assignments.assignment_id',
                'assignments.auditor_id',
                'users.name as auditor_name',
                'assignments.status',
            ])
            ->first();

        return $this->success([
            ...$this->submissionData($submission),
            'contractor' => [
                'contractor_id' => $submission->contractor_id,
                'company_name' => $submission
                    ->contractor?->company_name,
            ],
            'job_type' => [
                'job_type_id' => $submission->job_type_id,
                'name' => $submission->jobType?->name,
            ],
            'document_summary' => [
                'total_required' => (int) (
                    $summary?->total_required ?? 0
                ),
                'uploaded' => (int) ($summary?->uploaded ?? 0),
                'valid' => (int) ($summary?->valid ?? 0),
            ],
            'assignment' => $assignment === null
                ? null
                : [
                    'assignment_id' => $assignment->assignment_id,
                    'auditor_id' => $assignment->auditor_id,
                    'auditor_name' => $assignment->auditor_name,
                    'status' => $assignment->status,
                ],
        ]);
    }

    public function update(
        UpdateSubmissionRequest $request,
        int $id
    ): JsonResponse {
        $user = $request->user();

        if ($user === null) {
            return $this->error('Autentikasi diperlukan', [], 401);
        }

        if (
            $user->role?->name !== 'contractor'
            || $user->contractor_id === null
        ) {
            return $this->error('Akses ditolak', [], 403);
        }

        $result = $this->submissionService->update(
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

        $submission = $result['submission'];

        return $this->success([
            'submission_id' => $submission->submission_id,
            'project_name' => $submission->project_name,
            'updated_at' => $submission->updated_at
                ?->utc()
                ->toIso8601String(),
        ], 'Pengajuan berhasil diperbarui');
    }

    public function submit(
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

        if (
            $user->role?->name !== 'contractor'
            || $user->contractor_id === null
        ) {
            return $this->error('Akses ditolak', [], 403);
        }

        $result = $this->workflowService->submit(
            $id,
            (int) $user->getAuthIdentifier(),
            (int) $user->contractor_id
        );

        if ($result['error']) {
            return $this->error(
                $result['message'],
                $result['errors'] ?? [],
                $result['status']
            );
        }

        $submission = $result['submission'];

        return $this->success([
            'submission_id' => $submission->submission_id,
            'status' => $submission->status,
            'submitted_at' => $submission->submitted_at
                ?->utc()
                ->toIso8601String(),
        ], 'Pengajuan berhasil dikirim');
    }

    public function statusHistory(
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

        $submission = Submission::query()->find($id);

        if ($submission === null) {
            return $this->error(
                'Pengajuan tidak ditemukan',
                [],
                404
            );
        }

        if (! $this->canAccess($user, $submission)) {
            return $this->error('Akses ditolak', [], 403);
        }

        $history = DB::table(
            'submission_status_history as history'
        )
            ->join(
                'users',
                'users.user_id',
                '=',
                'history.changed_by'
            )
            ->where('history.submission_id', $id)
            ->orderBy('history.changed_at')
            ->orderBy('history.history_id')
            ->get([
                'history.status',
                'history.stage',
                'history.note',
                'history.changed_by',
                'history.changed_at',
                'users.name as changed_by_name',
            ])
            ->map(
                fn (object $item): array => [
                    'status' => $item->status,
                    'stage' => $item->stage,
                    'note' => $item->note,
                    'changed_by' => [
                        'user_id' => (int) $item->changed_by,
                        'name' => $item->changed_by_name,
                    ],
                    'changed_at' => Carbon::parse(
                        $item->changed_at
                    )->utc()->toIso8601String(),
                ]
            )
            ->values()
            ->all();

        return $this->success($history);
    }

    public function requestRevision(
        RequestSubmissionRevisionRequest $request,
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

        $result = $this->documentReviewService
            ->requestRevision(
                $id,
                (int) $user->getAuthIdentifier(),
                $request->validated('note')
            );

        if ($result['error']) {
            return $this->error(
                $result['message'],
                [],
                $result['status']
            );
        }

        $submission = $result['submission'];

        return $this->success([
            'submission_id' => $submission->submission_id,
            'status' => $submission->status,
        ], 'Permintaan revisi berhasil dikirim');
    }

    private function canAccess(
        User $user,
        Submission $submission
    ): bool {
        $role = $user->role?->name;

        if ($role === 'admin') {
            return true;
        }

        if ($role === 'contractor') {
            return $user->contractor_id !== null
                && (int) $submission->contractor_id
                    === (int) $user->contractor_id;
        }

        if ($role === 'auditor') {
            return $submission->assignments()
                ->where(
                    'auditor_id',
                    $user->getAuthIdentifier()
                )
                ->where('status', '!=', 'CANCELLED')
                ->exists();
        }

        return false;
    }

    private function submissionData(
        Submission $submission
    ): array {
        return [
            'submission_id' => $submission->submission_id,
            'submission_no' => $submission->submission_no,
            'contractor_id' => $submission->contractor_id,
            'job_type_id' => $submission->job_type_id,
            'project_name' => $submission->project_name,
            'project_location' => $submission->project_location,
            'status' => $submission->status,
            'current_stage' => $submission->current_stage,
            'submitted_at' => $submission->submitted_at
                ?->utc()
                ->toIso8601String(),
            'created_at' => Carbon::parse(
                $submission->created_at
            )->utc()->toIso8601String(),
        ];
    }
}
