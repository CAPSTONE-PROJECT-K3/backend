<?php

namespace App\Services;

use InvalidArgumentException;

class FinalScoreCalculator
{
    private const AI_WEIGHT = 0.4;

    private const MANUAL_WEIGHT = 0.6;

    /**
     * @return array{
     *     ai_score: float|null,
     *     manual_score: float|null,
     *     weight_ai: float,
     *     weight_manual: float,
     *     final_score: float|null,
     *     difference: float|null
     * }
     */
    public function calculate(
        ?float $aiScore,
        ?float $manualScore
    ): array {
        $this->validateScore($aiScore, 'AI');
        $this->validateScore($manualScore, 'manual');

        $finalScore = match (true) {
            $aiScore !== null && $manualScore !== null => round(
                ($aiScore * self::AI_WEIGHT)
                + ($manualScore * self::MANUAL_WEIGHT),
                2
            ),
            $aiScore !== null => round($aiScore, 2),
            $manualScore !== null => round($manualScore, 2),
            default => null,
        };

        $difference = $aiScore !== null
            && $manualScore !== null
                ? round(abs($aiScore - $manualScore), 2)
                : null;

        return [
            'ai_score' => $aiScore,
            'manual_score' => $manualScore,
            'weight_ai' => self::AI_WEIGHT,
            'weight_manual' => self::MANUAL_WEIGHT,
            'final_score' => $finalScore,
            'difference' => $difference,
        ];
    }

    private function validateScore(
        ?float $score,
        string $source
    ): void {
        if (
            $score !== null
            && ($score < 0 || $score > 100)
        ) {
            throw new InvalidArgumentException(
                "Skor {$source} harus berada di antara 0 dan 100"
            );
        }
    }
}
