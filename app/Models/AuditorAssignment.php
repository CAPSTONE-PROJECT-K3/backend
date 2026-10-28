<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AuditorAssignment extends Model
{
    protected $primaryKey = 'assignment_id';

    protected $fillable = [
        'submission_id',
        'auditor_id',
        'assigned_at',
        'due_date',
        'priority',
        'status',
    ];

    protected function casts(): array
    {
        return [
            'assigned_at' => 'datetime',
            'due_date' => 'datetime',
        ];
    }

    public function auditor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'auditor_id');
    }
}
