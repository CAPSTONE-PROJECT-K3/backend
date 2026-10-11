
<?php

use App\Models\SafetyPersonnel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use App\Models\PersonnelCertification;

uses(RefreshDatabase::class);

it('can create safety personnel', function () {
    $this->postJson('/api/safety-personnel', [
        'full_name' => 'Budi Santoso',
        'company_name' => 'PT Elnusa Tbk',
        'phone' => '081234567890',
    ])
        ->assertCreated()
        ->assertJsonPath('data.full_name', 'Budi Santoso');

    $this->assertDatabaseHas('safety_personnel', [
        'full_name' => 'Budi Santoso',
    ]);
});

it('can retrieve safety personnel', function () {
    SafetyPersonnel::create([
        'full_name' => 'Budi Santoso',
    ]);

    $this->getJson('/api/safety-personnel')
        ->assertOk()
        ->assertJsonPath('total', 1);
});

it('can search safety personnel by name', function () {
    SafetyPersonnel::create([
        'full_name' => 'Budi Santoso',
    ]);

    SafetyPersonnel::create([
        'full_name' => 'Siti Nurhaliza',
    ]);

    $this->getJson('/api/safety-personnel?search=Budi')
        ->assertOk()
        ->assertJsonPath('total', 1)
        ->assertJsonPath('data.0.full_name', 'Budi Santoso');
});

it('can update safety personnel', function () {
    $personnel = SafetyPersonnel::create([
        'full_name' => 'Budi Santoso',
    ]);

    $this->patchJson(
        "/api/safety-personnel/{$personnel->personnel_id}",
        ['full_name' => 'Budi Wijaya']
    )
        ->assertOk()
        ->assertJsonPath('data.full_name', 'Budi Wijaya');
});

it('can deactivate safety personnel', function () {
    $personnel = SafetyPersonnel::create([
        'full_name' => 'Budi Santoso',
    ]);

    $this->patchJson(
        "/api/safety-personnel/{$personnel->personnel_id}/status",
        ['is_active' => false]
    )
        ->assertOk()
        ->assertJsonPath('data.is_active', false);

    $this->assertDatabaseHas('safety_personnel', [
        'personnel_id' => $personnel->personnel_id,
        'is_active' => false,
    ]);
});

it('rejects invalid safety personnel data', function () {
    $this->postJson('/api/safety-personnel', [
        'full_name' => '',
    ])
        ->assertStatus(422)
        ->assertJsonValidationErrors(['full_name']);
});

it('returns 404 for unknown safety personnel', function () {
    $this->getJson('/api/safety-personnel/999999')
        ->assertNotFound();
});


it('can filter personnel by certification name', function () {
    $budi = SafetyPersonnel::create([
        'full_name' => 'Budi Santoso',
    ]);

    $siti = SafetyPersonnel::create([
        'full_name' => 'Siti Nurhaliza',
    ]);

    PersonnelCertification::create([
        'personnel_id' => $budi->personnel_id,
        'certificate_name' => 'Ahli K3 Migas',
        'certificate_number' => 'K3M-001',
        'expires_at' => today()->addYear()->toDateString(),
    ]);

    PersonnelCertification::create([
        'personnel_id' => $siti->personnel_id,
        'certificate_name' => 'Auditor SMK3',
        'certificate_number' => 'AUD-001',
        'expires_at' => today()->addYear()->toDateString(),
    ]);

    $this->getJson(
        '/api/safety-personnel?certification=Ahli%20K3%20Migas'
    )
        ->assertOk()
        ->assertJsonPath('total', 1)
        ->assertJsonPath('data.0.full_name', 'Budi Santoso');
});

it('can filter personnel by expired certificates', function () {
    $budi = SafetyPersonnel::create([
        'full_name' => 'Budi Santoso',
    ]);

    $siti = SafetyPersonnel::create([
        'full_name' => 'Siti Nurhaliza',
    ]);

    PersonnelCertification::create([
        'personnel_id' => $budi->personnel_id,
        'certificate_name' => 'Ahli K3 Migas',
        'certificate_number' => 'K3M-001',
        'expires_at' => today()->subDay()->toDateString(),
    ]);

    PersonnelCertification::create([
        'personnel_id' => $siti->personnel_id,
        'certificate_name' => 'Auditor SMK3',
        'certificate_number' => 'AUD-001',
        'expires_at' => today()->addYear()->toDateString(),
    ]);

    $this->getJson(
        '/api/safety-personnel?certificate_status=EXPIRED'
    )
        ->assertOk()
        ->assertJsonPath('total', 1)
        ->assertJsonPath('data.0.full_name', 'Budi Santoso');
});

it('matches certification name and status on the same certificate', function () {
    $personnel = SafetyPersonnel::create([
        'full_name' => 'Budi Santoso',
    ]);

    PersonnelCertification::create([
        'personnel_id' => $personnel->personnel_id,
        'certificate_name' => 'Ahli K3 Migas',
        'certificate_number' => 'K3M-001',
        'expires_at' => today()->addYear()->toDateString(),
    ]);

    PersonnelCertification::create([
        'personnel_id' => $personnel->personnel_id,
        'certificate_name' => 'Auditor SMK3',
        'certificate_number' => 'AUD-001',
        'expires_at' => today()->subDay()->toDateString(),
    ]);

    $this->getJson(
        '/api/safety-personnel?certification=Ahli%20K3%20Migas&certificate_status=EXPIRED'
    )
        ->assertOk()
        ->assertJsonPath('total', 0);
});
