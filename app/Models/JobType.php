<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

class JobType extends Model
{
    protected $table = 'job_types';

    protected $primaryKey = 'job_type_id';

    public $timestamps = false;

    protected $fillable = [
        'name',
        'description',
        'is_active',
    ];

    protected $casts = [
        'is_active' => 'boolean',
    ];

    public function evaluationTemplates(): HasMany
    {
        return $this->hasMany(
            EvaluationTemplate::class,
            'job_type_id',
            'job_type_id'
        );
    }

    public function documentTypes(): BelongsToMany
    {
        return $this->belongsToMany(
            DocumentType::class,
            'document_requirements',
            'job_type_id',
            'document_type_id'
        )->withPivot('is_required');
    }
}
