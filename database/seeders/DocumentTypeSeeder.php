<?php

namespace Database\Seeders;

use App\Models\DocumentType;
use Illuminate\Database\Seeder;

class DocumentTypeSeeder extends Seeder
{
    public function run(): void
    {
        $documentTypes = [
            [
                'name' => 'HSE Plan',
                'category' => 'Keselamatan',
                'description' => 'Rencana keselamatan, kesehatan kerja, dan lingkungan.',
                'requires_expiry' => false,
                'is_active' => true,
            ],
            [
                'name' => 'Job Safety Analysis (JSA)',
                'category' => 'Keselamatan',
                'description' => 'Analisis keselamatan untuk pekerjaan yang akan dilakukan.',
                'requires_expiry' => false,
                'is_active' => true,
            ],
            [
                'name' => 'Sertifikat Kompetensi K3',
                'category' => 'Sertifikasi',
                'description' => 'AK3U / sertifikat sejenis',
                'requires_expiry' => true,
                'is_active' => true,
            ],
            [
                'name' => 'Sertifikat ISO 45001',
                'category' => 'Sertifikasi',
                'description' => 'Sertifikat sistem manajemen keselamatan dan kesehatan kerja.',
                'requires_expiry' => true,
                'is_active' => true,
            ],
        ];

        foreach ($documentTypes as $documentType) {
            DocumentType::query()->updateOrCreate(
                ['name' => $documentType['name']],
                $documentType
            );
        }
    }
}
