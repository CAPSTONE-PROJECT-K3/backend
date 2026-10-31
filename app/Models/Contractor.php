<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Contractor extends Model
{
    protected $primaryKey = 'contractor_id';

    protected $fillable = [
        'category_id',
        'company_name',
        'npwp',
        'pic_name',
        'email',
        'phone',
        'address',
        'region',
        'is_active',
    ];

    protected function casts(): array
    {
        return ['is_active' => 'boolean'];
    }
}
