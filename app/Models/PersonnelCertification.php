<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PersonnelCertification extends Model
{
    protected $table = 'personnel_certifications';

    protected $primaryKey = 'certification_id';

    protected $fillable = [
        'personnel_id',
        'certificate_name',
        'certificate_number',
        'issued_at',
        'expires_at',
    ];

    protected $casts = [
        'issued_at' => 'date:Y-m-d',
        'expires_at' => 'date:Y-m-d',
    ];

    protected $appends = [
        'certificate_status',
    ];

    public function personnel(): BelongsTo
    {
        return $this->belongsTo(
            SafetyPersonnel::class,
            'personnel_id',
            'personnel_id'
        );
    }

    public function getCertificateStatusAttribute(): string
    {
        $expiry = $this->expires_at->toDateString();
        $today = today()->toDateString();
        $warningDate = today()->addDays(30)->toDateString();

        if ($expiry < $today) {
            return 'EXPIRED';
        }

        if ($expiry <= $warningDate) {
            return 'EXPIRING_SOON';
        }

        return 'ACTIVE';
    }
}