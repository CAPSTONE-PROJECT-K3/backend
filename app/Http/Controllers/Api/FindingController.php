<?php

namespace App\Http\Controllers\Api;

use App\Http\Requests\IndexFindingsRequest;
use App\Http\Requests\StoreFindingRequest;
use App\Models\Finding;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Throwable;

class FindingController extends ApiController
{
    public function store(
        StoreFindingRequest $request,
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
            return $this->error(
                'Akses ditolak',
                [],
                403
            );
        }
        $submissionExists = DB::table('submissions')
            ->where('submission_id', $id)
            ->exists();

        if (! $submissionExists) {
            return $this->error(
                'Pengajuan tidak ditemukan',
                [],
                404
            );
        }

        $isAssigned = DB::table('auditor_assignments')
            ->where('submission_id', $id)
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

        if (! $isAssigned) {
            return $this->error(
                'Pengajuan bukan bagian dari tugas auditor',
                [],
                403
            );
        }

        $data = $request->validated();
        $evidencePath = null;

        if ($request->hasFile('evidence')) {
            $storedPath = $request->file('evidence')->store(
                "findings/{$id}",
                'public'
            );

            if (! is_string($storedPath)) {
                return $this->error(
                    'File bukti gagal disimpan',
                    [],
                    500
                );
            }

            $evidencePath = $storedPath;
        }

        try {
            $finding = Finding::query()->create([
                'submission_id' => $id,
                'evaluation_id' => $data['evaluation_id'] ?? null,
                'created_by' => (int) $user->getAuthIdentifier(),
                'finding_type' => $data['finding_type'],
                'description' => $data['description'],
                'severity' => $data['severity'],
                'evidence_path' => $evidencePath,
            ]);
        } catch (Throwable $exception) {
            if ($evidencePath !== null) {
                Storage::disk('public')->delete(
                    $evidencePath
                );
            }

            throw $exception;
        }

        return $this->success(
            [
                'finding_id' => $finding->finding_id,
                'submission_id' => $finding->submission_id,
                'evaluation_id' => $finding->evaluation_id,
                'finding_type' => $finding->finding_type,
                'severity' => $finding->severity,
                'created_by' => $finding->created_by,
                'created_at' => $finding->created_at
                    ?->utc()
                    ->toIso8601String(),
            ],
            'Temuan berhasil dicatat',
            201
        );
    }

    public function index(
        IndexFindingsRequest $request,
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

        if (! in_array(
            $user->role?->name,
            ['admin', 'auditor', 'contractor'],
            true
        )) {
            return $this->error(
                'Akses ditolak',
                [],
                403
            );
        }
        $submission = DB::table('submissions')
            ->where('submission_id', $id)
            ->first([
                'submission_id',
                'contractor_id',
                'status',
            ]);

        if ($submission === null) {
            return $this->error(
                'Pengajuan tidak ditemukan',
                [],
                404
            );
        }

        if ($user->role?->name === 'auditor') {
            $isAssigned = DB::table('auditor_assignments')
                ->where('submission_id', $id)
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

            if (! $isAssigned) {
                return $this->error(
                    'Pengajuan bukan bagian dari tugas auditor',
                    [],
                    403
                );
            }
        }

        if ($user->role?->name === 'contractor') {
            $isOwner = $user->contractor_id !== null
                && (int) $submission->contractor_id
                    === (int) $user->contractor_id;

            if (! $isOwner) {
                return $this->error(
                    'Pengajuan bukan milik kontraktor',
                    [],
                    403
                );
            }

            if (! in_array(
                $submission->status,
                ['APPROVED', 'REJECTED'],
                true
            )) {
                return $this->error(
                    'Temuan belum dapat diakses sebelum keputusan akhir',
                    [],
                    403
                );
            }
        }

        $filters = $request->validated();

        $query = Finding::query()
            ->with('creator:user_id,name')
            ->where('submission_id', $id);

        if (isset($filters['severity'])) {
            $query->where(
                'severity',
                $filters['severity']
            );
        }

        if (isset($filters['evaluation_id'])) {
            $query->where(
                'evaluation_id',
                $filters['evaluation_id']
            );
        }

        $findings = $query
            ->orderByDesc('created_at')
            ->orderByDesc('finding_id')
            ->get();

        $data = $findings
            ->map(
                fn (Finding $finding): array => [
                    'finding_id' => $finding->finding_id,
                    'evaluation_id' => $finding->evaluation_id,
                    'finding_type' => $finding->finding_type,
                    'description' => $finding->description,
                    'severity' => $finding->severity,
                    'evidence_path' => $finding->evidence_path !== null
                            ? Storage::disk('public')->url(
                                $finding->evidence_path
                            )
                            : null,
                    'created_by' => $finding->creator === null
                        ? null
                        : [
                            'user_id' => $finding->creator->user_id,
                            'name' => $finding->creator->name,
                        ],
                    'created_at' => $finding->created_at
                        ?->utc()
                        ->toIso8601String(),
                ]
            )
            ->all();

        return $this->success($data);
    }
}
