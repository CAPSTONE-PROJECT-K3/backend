<?php

namespace App\Http\Controllers\Api;

use App\Http\Requests\MyAssignmentsRequest;
use App\Http\Requests\StoreAuditorAssignmentRequest;
use App\Http\Requests\UpdateAuditorAssignmentRequest;
use App\Models\AuditorAssignment;
use App\Services\AssignmentActivityService;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;

class AuditorAssignmentController extends ApiController
{
    public function __construct(
        private readonly AssignmentActivityService $assignmentActivity
    ) {}

    public function indexMine(
        MyAssignmentsRequest $request
    ): JsonResponse {
        $user = $request->user();

        if ($user === null) {
            return $this->error('Autentikasi diperlukan', [], 401);
        }

        if ($user->role?->name !== 'auditor') {
            return $this->error('Akses ditolak', [], 403);
        }

        $filters = $request->validated();
        $page = $filters['page'] ?? 1;
        $limit = $filters['limit'] ?? 10;

        $query = DB::table('auditor_assignments as assignments')
            ->join(
                'submissions as submissions',
                'submissions.submission_id',
                '=',
                'assignments.submission_id'
            )
            ->join(
                'contractors as contractors',
                'contractors.contractor_id',
                '=',
                'submissions.contractor_id'
            )
            ->where(
                'assignments.auditor_id',
                $user->getAuthIdentifier()
            );

        if (isset($filters['status'])) {
            $query->where('assignments.status', $filters['status']);
        }

        if (isset($filters['priority'])) {
            $query->where('assignments.priority', $filters['priority']);
        }

        $paginator = $query
            ->select([
                'assignments.assignment_id',
                'assignments.submission_id',
                'submissions.submission_no',
                'contractors.company_name as contractor_name',
                'assignments.priority',
                'assignments.status',
                'assignments.assigned_at',
                'assignments.due_date',
            ])
            ->orderBy('assignments.assigned_at')
            ->orderBy('assignments.assignment_id')
            ->paginate(
                perPage: $limit,
                page: $page
            );

        $paginator->getCollection()->transform(
            fn (object $row): array => [
                'assignment_id' => $row->assignment_id,
                'submission_id' => $row->submission_id,
                'submission_no' => $row->submission_no,
                'contractor_name' => $row->contractor_name,
                'priority' => $row->priority,
                'status' => $row->status,
                'assigned_at' => Carbon::parse(
                    $row->assigned_at
                )->utc()->toIso8601String(),
                'due_date' => $row->due_date
                    ? Carbon::parse($row->due_date)
                        ->utc()
                        ->toIso8601String()
                    : null,
            ]
        );

        return $this->success(
            $paginator->items(),
            null,
            200,
            $this->paginationMeta($paginator)
        );
    }

    public function store(
        StoreAuditorAssignmentRequest $request,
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

        $data = $request->validated();
        $actorId = (int) $user->getAuthIdentifier();

        $result = DB::transaction(function () use (
            $data,
            $id,
            $actorId
        ): array {
            $submission = DB::table('submissions')
                ->where('submission_id', $id)
                ->lockForUpdate()
                ->first();

            if ($submission === null) {
                return [
                    'error' => true,
                    'message' => 'Pengajuan tidak ditemukan',
                    'status' => 404,
                ];
            }

            if ($submission->status !== 'SUBMITTED') {
                return [
                    'error' => true,
                    'message' => 'Pengajuan tidak dapat ditugaskan pada status saat ini',
                    'status' => 409,
                ];
            }

            $activeAssignmentExists = AuditorAssignment::query()
                ->where('submission_id', $id)
                ->whereIn('status', [
                    'PENDING',
                    'IN_PROGRESS',
                ])
                ->exists();

            if ($activeAssignmentExists) {
                return [
                    'error' => true,
                    'message' => 'Pengajuan sudah memiliki penugasan aktif',
                    'status' => 409,
                ];
            }

            $now = now('UTC');

            $assignment = AuditorAssignment::query()->create([
                'submission_id' => $id,
                'auditor_id' => $data['auditor_id'],
                'assigned_at' => $now,
                'due_date' => $data['due_date'] ?? null,
                'priority' => $data['priority'] ?? 'MEDIUM',
                'status' => 'PENDING',
            ]);

            DB::table('submissions')
                ->where('submission_id', $id)
                ->update([
                    'status' => 'DOCUMENT_REVIEW',
                    'current_stage' => 'VERIFICATION',
                    'updated_at' => $now,
                ]);

            DB::table('submission_status_history')->insert([
                'submission_id' => $id,
                'changed_by' => $actorId,
                'status' => 'DOCUMENT_REVIEW',
                'stage' => 'VERIFICATION',
                'changed_at' => $now,
            ]);

            $this->assignmentActivity->notifyAuditor(
                $data['auditor_id'],
                $id,
                $submission->submission_no,
                'Penugasan baru'
            );

            $this->assignmentActivity->recordAudit(
                $actorId,
                $id,
                'ASSIGN_AUDITOR',
                $assignment->assignment_id,
                'Auditor ditugaskan ke pengajuan'
            );

            return [
                'error' => false,
                'assignment' => $assignment->fresh(),
            ];
        });

        if ($result['error']) {
            return $this->error(
                $result['message'],
                [],
                $result['status']
            );
        }

        $assignment = $result['assignment'];

        return $this->success(
            [
                'assignment_id' => $assignment->assignment_id,
                'submission_id' => $assignment->submission_id,
                'auditor_id' => $assignment->auditor_id,
                'status' => $assignment->status,
                'priority' => $assignment->priority,
                'assigned_at' => $assignment->assigned_at
                    ?->utc()
                    ->toIso8601String(),
                'due_date' => $assignment->due_date
                    ?->utc()
                    ->toIso8601String(),
            ],
            'Ahli Lapangan berhasil ditugaskan',
            201
        );
    }

