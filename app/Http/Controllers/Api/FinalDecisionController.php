<?php

namespace App\Http\Controllers\Api;

use App\Http\Requests\StoreFinalDecisionRequest;
use App\Services\FinalDecisionService;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class FinalDecisionController extends ApiController
{
    public function store(
        StoreFinalDecisionRequest $request,
        int $id,
        FinalDecisionService $service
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
            return $this->error(
                'Akses ditolak',
                [],
                403
            );
        }

        $result = $service->create(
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

        $decision = $result['decision'];
        $qualification = $result['qualification'];

        return $this->success(
            [
                'decision_id' => (int) $decision->decision_id,
                'submission_id' => (int) $decision->submission_id,
                'decision' => $decision->decision,
                'ai_score' => $decision->ai_score === null
                    ? null
                    : (float) $decision->ai_score,
                'manual_score' => (float) $decision->manual_score,
                'final_score' => (float) $decision->final_score,
                'submission_status' => $result['submission_status'],
                'decided_at' => $this->isoUtc(
                    $decision->decided_at
                ),
                'qualification' => $qualification === null
                    ? null
                    : [
                        'qualification_id' => (int) $qualification->qualification_id,
                        'level' => $qualification->level,
                        'score' => (float) $qualification->score,
                        'valid_until' => $this->isoUtc(
                            $qualification->valid_until
                        ),
                    ],
            ],
            'Keputusan akhir berhasil disimpan',
            201
        );
    }

    public function show(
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

        $submission = DB::table('submissions')
            ->where('submission_id', $id)
            ->first([
                'submission_id',
                'contractor_id',
            ]);

        if ($submission === null) {
            return $this->error(
                'Pengajuan tidak ditemukan',
                [],
                404
            );
        }

        if (! $this->canAccessSubmission(
            $user,
            $submission
        )) {
            return $this->error(
                'Akses ditolak',
                [],
                403
            );
        }

        $decision = DB::table('decisions')
            ->where('submission_id', $id)
            ->first();

        if ($decision === null) {
            return $this->error(
                'Keputusan akhir belum tersedia',
                [],
                404
            );
        }

        $data = [
            'decision_id' => (int) $decision->decision_id,
            'submission_id' => (int) $decision->submission_id,
            'decision' => $decision->decision,
            'final_score' => (float) $decision->final_score,
            'note' => $decision->note,
            'reason' => $decision->reason,
            'decided_at' => $this->isoUtc(
                $decision->decided_at
            ),
        ];

        if ($user->role?->name !== 'contractor') {
            $data['ai_score'] = $decision->ai_score === null
                ? null
                : (float) $decision->ai_score;

            $data['manual_score'] =
                (float) $decision->manual_score;
        }

        return $this->success($data);
    }

    public function qualifications(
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

        $contractorExists = DB::table('contractors')
            ->where('contractor_id', $id)
            ->exists();

        if (! $contractorExists) {
            return $this->error(
                'Kontraktor tidak ditemukan',
                [],
                404
            );
        }

        $role = $user->role?->name;

        if (! in_array(
            $role,
            ['admin', 'auditor', 'contractor'],
            true
        )) {
            return $this->error(
                'Akses ditolak',
                [],
                403
            );
        }

        if (
            $role === 'contractor'
            && (
                $user->contractor_id === null
                || (int) $user->contractor_id !== $id
            )
        ) {
            return $this->error(
                'Data kualifikasi bukan milik kontraktor',
                [],
                403
            );
        }

        if ($role === 'auditor') {
            $hasAssignment = DB::table(
                'auditor_assignments as assignment'
            )
                ->join(
                    'submissions as submission',
                    'submission.submission_id',
                    '=',
                    'assignment.submission_id'
                )
                ->where('submission.contractor_id', $id)
                ->where(
                    'assignment.auditor_id',
                    $user->getAuthIdentifier()
                )
                ->whereIn('assignment.status', [
                    'PENDING',
                    'IN_PROGRESS',
                    'COMPLETED',
                ])
                ->exists();

            if (! $hasAssignment) {
                return $this->error(
                    'Kontraktor tidak terkait dengan tugas auditor',
                    [],
                    403
                );
            }
        }

        $query = DB::table(
            'contractor_qualifications as qualification'
        )
            ->join(
                'decisions as decision',
                'decision.decision_id',
                '=',
                'qualification.decision_id'
            )
            ->join(
                'submissions as submission',
                'submission.submission_id',
                '=',
                'decision.submission_id'
            )
            ->where('submission.contractor_id', $id);

        if ($role === 'auditor') {
            $query->whereExists(function ($assignment) use ($user) {
                $assignment
                    ->selectRaw('1')
                    ->from(
                        'auditor_assignments as assignment'
                    )
                    ->whereColumn(
                        'assignment.submission_id',
                        'submission.submission_id'
                    )
                    ->where(
                        'assignment.auditor_id',
                        $user->getAuthIdentifier()
                    )
                    ->whereIn('assignment.status', [
                        'PENDING',
                        'IN_PROGRESS',
                        'COMPLETED',
                    ]);
            });
        }

        $now = now('UTC');

        $qualifications = $query
            ->orderByDesc('qualification.valid_until')
            ->orderByDesc('qualification.qualification_id')
            ->get([
                'qualification.qualification_id',
                'qualification.decision_id',
                'submission.submission_no',
                'qualification.level',
                'qualification.score',
                'qualification.valid_from',
                'qualification.valid_until',
            ])
            ->map(fn (object $qualification): array => [
                'qualification_id' => (int) $qualification->qualification_id,
                'decision_id' => (int) $qualification->decision_id,
                'submission_no' => $qualification->submission_no,
                'level' => $qualification->level,
                'score' => (float) $qualification->score,
                'valid_from' => $this->isoUtc(
                    $qualification->valid_from
                ),
                'valid_until' => $this->isoUtc(
                    $qualification->valid_until
                ),
                'is_active' => $qualification->valid_until !== null
                    && CarbonImmutable::parse(
                        $qualification->valid_until,
                        'UTC'
                    )->gte($now),
            ])
            ->all();

        return $this->success($qualifications);
    }

    private function canAccessSubmission(
        object $user,
        object $submission
    ): bool {
        $role = $user->role?->name;

        if ($role === 'admin') {
            return true;
        }

        if ($role === 'contractor') {
            return $user->contractor_id !== null
                && (int) $user->contractor_id
                    === (int) $submission->contractor_id;
        }

        if ($role !== 'auditor') {
            return false;
        }

        return DB::table('auditor_assignments')
            ->where(
                'submission_id',
                $submission->submission_id
            )
            ->where(
                'auditor_id',
                $user->getAuthIdentifier()
            )
            ->whereIn('status', [
                'PENDING',
                'IN_PROGRESS',
                'COMPLETED',
            ])
            ->exists();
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
