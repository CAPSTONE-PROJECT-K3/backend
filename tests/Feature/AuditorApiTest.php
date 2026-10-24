<?php

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

it('can create an auditor using the contract shape', function () {
    $response = $this->postJson('/api/auditors', [
        'name' => 'Siti Rahma',
        'email' => 'siti.rahma@example.com',
        'phone' => '081355500111',
        'password' => 'Passw0rd!',
    ]);

    $response->assertCreated()
        ->assertJsonPath('success', true)
        ->assertJsonPath('message', 'Ahli Lapangan berhasil ditambahkan')
        ->assertJsonPath('data.name', 'Siti Rahma')
        ->assertJsonPath('data.email', 'siti.rahma@example.com')
        ->assertJsonPath('data.role', 'auditor')
        ->assertJsonPath('data.is_active', true)
        ->assertJsonMissingPath('data.active_assignments')
        ->assertJsonMissingPath('data.password');

    $this->assertDatabaseHas('users', [
        'email' => 'siti.rahma@example.com',
        'role' => 'auditor',
        'is_active' => true,
    ]);
});

it('lists only auditors with contract pagination metadata', function () {
    User::factory()->create([
        'name' => 'Siti Rahma',
        'email' => 'siti@example.com',
        'role' => 'auditor',
        'is_active' => true,
    ]);

    User::factory()->create([
        'name' => 'Budi Contractor',
        'email' => 'budi@example.com',
        'role' => 'contractor',
    ]);

    $this->getJson('/api/auditors?search=Siti&page=1&limit=10')
        ->assertOk()
        ->assertJsonPath('success', true)
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.name', 'Siti Rahma')
        ->assertJsonPath('data.0.active_assignments', 0)
        ->assertJsonMissingPath('data.0.completed_assignments')
        ->assertJsonMissingPath('data.0.created_at')
        ->assertJsonPath('meta.page', 1)
        ->assertJsonPath('meta.limit', 10)
        ->assertJsonPath('meta.total', 1)
        ->assertJsonPath('meta.total_pages', 1);
});

it('returns 404 when the requested user is not an auditor', function () {
    $user = User::factory()->create([
        'role' => 'contractor',
    ]);

    $this->getJson("/api/auditors/{$user->id}")
        ->assertNotFound()
        ->assertJsonPath('success', false);
});

it('updates auditor name and phone without allowing email changes', function () {
    $auditor = User::factory()->create([
        'role' => 'auditor',
        'phone' => '081000000000',
    ]);

    $this->putJson("/api/auditors/{$auditor->id}", [
        'name' => 'Siti Updated',
        'phone' => '081111111111',
    ])
        ->assertOk()
        ->assertJsonPath('data.name', 'Siti Updated')
        ->assertJsonPath('data.phone', '081111111111')
        ->assertJsonPath('data.email', $auditor->email);
});

it('rejects duplicate auditor email with conflict', function () {
    User::factory()->create([
        'email' => 'duplicate@example.com',
        'role' => 'auditor',
    ]);

    $this->postJson('/api/auditors', [
        'name' => 'Another Auditor',
        'email' => 'duplicate@example.com',
        'password' => 'Passw0rd!',
    ])
        ->assertStatus(409)
        ->assertJsonPath('success', false)
        ->assertJsonPath('errors.0.field', 'email');
});
