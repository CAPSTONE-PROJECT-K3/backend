<?php

namespace App\Http\Controllers\Api;

use App\Models\Evaluation;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class AiReviewController extends ApiController
{
    public function reject(Request $request, int $id): JsonResponse
    {
        $data = $request->validate(['note' => ['required', 'string', 'max:5000']]);

        return $this->startManual($request, $id, $data['note']);
    }

    public function manual(Request $request, int $id): JsonResponse
    {
        return $this->startManual($request, $id);
    }

    private function startManual(Request $request, int $id, ?string $note = null): JsonResponse
    {
        $actor = $request->user();
        if ($actor?->role?->name !== 'auditor') {
            return $this->error('Akses ditolak', [], 403);
        }

        return DB::transaction(function () use ($id, $note, $actor): JsonResponse {
            $source = Evaluation::query()->find($id);
            if ($source === null || $source->type !== 'AI') {
                return $this->error('Evaluasi AI tidak ditemukan', [], 404);
            }
            $submission = DB::table('submissions')->where('submission_id', $source->submission_id)->lockForUpdate()->first();
            $assignment = DB::table('auditor_assignments')->where('assignment_id', $source->assignment_id)->lockForUpdate()->first();
            if ($assignment === null || (int) $assignment->auditor_id !== (int) $actor->getAuthIdentifier()) {
                return $this->error('Evaluasi bukan bagian dari tugas auditor', [], 403);
            }
            if ($submission?->status !== 'EVALUATION' || ! in_array($assignment->status, ['PENDING', 'IN_PROGRESS'], true)) {
                return $this->error('Pengajuan atau penugasan sudah tidak aktif', [], 409);
            }
            $ai = Evaluation::query()->whereKey($id)->lockForUpdate()->firstOrFail();
            if ($note !== null && ($ai->status !== 'DRAFT' || $ai->rejected_at !== null)) {
                return $this->error('Hanya draft AI yang belum ditolak dapat ditolak', [], 409);
            }
            $manual = Evaluation::query()->where('submission_id', $ai->submission_id)->where('type', 'HUMAN')->lockForUpdate()->first();
            if ($manual !== null && ($manual->status !== 'DRAFT' || (int) $manual->evaluator_id !== (int) $actor->getAuthIdentifier())) {
                return $this->error('Draft manual tidak dapat dilanjutkan oleh auditor ini', [], 409);
            }
            if ($manual === null) {
                $manual = Evaluation::query()->create([
                    'submission_id' => $ai->submission_id, 'assignment_id' => $ai->assignment_id,
                    'template_id' => $ai->template_id, 'evaluator_id' => $actor->getAuthIdentifier(),
                    'type' => 'HUMAN', 'status' => 'DRAFT',
                ]);
            }
            if ($note !== null) {
                $ai->update(['rejected_at' => now('UTC'), 'rejection_note' => $note]);
            }
            DB::table('audit_logs')->insert([
                'user_id' => $actor->getAuthIdentifier(), 'submission_id' => $ai->submission_id,
                'action' => $note !== null ? 'REJECT_AI_SCORING' : 'START_MANUAL_SCORING',
                'entity_type' => 'evaluation', 'entity_id' => $ai->evaluation_id,
                'description' => $note ?? 'Evaluasi diteruskan ke penilaian manual', 'created_at' => now('UTC'),
            ]);

            return $this->success(['evaluation_id' => $manual->evaluation_id, 'submission_id' => $ai->submission_id], 'Draft manual siap dinilai');
        });
    }
}
