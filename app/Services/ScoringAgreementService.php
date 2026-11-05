<?php

namespace App\Services;

use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Facades\DB;

class ScoringAgreementService
{
    private const PAIR_TIME_SQL =
        'CASE
            WHEN ai.evaluated_at IS NULL
                THEN human.evaluated_at
            WHEN human.evaluated_at IS NULL
                THEN ai.evaluated_at
            WHEN ai.evaluated_at >= human.evaluated_at
                THEN ai.evaluated_at
            ELSE human.evaluated_at
        END';

    /**
     * @param array{
     *     date_from?: string,
     *     date_to?: string,
     *     tolerance?: int|float|string
     * } $filters
     */
    public function calculate(array $filters): array
    {
        $tolerance = (float) ($filters['tolerance'] ?? 10);

        $query = $this->comparisonQuery();

        $this->applyPeriod($query, $filters);

        $summary = (clone $query)
            ->selectRaw('COUNT(*) as total_compared')
            ->selectRaw(
                'SUM(
                    CASE
                        WHEN ABS(ai.score - human.score) <= CAST(? AS NUMERIC)
                            THEN 1
                        ELSE 0
                    END
                ) as agreed',
                [$tolerance]
            )
            ->selectRaw(
                'AVG(
                    ABS(ai.score - human.score)
                ) as mean_absolute_difference'
            )
            ->selectRaw(
                'AVG(
                    ai.inference_duration_sec
                ) as average_inference_duration_sec'
            )
            ->first();

        $totalCompared = (int) (
            $summary?->total_compared ?? 0
        );

        $agreed = (int) ($summary?->agreed ?? 0);

        $agreementRate = $totalCompared === 0
            ? 0.0
            : round(
                ($agreed / $totalCompared) * 100,
                2
            );

        $byModelVersion = (clone $query)
            ->select('ai.model_version')
            ->selectRaw('COUNT(*) as total_compared')
            ->selectRaw(
                'SUM(
                    CASE
                        WHEN ABS(ai.score - human.score) <= CAST(? AS NUMERIC)
                            THEN 1
                        ELSE 0
                    END
                ) as agreed',
                [$tolerance]
            )
            ->groupBy('ai.model_version')
            ->orderByRaw(
                'CASE
                    WHEN ai.model_version IS NULL THEN 1
                    ELSE 0
                END'
            )
            ->orderBy('ai.model_version')
            ->get()
            ->map(function (object $row): array {
                $modelTotal = (int) $row->total_compared;
                $modelAgreed = (int) ($row->agreed ?? 0);

                return [
                    'model_version' => $row->model_version,
                    'total_compared' => $modelTotal,
                    'agreement_rate' => $modelTotal === 0
                        ? 0.0
                        : round(
                            ($modelAgreed / $modelTotal) * 100,
                            2
                        ),
                ];
            })
            ->all();

        return [
            'period' => [
                'date_from' => $filters['date_from'] ?? null,
                'date_to' => $filters['date_to'] ?? null,
            ],
            'tolerance' => $this->normalizeTolerance(
                $tolerance
            ),
            'total_compared' => $totalCompared,
            'agreed' => $agreed,
            'agreement_rate' => $agreementRate,
            'mean_absolute_difference' => $this->roundNullable(
                $summary?->mean_absolute_difference,
                2
            ),
            'average_inference_duration_sec' => $this->roundNullable(
                $summary?->average_inference_duration_sec,
                3
            ),
            'by_model_version' => $byModelVersion,
        ];
    }

    private function comparisonQuery(): Builder
    {
        return DB::table('evaluations as ai')
            ->join(
                'evaluations as human',
                function (JoinClause $join): void {
                    $join->on(
                        'human.submission_id',
                        '=',
                        'ai.submission_id'
                    )
                        ->where('human.type', 'HUMAN')
                        ->where(
                            'human.status',
                            'COMPLETED'
                        )
                        ->whereNotNull('human.score');
                }
            )
            ->where('ai.type', 'AI')
            ->where('ai.status', 'COMPLETED')
            ->whereNotNull('ai.score');
    }

    /**
     * @param array{
     *     date_from?: string,
     *     date_to?: string
     * } $filters
     */
    private function applyPeriod(
        Builder $query,
        array $filters
    ): void {
        if (isset($filters['date_from'])) {
            $from = CarbonImmutable::parse(
                $filters['date_from'],
                'UTC'
            )->startOfDay();

            $query->whereRaw(
                '('.self::PAIR_TIME_SQL.') >= ?',
                [$from]
            );
        }

        if (isset($filters['date_to'])) {
            $until = CarbonImmutable::parse(
                $filters['date_to'],
                'UTC'
            )
                ->startOfDay()
                ->addDay();

            $query->whereRaw(
                '('.self::PAIR_TIME_SQL.') < ?',
                [$until]
            );
        }
    }

    private function roundNullable(
        mixed $value,
        int $precision
    ): ?float {
        return $value === null
            ? null
            : round((float) $value, $precision);
    }

    private function normalizeTolerance(
        float $tolerance
    ): int|float {
        return floor($tolerance) === $tolerance
            ? (int) $tolerance
            : $tolerance;
    }
}
