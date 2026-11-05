<?php

namespace App\Http\Controllers\Api;

use App\Http\Requests\AgreementRateRequest;
use App\Http\Requests\IndexAuditLogsRequest;
use App\Http\Requests\IndexScoringAuditRequest;
use App\Services\ScoringAgreementService;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class AuditController extends ApiController
{
    public function __construct(
        private readonly ScoringAgreementService $agreementService
    ) {}

    public function logs(
        IndexAuditLogsRequest $request
    ): JsonResponse {
        if ($error = $this->authorizeAdmin($request)) {
            return $error;
        }

        $filters = $request->validated();
        $page = $filters['page'] ?? 1;
        $limit = $filters['limit'] ?? 10;

        $query = DB::table('audit_logs as logs')
            ->join(
                'users as users',
                'users.user_id',
                '=',
                'logs.user_id'
            );

        if (isset($filters['user_id'])) {
            $query->where(
                'logs.user_id',
                $filters['user_id']
            );
        }

        if (isset($filters['submission_id'])) {
            $query->where(
                'logs.submission_id',
                $filters['submission_id']
            );
        }

        if (isset($filters['action'])) {
            $query->where(
                'logs.action',
                $filters['action']
            );
        }

        if (isset($filters['entity_type'])) {
            $query->where(
                'logs.entity_type',
                $filters['entity_type']
            );
        }

        $this->applyDateFilters(
            $query,
            'logs.created_at',
            $filters
        );

        $paginator = $query
            ->select([
                'logs.log_id',
                'logs.submission_id',
                'logs.action',
                'logs.entity_type',
                'logs.entity_id',
                'logs.description',
                'logs.created_at',
                'users.user_id',
                'users.name as user_name',
            ])
            ->orderByDesc('logs.created_at')
            ->orderByDesc('logs.log_id')
            ->paginate(
                perPage: $limit,
                page: $page
            );

        $paginator->getCollection()->transform(
            fn (object $row): array => [
                'log_id' => (int) $row->log_id,
                'user' => [
                    'user_id' => (int) $row->user_id,
                    'name' => $row->user_name,
                ],
                'submission_id' => $row->submission_id === null
                        ? null
                        : (int) $row->submission_id,
                'action' => $row->action,
                'entity_type' => $row->entity_type,
                'entity_id' => $row->entity_id === null
                    ? null
                    : (int) $row->entity_id,
                'description' => $row->description,
                'created_at' => $this->isoUtc(
                    $row->created_at
                ),
            ]
        );

        return $this->success(
            $paginator->items(),
            null,
            200,
            $this->paginationMeta($paginator)
        );
    }

    public function scoring(
        IndexScoringAuditRequest $request
    ): JsonResponse {
        if ($error = $this->authorizeAdmin($request)) {
            return $error;
        }

        $filters = $request->validated();
        $page = $filters['page'] ?? 1;
        $limit = $filters['limit'] ?? 10;

        $query = DB::table('evaluations as evaluations')
            ->join(
                'submissions as submissions',
                'submissions.submission_id',
                '=',
                'evaluations.submission_id'
            )
            ->join(
                'contractors as contractors',
                'contractors.contractor_id',
                '=',
                'submissions.contractor_id'
            )
            ->leftJoin(
                'users as evaluators',
                'evaluators.user_id',
                '=',
                'evaluations.evaluator_id'
            );

        if (isset($filters['type'])) {
            $query->where(
                'evaluations.type',
                $filters['type']
            );
        }

        if (isset($filters['status'])) {
            $query->where(
                'evaluations.status',
                $filters['status']
            );
        }

        if (isset($filters['contractor_id'])) {
            $query->where(
                'submissions.contractor_id',
                $filters['contractor_id']
            );
        }

        $this->applyDateFilters(
            $query,
            'evaluations.evaluated_at',
            $filters
        );

        $paginator = $query
            ->select([
                'evaluations.evaluation_id',
                'submissions.submission_id',
                'submissions.submission_no',
                'contractors.company_name as contractor_name',
                'evaluations.type',
                'evaluations.model_name',
                'evaluations.model_version',
                'evaluations.score',
                'evaluations.confidence',
                'evaluations.status',
                'evaluations.inference_duration_sec',
                'evaluations.evaluated_at',
                'evaluators.user_id as evaluator_user_id',
                'evaluators.name as evaluator_name',
            ])
            ->orderByRaw(
                'CASE
                    WHEN evaluations.evaluated_at IS NULL
                        THEN 1
                    ELSE 0
                END'
            )
            ->orderByDesc('evaluations.evaluated_at')
            ->orderByDesc('evaluations.evaluation_id')
            ->paginate(
                perPage: $limit,
                page: $page
            );

        $paginator->getCollection()->transform(
            fn (object $row): array => [
                'evaluation_id' => (int) $row->evaluation_id,
                'submission_id' => (int) $row->submission_id,
                'submission_no' => $row->submission_no,
                'contractor_name' => $row->contractor_name,
                'type' => $row->type,
                'evaluator' => $row->type === 'AI'
                    || $row->evaluator_user_id === null
                        ? null
                        : [
                            'user_id' => (int) $row->evaluator_user_id,
                            'name' => $row->evaluator_name,
                        ],
                'model_name' => $row->model_name,
                'model_version' => $row->model_version,
                'score' => $row->score === null
                    ? null
                    : (float) $row->score,
                'confidence' => $row->confidence === null
                    ? null
                    : (float) $row->confidence,
                'status' => $row->status,
                'inference_duration_sec' => $row->inference_duration_sec === null
                        ? null
                        : (float) $row->inference_duration_sec,
                'evaluated_at' => $this->isoUtc(
                    $row->evaluated_at
                ),
            ]
        );

        return $this->success(
            $paginator->items(),
            null,
            200,
            $this->paginationMeta($paginator)
        );
    }

    public function agreementRate(
        AgreementRateRequest $request
    ): JsonResponse {
        if ($error = $this->authorizeAdmin($request)) {
            return $error;
        }

        return $this->success(
            $this->agreementService->calculate(
                $request->validated()
            )
        );
    }

    /**
     * @param array{
     *     date_from?: string,
     *     date_to?: string
     * } $filters
     */
    private function applyDateFilters(
        Builder $query,
        string $column,
        array $filters
    ): void {
        if (isset($filters['date_from'])) {
            $from = CarbonImmutable::parse(
                $filters['date_from'],
                'UTC'
            )->startOfDay();

            $query->where($column, '>=', $from);
        }

        if (isset($filters['date_to'])) {
            $until = CarbonImmutable::parse(
                $filters['date_to'],
                'UTC'
            )
                ->startOfDay()
                ->addDay();

            $query->where($column, '<', $until);
        }
    }

    private function authorizeAdmin(
        Request $request
    ): ?JsonResponse {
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

        return null;
    }

    private function isoUtc(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }

        return CarbonImmutable::parse($value, 'UTC')
            ->utc()
            ->format('Y-m-d\TH:i:s\Z');
    }
}
