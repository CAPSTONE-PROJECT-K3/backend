<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class EvaluationCriterion extends Model
{
    protected $table = 'evaluation_criteria';

    protected $primaryKey = 'criterion_id';

    public $timestamps = false;

    protected $fillable = [
        'name',
        'evaluation_type',
        'description',
        'is_active',
    ];

        protected $casts = [
        'is_active' => 'boolean',
    ];

    public function evaluationTemplates()
    {
        return $this->belongsToMany(
            EvaluationTemplate::class,
            'evaluation_template_criteria',
            'criterion_id',
            'template_id'
        )->withPivot('weight', 'sort_order');
    }

}