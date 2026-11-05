<?php

namespace App\Http\Controllers\Api;

use App\Models\Submission;
use App\Services\SubmissionDocumentService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class ContractorDashboardController extends ApiController
{
    public function __invoke(Request $request, SubmissionDocumentService $documents): JsonResponse
    {
        $user = $request->user();

        if ($user->role?->name !== 'contractor' || $user->contractor_id === null) {
            return $this->error('Akses ditolak', [], 403);
        }

        $query = Submission::query()->where('contractor_id', $user->contractor_id);
        $counts = (clone $query)->selectRaw('status, COUNT(*) as total')->groupBy('status')->pluck('total', 'status');
        $latest = (clone $query)->orderByDesc('submission_id')->first();
        $items = [];

        if ($latest !== null) {
            $checklist = $documents->getChecklist($latest->submission_id, $user);
            $items = collect($checklist['data']['items'])->map(fn (array $item): array => [
                'label' => $item['name'],
                'status' => match ($item['submission_document']['status'] ?? null) {
                    'VALID' => 'Lengkap',
                    'INVALID', 'REVISION_REQUIRED' => 'Perlu Update',
                    'PENDING' => 'Menunggu Verifikasi',
                    default => 'Belum Unggah',
                },
            ])->all();
        }

        $history = DB::table('submissions')
            ->leftJoin('decisions', 'decisions.submission_id', '=', 'submissions.submission_id')
            ->where('submissions.contractor_id', $user->contractor_id)
            ->orderByDesc('submissions.submission_id')
            ->limit(10)
            ->get([
                'submissions.submission_id as id',
                'submissions.submission_no as number',
                'submissions.submitted_at',
                'submissions.status',
                'submissions.current_stage',
                'decisions.final_score',
            ])
            ->map(fn (object $row): array => [
                'id' => $row->id,
                'number' => $row->number,
                'submitted_at' => $row->submitted_at,
                'status' => match ($row->status) {
                    'APPROVED' => 'Lulus - Disetujui',
                    'REJECTED' => 'Gagal - Ditolak',
                    default => $row->current_stage ?? $row->status,
                },
                'final_score' => $row->final_score === null ? null : (float) $row->final_score,
                'nilai' => $row->final_score === null ? 'Belum Dinilai' : number_format((float) $row->final_score, 2, '.', ''),
            ])->all();

        return $this->success([
            'summary' => [
                'total_submissions' => $counts->sum(),
                'in_review' => $counts->except(['DRAFT', 'APPROVED', 'REJECTED'])->sum(),
                'approved' => (int) ($counts['APPROVED'] ?? 0),
                'rejected' => (int) ($counts['REJECTED'] ?? 0),
            ],
            'documents' => $items,
            'history' => $history,
        ]);
    }
}
