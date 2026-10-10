<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

class EvaluationTemplate extends Model
{
    protected $table = 'evaluation_templates';

    protected $primaryKey = 'template_id';

    protected $fillable = [
        'job_type_id',
        'name',
        'version',
        'is_active',
    ];

    protected $casts = [
        'version' => 'integer',
        'is_active' => 'boolean',
    ];

    public function jobType(): BelongsTo
    {
        return $this->belongsTo(
            JobType::class,
            'job_type_id',
            'job_type_id'
        );
    }

    public function criteria(): BelongsToMany
    {
        return $this->belongsToMany(
            EvaluationCriterion::class,
            'evaluation_template_criteria',
            'template_id',
            'criterion_id'
        )->withPivot('weight', 'sort_order');
    }
}