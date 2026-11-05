<?php

namespace App\Services;

use App\Models\Submission;
use Illuminate\Support\Facades\DB;

class SubmissionService
{
    /**
     * @param  array{
     *     job_type_id: int,
     *     project_name: string,
     *     project_location?: string|null
     * }  $data
     */
    public function create(
        int $actorId,
        int $contractorId,
        array $data
    ): array {
        return DB::transaction(function () use (
            $actorId,
            $contractorId,
            $data
        ): array {
            $contractor = DB::table('contractors')
                ->where('contractor_id', $contractorId)
                ->lockForUpdate()
                ->first();

            if ($contractor === null) {
                return $this->error('Kontraktor tidak ditemukan', 404);
            }

            if (! $contractor->is_active) {
                return $this->error('Kontraktor tidak aktif', 409);
            }

            $now = now('UTC');

            $submission = Submission::query()->create([
                'submission_no' => $this->nextSubmissionNumber(
                    (int) $now->year
                ),
                'contractor_id' => $contractorId,
                'job_type_id' => $data['job_type_id'],
                'project_name' => $data['project_name'],
                'project_location' => $data['project_location'] ?? null,
                'status' => 'DRAFT',
                'current_stage' => 'Penyusunan dokumen',
                'submitted_at' => null,
            ]);

            DB::table('submission_status_history')->insert([
                'submission_id' => $submission->submission_id,
                'changed_by' => $actorId,
                'stage' => 'Penyusunan dokumen',
                'status' => 'DRAFT',
                'note' => null,
                'changed_at' => $now,
            ]);

            DB::table('audit_logs')->insert([
                'user_id' => $actorId,
                'submission_id' => $submission->submission_id,
                'action' => 'CREATE_SUBMISSION',
                'entity_type' => 'submission',
                'entity_id' => $submission->submission_id,
                'description' => 'Draft pengajuan CSMS dibuat',
                'created_at' => $now,
            ]);

            return [
                'error' => false,
                'submission' => $submission->fresh(),
            ];
        });
    }

    /**
     * @param  array{
     *     project_name?: string,
     *     project_location?: string|null,
     *     job_type_id?: int
     * }  $data
     */
    public function update(
        int $submissionId,
        int $actorId,
        int $contractorId,
        array $data
    ): array {
        return DB::transaction(function () use (
            $submissionId,
            $actorId,
            $contractorId,
            $data
        ): array {
            $submission = Submission::query()
                ->whereKey($submissionId)
                ->lockForUpdate()
                ->first();

            if ($submission === null) {
                return $this->error('Pengajuan tidak ditemukan', 404);
            }

            if ((int) $submission->contractor_id !== $contractorId) {
                return $this->error('Akses ditolak', 403);
            }

            if (! in_array(
                $submission->status,
                ['DRAFT', 'REVISION'],
                true
            )) {
                return $this->error(
                    'Pengajuan tidak dapat diperbarui pada status saat ini',
                    409
                );
            }

            if ($data === []) {
                return $this->error(
                    'Minimal satu field harus dikirim',
                    422
                );
            }

            if (
                array_key_exists('job_type_id', $data)
                && (int) $data['job_type_id']
                    !== (int) $submission->job_type_id
            ) {
                if ($submission->status !== 'DRAFT') {
                    return $this->error(
                        'Jenis pekerjaan hanya dapat diubah saat draft',
                        409
                    );
                }

                $hasDocuments = DB::table('submission_documents')
                    ->where('submission_id', $submissionId)
                    ->exists();

                if ($hasDocuments) {
                    return $this->error(
                        'Jenis pekerjaan tidak dapat diubah setelah dokumen diunggah',
                        409
                    );
                }
            }

            $submission->fill($data);
            $submission->save();

            DB::table('audit_logs')->insert([
                'user_id' => $actorId,
                'submission_id' => $submissionId,
                'action' => 'UPDATE_SUBMISSION',
                'entity_type' => 'submission',
                'entity_id' => $submissionId,
                'description' => 'Data pengajuan CSMS diperbarui',
                'created_at' => now('UTC'),
            ]);

            return [
                'error' => false,
                'submission' => $submission->fresh(),
            ];
        });
    }

    private function nextSubmissionNumber(int $year): string
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::select(
                'SELECT pg_advisory_xact_lock(
                    CAST(? AS integer),
                    CAST(? AS integer)
                )',
                [1129532755, $year]
            );
        }

        $prefix = "CSMS-{$year}-";

        $latestNumber = DB::table('submissions')
            ->where('submission_no', 'like', "{$prefix}%")
            ->orderByDesc('submission_no')
            ->value('submission_no');

        $sequence = 1;

        if (
            is_string($latestNumber)
            && preg_match(
                '/^CSMS-\d{4}-(\d+)$/',
                $latestNumber,
                $matches
            ) === 1
        ) {
            $sequence = ((int) $matches[1]) + 1;
        }

        return $prefix.str_pad(
            (string) $sequence,
            4,
            '0',
            STR_PAD_LEFT
        );
    }

    private function error(string $message, int $status): array
    {
        return [
            'error' => true,
            'message' => $message,
            'status' => $status,
        ];
    }
}
