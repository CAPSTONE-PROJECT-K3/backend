
<?php

use App\Models\EvaluationCriterion;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->actingAs(User::factory()->admin()->create());
});

it('can create a criterion with a nullable evaluation type', function () {
    $response = $this->postJson('/api/evaluation-criteria', [
        'name' => 'Kelengkapan HSE Plan',
        'evaluation_type' => null,
        'description' => 'Kelengkapan bagian wajib HSE Plan',
    ]);

    $response->assertCreated()
        ->assertJsonPath('success', true)
        ->assertJsonPath('data.name', 'Kelengkapan HSE Plan')
        ->assertJsonPath('data.evaluation_type', null)
        ->assertJsonPath('data.is_active', true);
});

it('lists criteria with filters and the contract shape', function () {
    EvaluationCriterion::create([
        'name' => 'Human Criterion',
        'evaluation_type' => 'HUMAN',
        'is_active' => true,
    ]);

    EvaluationCriterion::create([
        'name' => 'AI Criterion',
        'evaluation_type' => 'AI',
        'is_active' => true,
    ]);

    $this->getJson('/api/evaluation-criteria?evaluation_type=AI')
        ->assertOk()
        ->assertJsonPath('success', true)
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.evaluation_type', 'AI')
        ->assertJsonMissingPath('meta');
});

it('updates a criterion through the contract PUT endpoint', function () {
    $criterion = EvaluationCriterion::create([
        'name' => 'Initial Criterion',
        'evaluation_type' => 'AI',
    ]);

    $this->putJson("/api/evaluation-criteria/{$criterion->criterion_id}", [
        'name' => 'Updated Criterion',
        'evaluation_type' => 'HUMAN',
        'is_active' => false,
    ])
        ->assertOk()
        ->assertJsonPath('success', true)
        ->assertJsonPath('data.name', 'Updated Criterion')
        ->assertJsonPath('data.evaluation_type', 'HUMAN')
        ->assertJsonPath('data.is_active', false);
});

it('rejects an invalid evaluation type', function () {
    $this->postJson('/api/evaluation-criteria', [
        'name' => 'Invalid Criterion',
        'evaluation_type' => 'MANUAL',
    ])
        ->assertStatus(422)
        ->assertJsonPath('success', false)
        ->assertJsonPath('errors.0.field', 'evaluation_type');
});
