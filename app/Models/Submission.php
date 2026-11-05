<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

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
    protected $fillable = [
        'submission_no',
        'contractor_id',
        'job_type_id',
        'project_name',
        'project_location',
        'submitted_at',
        'current_stage',
        'status',
    ];

    protected function casts(): array
    {
        return [
            'submitted_at' => 'datetime',
        ];
    }

    public function contractor(): BelongsTo
    {
        return $this->belongsTo(
            Contractor::class,
            'contractor_id',
            'contractor_id'
        );
    }

    public function jobType(): BelongsTo
    {
        return $this->belongsTo(
            JobType::class,
            'job_type_id',
            'job_type_id'
        );
    }

    public function documents(): HasMany
    {
        return $this->hasMany(
            SubmissionDocument::class,
            'submission_id',
            'submission_id'
        );
    }

    public function assignments(): HasMany
    {
        return $this->hasMany(
            AuditorAssignment::class,
            'submission_id',
            'submission_id'
        );
    }

    public function evaluations(): HasMany
    {
        return $this->hasMany(
            Evaluation::class,
            'submission_id',
            'submission_id'
        );
    }
}
