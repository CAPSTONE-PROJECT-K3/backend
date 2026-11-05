<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

class AssignmentActivityService
{
    public function notifyAuditor(
        int $auditorId,
        int $submissionId,
        string $submissionReference,
        string $title
    ): void {
        $now = now('UTC');
        $message = "Anda ditugaskan untuk memverifikasi pengajuan {$submissionReference}";

        DB::table('notifications')->insert([
            [
                'user_id' => $auditorId,
                'submission_id' => $submissionId,
                'category' => 'Pengajuan',
                'channel' => 'IN_APP',
                'title' => $title,
                'message' => $message,
                'is_read' => false,
                'delivery_status' => 'SENT',
                'sent_at' => $now,
                'created_at' => $now,
            ],
            [
                'user_id' => $auditorId,
                'submission_id' => $submissionId,
                'category' => 'Pengajuan',
                'channel' => 'EMAIL',
                'title' => $title,
                'message' => $message,
                'is_read' => false,
                'delivery_status' => 'PENDING',
                'sent_at' => null,
                'created_at' => $now,
            ],
        ]);
    }

    public function recordAudit(
        ?int $actorId,
        int $submissionId,
        string $action,
        int $assignmentId,
        string $description
    ): void {
        DB::table('audit_logs')->insert([
            'user_id' => $actorId,
            'submission_id' => $submissionId,
            'action' => $action,
            'entity_type' => 'auditor_assignment',
            'entity_id' => $assignmentId,
            'description' => $description,
            'created_at' => now('UTC'),
        ]);
    }
}
