<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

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

    public function evaluationTemplates()
    {
        return $this->hasMany(
            EvaluationTemplate::class,
            'job_type_id',
            'job_type_id'
        );
    }

}