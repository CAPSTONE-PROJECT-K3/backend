<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PlagiarismCheck extends Model
{
    protected $primaryKey = 'plagiarism_check_id';

    public $timestamps = false;

    protected $fillable = [
        'version_id',
        'matched_version_id',
        'similarity_score',
        'status',
        'result_summary',
        'report_path',
        'model_name',
        'model_version',
        'checked_at',
        'created_at',
    ];

    protected $hidden = [
        'report_path',
    ];

    protected function casts(): array
    {
        return [
            'similarity_score' => 'decimal:2',
            'checked_at' => 'datetime',
            'created_at' => 'datetime',
        ];
    }

    public function version(): BelongsTo
    {
        return $this->belongsTo(
            DocumentVersion::class,
            'version_id',
            'version_id'
        );
    }

    public function matchedVersion(): BelongsTo
    {
        return $this->belongsTo(
            DocumentVersion::class,
            'matched_version_id',
            'version_id'
        );
    }
}