    public function update(
        UpdateAuditorAssignmentRequest $request,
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

        if (! in_array($user->role?->name, ['admin', 'auditor'], true)) {
            return $this->error(
                'Akses ditolak',
                [],
                403
            );
        }

        $data = $request->validated();

        if ($data === []) {
            return $this->error(
                'Minimal satu field harus dikirim',
                [],
                422
            );
        }

        $actorId = (int) $user->getAuthIdentifier();
        $actorRole = $user->role?->name;

        $result = DB::transaction(function () use (
            $data,
            $id,
            $actorId,
            $actorRole
        ): array {
            $assignment = AuditorAssignment::query()
                ->whereKey($id)
                ->lockForUpdate()
                ->first();

            if ($assignment === null) {
                return [
                    'error' => true,
                    'message' => 'Penugasan tidak ditemukan',
                    'status' => 404,
                ];
            }

            if ($actorRole === 'auditor') {
                if ((int) $assignment->auditor_id !== $actorId) {
                    return [
                        'error' => true,
                        'message' => 'Penugasan bukan milik auditor',
                        'status' => 403,
                    ];
                }

                $canStartOwnAssignment = count($data) === 1
                    && ($data['status'] ?? null) === 'IN_PROGRESS';

                if (! $canStartOwnAssignment) {
                    return [
                        'error' => true,
                        'message' => 'Auditor hanya dapat memulai tugas miliknya',
                        'status' => 403,
                    ];
                }
            }

            if ($assignment->status === 'COMPLETED') {
                return [
                    'error' => true,
                    'message' => 'Penugasan yang sudah selesai tidak dapat diubah',
                    'status' => 409,
                ];
            }

            $nextStatus = $data['status']
                ?? $assignment->status;

            if (in_array(
                $nextStatus,
                ['PENDING', 'IN_PROGRESS'],
                true
            )) {
                $activeAssignmentExists = AuditorAssignment::query()
                    ->where(
                        'submission_id',
                        $assignment->submission_id
                    )
                    ->where(
                        $assignment->getKeyName(),
                        '!=',
                        $assignment->getKey()
                    )
                    ->whereIn('status', [
                        'PENDING',
                        'IN_PROGRESS',
                    ])
                    ->exists();

                if ($activeAssignmentExists) {
                    return [
                        'error' => true,
                        'message' => 'Pengajuan sudah memiliki penugasan aktif lain',
                        'status' => 409,
                    ];
                }
            }

            $previousAuditorId = $assignment->auditor_id;

            $assignment->fill($data);
            $assignment->save();

            $auditorChanged = array_key_exists(
                'auditor_id',
                $data
            ) && $data['auditor_id'] !== $previousAuditorId;

            if ($auditorChanged) {
                $submissionNo = DB::table('submissions')
                    ->where(
                        'submission_id',
                        $assignment->submission_id
                    )
                    ->value('submission_no');

                $reference = $submissionNo
                    ?? (string) $assignment->submission_id;

                $this->assignmentActivity->notifyAuditor(
                    $assignment->auditor_id,
                    $assignment->submission_id,
                    $reference,
                    'Perubahan penugasan'
                );
            }

            $this->assignmentActivity->recordAudit(
                $actorId,
                $assignment->submission_id,
                'UPDATE_ASSIGNMENT',
                $assignment->assignment_id,
                'Penugasan diperbarui'
            );

            return [
                'error' => false,
                'assignment' => $assignment->fresh(),
            ];
        });

        if ($result['error']) {
            return $this->error(
                $result['message'],
                [],
                $result['status']
            );
        }

        $assignment = $result['assignment'];

        return $this->success(
            [
                'assignment_id' => $assignment->assignment_id,
                'auditor_id' => $assignment->auditor_id,
                'priority' => $assignment->priority,
                'status' => $assignment->status,
                'updated_at' => $assignment->updated_at
                    ?->utc()
                    ->toIso8601String(),
            ],
            'Penugasan berhasil diperbarui'
        );
    }
}
