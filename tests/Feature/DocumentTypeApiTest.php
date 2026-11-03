<?php

use App\Models\DocumentType;
use App\Models\JobType;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

it('requires authentication to list document types', function () {
    $this->getJson('/api/document-types')
        ->assertUnauthorized()
        ->assertJsonPath('success', false);
});

it('allows supported roles to list document types', function (
    string $role
) {
    $user = match ($role) {
        'admin' => User::factory()->admin()->create(),
        'auditor' => User::factory()->auditor()->create(),
        'contractor' => User::factory()->create(),
    };

    DocumentType::factory()->create();

    $this->actingAs($user)
        ->getJson('/api/document-types')
        ->assertOk()
        ->assertJsonPath('success', true)
        ->assertJsonCount(1, 'data');
})->with([
    'admin',
    'auditor',
    'contractor',
]);

it('filters document types by active status', function () {
    $this->actingAs(
        User::factory()->admin()->create()
    );

    DocumentType::factory()->create([
        'name' => 'Active Document',
    ]);

    DocumentType::factory()->inactive()->create([
        'name' => 'Inactive Document',
    ]);

    $this->getJson('/api/document-types?is_active=false')
        ->assertOk()
        ->assertJsonPath('success', true)
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.name', 'Inactive Document')
        ->assertJsonPath('data.0.is_active', false)
        ->assertJsonMissingPath('meta');
});

it('creates a document type with contract defaults and audit', function () {
    $admin = User::factory()->admin()->create();

    $response = $this->actingAs($admin)
        ->postJson('/api/document-types', [
            'name' => 'HSE Plan',
            'category' => 'Keselamatan',
            'description' => 'Rencana keselamatan kerja',
        ])
        ->assertCreated()
        ->assertJsonPath('success', true)
        ->assertJsonPath(
            'message',
            'Tipe dokumen berhasil dibuat'
        )
        ->assertJsonPath('data.name', 'HSE Plan')
        ->assertJsonPath('data.requires_expiry', false)
        ->assertJsonPath('data.is_active', true);

    $documentTypeId = $response->json(
        'data.document_type_id'
    );

    $this->assertDatabaseHas('document_types', [
        'document_type_id' => $documentTypeId,
        'name' => 'HSE Plan',
        'requires_expiry' => false,
        'is_active' => true,
    ]);

    $this->assertDatabaseHas('audit_logs', [
        'user_id' => $admin->user_id,
        'action' => 'DOCUMENT_TYPE_CREATED',
        'entity_type' => 'document_type',
        'entity_id' => $documentTypeId,
    ]);
});

it('updates a document type and records an audit', function () {
    $admin = User::factory()->admin()->create();

    $documentType = DocumentType::factory()->create([
        'name' => 'Old Certificate',
    ]);

    $this->actingAs($admin)
        ->putJson(
            "/api/document-types/{$documentType->document_type_id}",
            [
                'name' => 'Sertifikat Kompetensi K3',
                'category' => 'Sertifikasi',
                'description' => 'AK3U / sertifikat sejenis',
                'requires_expiry' => true,
                'is_active' => false,
            ]
        )
        ->assertOk()
        ->assertJsonPath('success', true)
        ->assertJsonPath(
            'message',
            'Tipe dokumen berhasil diperbarui'
        )
        ->assertJsonPath(
            'data.name',
            'Sertifikat Kompetensi K3'
        )
        ->assertJsonPath('data.requires_expiry', true)
        ->assertJsonPath('data.is_active', false);

    $this->assertDatabaseHas('document_types', [
        'document_type_id' => $documentType->document_type_id,
        'name' => 'Sertifikat Kompetensi K3',
        'requires_expiry' => true,
        'is_active' => false,
    ]);

    $this->assertDatabaseHas('audit_logs', [
        'user_id' => $admin->user_id,
        'action' => 'DOCUMENT_TYPE_UPDATED',
        'entity_type' => 'document_type',
        'entity_id' => $documentType->document_type_id,
    ]);
});

it('returns not found when updating an unknown document type', function () {
    $this->actingAs(
        User::factory()->admin()->create()
    );

    $this->putJson('/api/document-types/999999', [
        'name' => 'Unknown Document',
        'category' => null,
        'description' => null,
        'requires_expiry' => false,
        'is_active' => true,
    ])
        ->assertNotFound()
        ->assertJsonPath('success', false)
        ->assertJsonPath(
            'message',
            'Tipe dokumen tidak ditemukan'
        );
});

it('validates document type creation input', function () {
    $this->actingAs(
        User::factory()->admin()->create()
    );

    $this->postJson('/api/document-types', [
        'name' => '',
        'is_active' => false,
    ])
        ->assertUnprocessable()
        ->assertJsonPath('success', false)
        ->assertJsonFragment([
            'field' => 'name',
        ])
        ->assertJsonFragment([
            'field' => 'is_active',
        ]);
});

it('forbids an auditor from mutating document types', function () {
    $auditor = User::factory()->auditor()->create();

    $this->actingAs($auditor)
        ->postJson('/api/document-types', [
            'name' => 'Forbidden Document',
        ])
        ->assertForbidden()
        ->assertJsonPath('success', false);

    $this->assertDatabaseMissing('document_types', [
        'name' => 'Forbidden Document',
    ]);
});

it('prevents deactivation while required and allows it after removing the requirement', function () {
    $jobType = JobType::create(['name' => 'Configured', 'is_active' => true]);
    $document = DocumentType::factory()->create();
    $jobType->documentTypes()->attach($document->document_type_id, ['is_required' => true]);
    $payload = ['name' => 'Updated', 'requires_expiry' => false, 'is_active' => false];
    $this->actingAs(User::factory()->admin()->create())
        ->putJson("/api/document-types/{$document->document_type_id}", $payload)
        ->assertUnprocessable()->assertJsonFragment(['field' => 'is_active']);
    $this->assertDatabaseHas('document_types', ['document_type_id' => $document->document_type_id, 'name' => $document->name, 'is_active' => true]);
    $this->assertDatabaseCount('audit_logs', 0);
    $this->putJson("/api/document-types/{$document->document_type_id}", [...$payload, 'is_active' => true])->assertOk();
    $this->putJson("/api/job-types/{$jobType->job_type_id}/document-requirements", ['requirements' => []])->assertOk();
    $this->putJson("/api/document-types/{$document->document_type_id}", $payload)->assertOk()->assertJsonPath('data.is_active', false);
});
