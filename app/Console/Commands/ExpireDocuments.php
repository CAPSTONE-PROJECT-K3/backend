<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class ExpireDocuments extends Command
{
    protected $signature = 'documents:expire';

    protected $description = 'Tandai dokumen kedaluwarsa INVALID dan kirim notifikasi in-app';

    public function handle(): int
    {
        $today = today(config('app.timezone'))->toDateString();
        $expired = 0;
        DB::table('submission_documents')->where('valid_until', '<', $today)
            ->whereIn('status', ['PENDING', 'VALID', 'REVISION_REQUIRED'])
            ->chunkById(100, function ($documents) use ($today, &$expired): void {
                foreach ($documents as $candidate) {
                    $expired += DB::transaction(function () use ($candidate, $today): int {
                        $document = DB::table('submission_documents')
                            ->where('submission_document_id', $candidate->submission_document_id)
                            ->where('valid_until', '<', $today)
                            ->whereIn('status', ['PENDING', 'VALID', 'REVISION_REQUIRED'])
                            ->lockForUpdate()->first();
                        if ($document === null) {
                            return 0;
                        }
                        $submission = DB::table('submissions')->where('submission_id', $document->submission_id)->first();
                        $name = DB::table('document_types')->where('document_type_id', $document->document_type_id)->value('name');
                        $recipients = DB::table('users as u')->join('roles as r', 'r.id_role', '=', 'u.role_id')
                            ->where('u.is_active', true)
                            ->where(function ($query) use ($submission): void {
                                $query->where(function ($owners) use ($submission): void {
                                    $owners->where('r.name', 'contractor')->where('u.contractor_id', $submission->contractor_id);
                                })->orWhere(function ($auditors) use ($submission): void {
                                    $auditors->where('r.name', 'auditor')->whereExists(function ($assignments) use ($submission): void {
                                        $assignments->selectRaw('1')->from('auditor_assignments as a')
                                            ->whereColumn('a.auditor_id', 'u.user_id')->where('a.submission_id', $submission->submission_id)
                                            ->whereIn('a.status', ['PENDING', 'IN_PROGRESS']);
                                    });
                                });
                            })->get(['u.user_id', 'r.name as role']);
                        $now = now('UTC');
                        DB::table('submission_documents')->where('submission_document_id', $document->submission_document_id)
                            ->update(['status' => 'INVALID', 'updated_at' => $now]);
                        foreach ($recipients as $recipient) {
                            DB::table('notifications')->insert([
                                'user_id' => $recipient->user_id,
                                'submission_id' => $submission->submission_id,
                                'category' => $recipient->role === 'contractor' ? 'Dokumen' : 'Evaluasi',
                                'channel' => 'IN_APP',
                                'title' => 'Dokumen kedaluwarsa',
                                'message' => "Dokumen {$name} (#{$document->submission_document_id}) pada pengajuan {$submission->submission_no} telah kedaluwarsa pada {$document->valid_until}. Segera unggah dokumen terbaru.",
                                'is_read' => false,
                                'delivery_status' => 'SENT',
                                'sent_at' => $now,
                                'created_at' => $now,
                            ]);
                        }

                        return 1;
                    });
                }
            }, 'submission_document_id');
        $this->info("{$expired} dokumen ditandai kedaluwarsa.");

        return self::SUCCESS;
    }
}
