<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Submission extends Model
{
    protected $primaryKey = 'submission_id';

    protected $fillable = ['submission_no', 'contractor_id', 'job_type_id', 'project_name', 'project_location', 'status', 'current_stage', 'submitted_at'];

    public static function stageFor(string $status): string
    {
        return match ($status) {
            'DRAFT' => 'UPLOAD',
            'SUBMITTED', 'DOCUMENT_REVIEW', 'REVISION' => 'VERIFICATION',
            'EVALUATION' => 'EVALUATION',
            'FINAL_REVIEW', 'APPROVED', 'REJECTED' => 'DECISION',
        };
    }

    protected function casts(): array
    {
        return ['submitted_at' => 'datetime'];
    }
}
