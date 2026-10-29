<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class SafetyPersonnel extends Model
{
    protected $table = 'safety_personnel';

    protected $primaryKey = 'personnel_id';

    protected $fillable = [
        'full_name',
        'company_name',
        'phone',
        'is_active',
    ];

    protected $casts = [
        'is_active' => 'boolean',
    ];

    public function certifications(): HasMany
    {
        return $this->hasMany(
            PersonnelCertification::class,
            'personnel_id',
            'personnel_id'
        );
    }
}