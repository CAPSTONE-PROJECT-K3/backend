<?php

namespace App\Http\Controllers\Api;

use App\Http\Requests\VerificationQueueRequest;
use Carbon\Carbon;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;

class VerificationQueueController extends ApiController
{
    public function index(
        VerificationQueueRequest $request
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
        $filters = $request->validated();

        $status = $filters['status'] ?? 'SUBMITTED';
        $page = $filters['page'] ?? 1;
        $limit = $filters['limit'] ?? 10;

        $query = DB::table('submissions as submissions')
            ->join(
                'contractors as contractors',
                'contractors.contractor_id',
                '=',
                'submissions.contractor_id'
            )
            ->join(
                'job_types as job_types',
                'job_types.job_type_id',
                '=',
                'submissions.job_type_id'
            )
            ->leftJoin(
                'auditor_assignments as assignments',
                function (JoinClause $join): void {
                    $join->on(
                        'assignments.submission_id',
                        '=',
                        'submissions.submission_id'
                    )->whereIn('assignments.status', [
                        'PENDING',
                        'IN_PROGRESS',
                    ]);
                }
            )
            ->where('submissions.status', $status);

        if ($user->role?->name === 'auditor') {
            $query->where(
                'assignments.auditor_id',
                $user->getAuthIdentifier()
            );
        }

        if (array_key_exists('assigned', $filters)) {
            if ($filters['assigned']) {
                $query->whereNotNull('assignments.assignment_id');
            } else {
                $query->whereNull('assignments.assignment_id');
            }
        }

        if (isset($filters['priority'])) {
            $query->where(
                'assignments.priority',
                $filters['priority']
            );
        }

        $paginator = $query
            ->select([
                'submissions.submission_id',
                'submissions.submission_no',
                'submissions.submitted_at',
                'submissions.status',
                'contractors.company_name as contractor_name',
                'job_types.name as job_type',
                'assignments.assignment_id',
                'assignments.auditor_id',
                'assignments.status as assignment_status',
                'assignments.priority as assignment_priority',
                'assignments.assigned_at',
                'assignments.due_date',
            ])
            ->orderBy('submissions.submitted_at')
            ->paginate(
                perPage: $limit,
                page: $page
            );

        $paginator->getCollection()->transform(
            function (object $row): array {
                $submittedAt = $row->submitted_at
                    ? Carbon::parse($row->submitted_at)->utc()
                    : null;

                return [
                    'submission_id' => $row->submission_id,
                    'submission_no' => $row->submission_no,
                    'contractor_name' => $row->contractor_name,
                    'job_type' => $row->job_type,
                    'submitted_at' => $submittedAt
                        ?->toIso8601String(),
                    'days_waiting' => $submittedAt
                        ? (int) $submittedAt
                            ->copy()
                            ->startOfDay()
                            ->diffInDays(
                                now('UTC')->startOfDay()
                            )
                        : 0,
                    'status' => $row->status,
                    'assignment' => $row->assignment_id === null
                        ? null
                        : [
                            'assignment_id' => $row->assignment_id,
                            'auditor_id' => $row->auditor_id,
                            'status' => $row->assignment_status,
                            'priority' => $row->assignment_priority,
                            'assigned_at' => Carbon::parse(
                                $row->assigned_at
                            )->utc()->toIso8601String(),
                            'due_date' => $row->due_date
                                ? Carbon::parse($row->due_date)
                                    ->utc()
                                    ->toIso8601String()
                                : null,
                        ],
                ];
            }
        );

        return $this->success(
            $paginator->items(),
            null,
            200,
            $this->paginationMeta($paginator)
        );
    }
}
