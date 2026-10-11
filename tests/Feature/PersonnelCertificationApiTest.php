
<?php

use App\Models\SafetyPersonnel;
use App\Models\PersonnelCertification;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

it('can add a certification to safety personnel', function () {
    $personnel = SafetyPersonnel::create([
        'full_name' => 'Budi Santoso',
    ]);

    $this->postJson(
        "/api/safety-personnel/{$personnel->personnel_id}/certifications",
        [
            'certificate_name' => 'Ahli K3 Migas',
            'certificate_number' => 'K3M-2026-001',
            'issued_at' => '2026-01-01',
            'expires_at' => today()->addDays(90)->toDateString(),
        ]
    )
        ->assertCreated()
        ->assertJsonPath('data.certificate_status', 'ACTIVE');

    $this->assertDatabaseHas('personnel_certifications', [
        'personnel_id' => $personnel->personnel_id,
        'certificate_number' => 'K3M-2026-001',
    ]);
});

it('can list and filter certifications by status', function () {
    $personnel = SafetyPersonnel::create([
        'full_name' => 'Budi Santoso',
    ]);

    PersonnelCertification::create([
        'personnel_id' => $personnel->personnel_id,
        'certificate_name' => 'Ahli K3 Migas',
        'certificate_number' => 'K3-001',
        'expires_at' => today()->addDays(15)->toDateString(),
    ]);

    PersonnelCertification::create([
        'personnel_id' => $personnel->personnel_id,
        'certificate_name' => 'Auditor SMK3',
        'certificate_number' => 'AUD-002',
        'expires_at' => today()->subDay()->toDateString(),
    ]);

    $this->getJson(
        "/api/safety-personnel/{$personnel->personnel_id}/certifications?status=EXPIRING_SOON"
    )
        ->assertOk()
        ->assertJsonPath('total', 1)
        ->assertJsonPath('data.0.certificate_name', 'Ahli K3 Migas');
});

it('can view and update a certification', function () {
    $personnel = SafetyPersonnel::create([
        'full_name' => 'Budi Santoso',
    ]);

    $certification = PersonnelCertification::create([
        'personnel_id' => $personnel->personnel_id,
        'certificate_name' => 'Ahli K3 Umum',
        'certificate_number' => 'K3U-001',
        'expires_at' => today()->addYear()->toDateString(),
    ]);

    $url = "/api/safety-personnel/{$personnel->personnel_id}/certifications/{$certification->certification_id}";

    $this->getJson($url)
        ->assertOk()
        ->assertJsonPath('data.certificate_number', 'K3U-001');

    $this->patchJson($url, [
        'certificate_number' => 'K3U-002',
    ])
        ->assertOk()
        ->assertJsonPath('data.certificate_number', 'K3U-002');
});

it('prevents accessing another persons certification', function () {
    $budi = SafetyPersonnel::create([
        'full_name' => 'Budi Santoso',
    ]);

    $siti = SafetyPersonnel::create([
        'full_name' => 'Siti Nurhaliza',
    ]);

    $certification = PersonnelCertification::create([
        'personnel_id' => $budi->personnel_id,
        'certificate_name' => 'Auditor SMK3',
        'certificate_number' => 'AUD-001',
        'expires_at' => today()->addYear()->toDateString(),
    ]);

    $url = "/api/safety-personnel/{$siti->personnel_id}/certifications/{$certification->certification_id}";

    $this->getJson($url)->assertNotFound();

    $this->patchJson($url, [
        'certificate_number' => 'AUD-999',
    ])->assertNotFound();
});

it('rejects certification with invalid dates', function () {
    $personnel = SafetyPersonnel::create([
        'full_name' => 'Budi Santoso',
    ]);

    $this->postJson(
        "/api/safety-personnel/{$personnel->personnel_id}/certifications",
        [
            'certificate_name' => 'Ahli K3 Umum',
            'certificate_number' => 'K3U-001',
            'issued_at' => '2027-01-01',
            'expires_at' => '2026-01-01',
        ]
    )
        ->assertStatus(422)
        ->assertJsonValidationErrors(['expires_at']);
});

it('identifies expired certifications automatically', function () {
    $personnel = SafetyPersonnel::create([
        'full_name' => 'Budi Santoso',
    ]);

    $certification = PersonnelCertification::create([
        'personnel_id' => $personnel->personnel_id,
        'certificate_name' => 'Auditor SMK3',
        'certificate_number' => 'AUD-001',
        'expires_at' => today()->subDays(5)->toDateString(),
    ]);

    $this->getJson(
        "/api/safety-personnel/{$personnel->personnel_id}/certifications/{$certification->certification_id}"
    )
        ->assertOk()
        ->assertJsonPath('data.certificate_status', 'EXPIRED');
});
