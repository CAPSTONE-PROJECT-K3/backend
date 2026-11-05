<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class SubmissionDocument extends Model
{
    protected $primaryKey = 'submission_document_id';

    protected $fillable = [
        'submission_id',
        'document_type_id',
        'status',
        'valid_from',
        'valid_until',
        'reviewer_id',
        'reviewer_note',
        'reviewed_at',
    ];

    protected function casts(): array
    {
        return [
            'valid_from' => 'date:Y-m-d',
            'valid_until' => 'date:Y-m-d',
            'reviewed_at' => 'datetime',
        ];
    }

    public function submission(): BelongsTo
    {
        return $this->belongsTo(
            Submission::class,
            'submission_id',
            'submission_id'
        );
    }

    public function documentType(): BelongsTo
    {
        return $this->belongsTo(
            DocumentType::class,
            'document_type_id',
            'document_type_id'
        );
    }

    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(
            User::class,
            'reviewer_id',
            'user_id'
        );
    }

    public function versions(): HasMany
    {
        return $this->hasMany(
            DocumentVersion::class,
            'submission_document_id',
            'submission_document_id'
        );
    }

    public function latestVersion(): HasOne
    {
        return $this->hasOne(
            DocumentVersion::class,
            'submission_document_id',
            'submission_document_id'
        )->latestOfMany('version_no');
    }
}
