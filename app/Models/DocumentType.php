<?php

namespace App\Models;

use Database\Factories\DocumentTypeFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

class DocumentType extends Model
{
    /** @use HasFactory<DocumentTypeFactory> */
    use HasFactory;

    protected $table = 'document_types';

    protected $primaryKey = 'document_type_id';

    public $timestamps = false;

    protected $fillable = [
        'name',
        'category',
        'description',
        'requires_expiry',
        'is_active',
    ];

    protected function casts(): array
    {
        return [
            'requires_expiry' => 'boolean',
            'is_active' => 'boolean',
        ];
    }

    public function jobTypes(): BelongsToMany
    {
        return $this->belongsToMany(
            JobType::class,
            'document_requirements',
            'document_type_id',
            'job_type_id'
        )
            ->withPivot('is_required');
    }
}
