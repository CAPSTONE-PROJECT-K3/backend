<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Evaluation extends Model
{
    protected $primaryKey = 'evaluation_id';

    protected $fillable = [
        'submission_id',
        'assignment_id',
        'template_id',
        'evaluator_id',
        'type',
        'status',
        'score',
        'confidence',
        'recommendation',
        'raw_response',
        'model_name',
        'model_version',
        'inference_duration_sec',
        'evaluated_at',
        'rejected_at',
        'rejection_note',
    ];

    protected $hidden = [
        'raw_response',
    ];

    protected function casts(): array
    {
        return [
            'score' => 'decimal:2',
            'confidence' => 'decimal:4',
            'raw_response' => 'array',
            'inference_duration_sec' => 'decimal:3',
            'evaluated_at' => 'datetime',
            'rejected_at' => 'datetime',
        ];
    }

    public function assignment(): BelongsTo
    {
        return $this->belongsTo(
            AuditorAssignment::class,
            'assignment_id',
            'assignment_id'
        );
    }

    public function template(): BelongsTo
    {
        return $this->belongsTo(
            EvaluationTemplate::class,
            'template_id',
            'template_id'
        );
    }

    public function evaluator(): BelongsTo
    {
        return $this->belongsTo(
            User::class,
            'evaluator_id'
        );
    }

    public function details(): HasMany
    {
        return $this->hasMany(
            EvaluationDetail::class,
            'evaluation_id',
            'evaluation_id'
        );
    }

    public function findings(): HasMany
    {
        return $this->hasMany(
            Finding::class,
            'evaluation_id',
            'evaluation_id'
        );
    }
}
