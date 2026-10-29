<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Finding extends Model
{
    protected $primaryKey = 'finding_id';

    protected $fillable = [
        'submission_id',
        'evaluation_id',
        'created_by',
        'finding_type',
        'description',
        'severity',
        'evidence_path',
    ];

    public function evaluation(): BelongsTo
    {
        return $this->belongsTo(
            Evaluation::class,
            'evaluation_id',
            'evaluation_id'
        );
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(
            User::class,
            'created_by'
        );
    }
}
