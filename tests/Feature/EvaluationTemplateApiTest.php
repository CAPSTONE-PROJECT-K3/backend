
<?php

use App\Models\EvaluationCriterion;
use App\Models\JobType;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->actingAs(User::factory()->admin()->create());
});

it('creates an active template with automatic version and sort order', function () {
    $jobType = JobType::create(['name' => 'Hot Work', 'is_active' => true]);
    $criterion1 = EvaluationCriterion::create(['name' => 'HSE Plan', 'evaluation_type' => 'AI']);
    $criterion2 = EvaluationCriterion::create(['name' => 'JSA', 'evaluation_type' => 'HUMAN']);

    $response = $this->postJson('/api/evaluation-templates', [
        'job_type_id' => $jobType->job_type_id,
        'name' => 'Rubrik Hot Work',
        'criteria' => [
            ['criterion_id' => $criterion1->criterion_id, 'weight' => 60, 'sort_order' => 2],
            ['criterion_id' => $criterion2->criterion_id, 'weight' => 40, 'sort_order' => 1],
        ],
    ]);

    $response->assertCreated()
        ->assertJsonPath('success', true)
        ->assertJsonPath('data.name', 'Rubrik Hot Work')
        ->assertJsonPath('data.version', 1)
        ->assertJsonPath('data.is_active', true)
        ->assertJsonPath('data.criteria.0.sort_order', 1)
        ->assertJsonPath('data.criteria.1.sort_order', 2);
});

it('deactivates the previous active template and increments version', function () {
    $jobType = JobType::create(['name' => 'Hot Work', 'is_active' => true]);
    $criterion = EvaluationCriterion::create(['name' => 'HSE Plan', 'evaluation_type' => null]);

    $first = $this->postJson('/api/evaluation-templates', [
        'job_type_id' => $jobType->job_type_id,
        'name' => 'Rubrik v1',
        'criteria' => [['criterion_id' => $criterion->criterion_id, 'weight' => 100, 'sort_order' => 1]],
    ])->assertCreated();

    $second = $this->postJson('/api/evaluation-templates', [
        'job_type_id' => $jobType->job_type_id,
        'name' => 'Rubrik v2',
        'criteria' => [['criterion_id' => $criterion->criterion_id, 'weight' => 100, 'sort_order' => 1]],
    ])->assertCreated();

    $this->assertDatabaseHas('evaluation_templates', [
        'template_id' => $first->json('data.template_id'),
        'version' => 1,
        'is_active' => false,
    ]);

    $second->assertJsonPath('data.version', 2)
        ->assertJsonPath('data.is_active', true);
});

it('supports the contract template status endpoint', function () {
    $jobType = JobType::create(['name' => 'Hot Work', 'is_active' => true]);
    $criterion = EvaluationCriterion::create(['name' => 'HSE Plan', 'evaluation_type' => null]);

    $created = $this->postJson('/api/evaluation-templates', [
        'job_type_id' => $jobType->job_type_id,
        'name' => 'Rubrik',
        'criteria' => [['criterion_id' => $criterion->criterion_id, 'weight' => 100, 'sort_order' => 1]],
    ])->assertCreated();

    $id = $created->json('data.template_id');

    $this->putJson("/api/evaluation-templates/{$id}/status", [
        'is_active' => false,
    ])
        ->assertOk()
        ->assertJsonPath('data.template_id', $id)
        ->assertJsonPath('data.is_active', false);

    $this->assertDatabaseHas('evaluation_templates', [
        'template_id' => $id,
        'is_active' => false,
    ]);
});

it('rejects duplicate criteria and invalid total weight', function () {
    $jobType = JobType::create(['name' => 'Hot Work', 'is_active' => true]);
    $criterion = EvaluationCriterion::create(['name' => 'HSE Plan', 'evaluation_type' => null]);

    $this->postJson('/api/evaluation-templates', [
        'job_type_id' => $jobType->job_type_id,
        'name' => 'Invalid Rubrik',
        'criteria' => [
            ['criterion_id' => $criterion->criterion_id, 'weight' => 50, 'sort_order' => 1],
            ['criterion_id' => $criterion->criterion_id, 'weight' => 40, 'sort_order' => 2],
        ],
    ])
        ->assertStatus(422)
        ->assertJsonPath('success', false);

    $this->postJson('/api/evaluation-templates', [
        'job_type_id' => $jobType->job_type_id,
        'name' => 'Invalid Weight',
        'criteria' => [['criterion_id' => $criterion->criterion_id, 'weight' => 90, 'sort_order' => 1]],
    ])
        ->assertStatus(422)
        ->assertJsonPath('errors.0.field', 'criteria');
});

it('lists templates using contract fields and filters', function () {
    $jobType = JobType::create(['name' => 'Hot Work', 'is_active' => true]);
    $criterion = EvaluationCriterion::create(['name' => 'HSE Plan', 'evaluation_type' => null]);

    $this->postJson('/api/evaluation-templates', [
        'job_type_id' => $jobType->job_type_id,
        'name' => 'Rubrik',
        'criteria' => [['criterion_id' => $criterion->criterion_id, 'weight' => 100, 'sort_order' => 1]],
    ])->assertCreated();

    $this->getJson("/api/evaluation-templates?job_type_id={$jobType->job_type_id}&is_active=1")
        ->assertOk()
        ->assertJsonPath('success', true)
        ->assertJsonPath('data.0.job_type_id', $jobType->job_type_id)
        ->assertJsonPath('data.0.total_criteria', 1)
        ->assertJsonMissingPath('meta');
});
