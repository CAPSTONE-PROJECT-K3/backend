<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;

class DocumentVersion extends Model
{
    protected $primaryKey = 'version_id';

    public $timestamps = false;

    protected $fillable = [
        'submission_document_id',
        'version_no',
        'file_name',
        'file_path',
        'mime_type',
        'file_size',
        'uploaded_by',
        'uploaded_at',
    ];

    protected $hidden = [
        'file_path',
    ];

    protected function casts(): array
    {
        return [
            'file_size' => 'integer',
            'uploaded_at' => 'datetime',
        ];
    }

    public function submissionDocument(): BelongsTo
    {
        return $this->belongsTo(
            SubmissionDocument::class,
            'submission_document_id',
            'submission_document_id'
        );
    }

    public function uploader(): BelongsTo
    {
        return $this->belongsTo(
            User::class,
            'uploaded_by',
            'user_id'
        );
    }

    public function plagiarismCheck(): HasOne
    {
        return $this->hasOne(
            PlagiarismCheck::class,
            'version_id',
            'version_id'
        );
    }
}
