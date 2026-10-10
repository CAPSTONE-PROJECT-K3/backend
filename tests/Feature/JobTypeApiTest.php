
<?php

use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

it('can create a job type', function () {
    $this->postJson('/api/job-types', [
        'name' => 'Hot Work',
        'description' => 'Pekerjaan panas',
    ])
        ->assertCreated()
        ->assertJsonPath('data.name', 'Hot Work');

    $this->assertDatabaseHas('job_types', [
        'name' => 'Hot Work',
    ]);
});

it('can retrieve job types', function () {
    $this->postJson('/api/job-types', [
        'name' => 'Hot Work',
    ])->assertCreated();

    $this->getJson('/api/job-types')
        ->assertOk()
        ->assertJsonPath('total', 1);
});

it('can retrieve a job type detail', function () {
    $created = $this->postJson('/api/job-types', [
        'name' => 'Hot Work',
    ])->assertCreated();

    $id = $created->json('data.job_type_id');

    $this->getJson("/api/job-types/{$id}")
        ->assertOk()
        ->assertJsonPath('data.name', 'Hot Work');
});

it('can deactivate a job type', function () {
    $created = $this->postJson('/api/job-types', [
        'name' => 'Hot Work',
    ])->assertCreated();

    $id = $created->json('data.job_type_id');

    $this->patchJson("/api/job-types/{$id}", [
        'is_active' => false,
    ])
        ->assertOk()
        ->assertJsonPath('data.is_active', false);

    $this->assertDatabaseHas('job_types', [
        'job_type_id' => $id,
        'is_active' => false,
    ]);
});

it('rejects an empty job type name', function () {
    $this->postJson('/api/job-types', [
        'name' => '',
    ])
        ->assertStatus(422)
        ->assertJsonValidationErrors(['name']);
});
