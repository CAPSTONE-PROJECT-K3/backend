
<?php

use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

it('can create an evaluation criterion', function () {
    $response = $this->postJson('/api/evaluation-criteria', [
        'name' => 'Kepatuhan APD',
        'evaluation_type' => 'HUMAN',
        'description' => 'Evaluasi penggunaan APD',
    ]);

    $response->assertStatus(201)
        ->assertJsonPath('data.name', 'Kepatuhan APD');

    $this->assertDatabaseHas('evaluation_criteria', [
        'name' => 'Kepatuhan APD',
    ]);
});

it('can retrieve evaluation criteria', function () {
    $this->postJson('/api/evaluation-criteria', [
        'name' => 'Kepatuhan APD',
        'evaluation_type' => 'HUMAN',
    ])->assertCreated();

    $this->getJson('/api/evaluation-criteria')
        ->assertOk()
        ->assertJsonPath('total', 1);
});

it('can deactivate an evaluation criterion', function () {
    $created = $this->postJson('/api/evaluation-criteria', [
        'name' => 'Kepatuhan APD',
        'evaluation_type' => 'HUMAN',
    ])->assertCreated();

    $id = $created->json('data.criterion_id');

    $this->patchJson("/api/evaluation-criteria/{$id}", [
        'is_active' => false,
    ])
        ->assertOk()
        ->assertJsonPath('data.is_active', false);

    $this->assertDatabaseHas('evaluation_criteria', [
        'criterion_id' => $id,
        'is_active' => false,
    ]);
});

it('rejects invalid evaluation criteria', function () {
    $this->postJson('/api/evaluation-criteria', [
        'name' => '',
        'evaluation_type' => '',
    ])
        ->assertStatus(422)
        ->assertJsonValidationErrors([
            'name',
            'evaluation_type',
        ]);
});
