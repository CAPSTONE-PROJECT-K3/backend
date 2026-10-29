
<?php

use App\Models\JobType;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->actingAs(User::factory()->admin()->create());
});

it('can create a job type', function () {
    $this->postJson('/api/job-types', [
        'name' => 'Hot Work',
        'description' => 'Pekerjaan panas',
    ])
        ->assertCreated()
        ->assertJsonPath('success', true)
        ->assertJsonPath('message', 'Jenis pekerjaan berhasil dibuat')
        ->assertJsonPath('data.name', 'Hot Work')
        ->assertJsonPath('data.is_active', true)
        ->assertJsonMissingPath('data.description');

    $this->assertDatabaseHas('job_types', [
        'name' => 'Hot Work',
    ]);
});

it('can retrieve and filter job types with the contract shape', function () {
    $this->postJson('/api/job-types', [
        'name' => 'Hot Work',
    ])->assertCreated();

    $this->postJson('/api/job-types', [
        'name' => 'Cold Work',
    ])->assertCreated();

    $coldWork = JobType::where('name', 'Cold Work')->firstOrFail();
    $coldWork->update(['is_active' => false]);

    $this->getJson('/api/job-types?is_active=true')
        ->assertOk()
        ->assertJsonPath('success', true)
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.name', 'Hot Work')
        ->assertJsonPath('data.0.description', null)
        ->assertJsonPath('data.0.is_active', true)
        ->assertJsonMissingPath('meta');
});

it('can deactivate a job type', function () {
    $created = $this->postJson('/api/job-types', [
        'name' => 'Hot Work',
    ])->assertCreated();

    $id = $created->json('data.job_type_id');

    $this->putJson("/api/job-types/{$id}", [
        'name' => 'Hot Work',
        'description' => 'Pekerjaan panas',
        'is_active' => false,
    ])
        ->assertOk()
        ->assertJsonPath('success', true)
        ->assertJsonPath('message', 'Jenis pekerjaan berhasil diperbarui')
        ->assertJsonPath('data.is_active', false);

    $this->assertDatabaseHas('job_types', [
        'job_type_id' => $id,
        'is_active' => false,
    ]);
});

it('rejects duplicate job type names with conflict', function () {
    $this->postJson('/api/job-types', [
        'name' => 'Hot Work',
    ])->assertCreated();

    $this->postJson('/api/job-types', [
        'name' => 'Hot Work',
    ])
        ->assertStatus(409)
        ->assertJsonPath('success', false)
        ->assertJsonPath('errors.0.field', 'name');
});

it('rejects an empty job type name', function () {
    $this->postJson('/api/job-types', [
        'name' => '',
    ])
        ->assertStatus(422)
        ->assertJsonPath('success', false)
        ->assertJsonPath('errors.0.field', 'name');
});
