
<?php

use App\Models\JobType;
use App\Models\EvaluationCriterion;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

it('can create a template with weighted criteria', function () {
    $jobType = JobType::create([
        'name' => 'Hot Work',
        'is_active' => true,
    ]);

    $criterion1 = EvaluationCriterion::create([
        'name' => 'Kepatuhan APD',
        'evaluation_type' => 'HUMAN',
        'is_active' => true,
    ]);

    $criterion2 = EvaluationCriterion::create([
        'name' => 'Identifikasi Bahaya',
        'evaluation_type' => 'AI',
        'is_active' => true,
    ]);

    $response = $this->postJson('/api/evaluation-templates', [
        'job_type_id' => $jobType->job_type_id,
        'name' => 'Rubrik Hot Work',
        'version' => 1,
        'criteria' => [
            [
                'criterion_id' => $criterion1->criterion_id,
                'weight' => 60,
            ],
            [
                'criterion_id' => $criterion2->criterion_id,
                'weight' => 40,
            ],
        ],
    ]);

    $response->assertCreated()
        ->assertJsonPath('data.name', 'Rubrik Hot Work')
        ->assertJsonPath('data.is_active', false);

    $templateId = $response->json('data.template_id');

    $this->assertDatabaseHas('evaluation_template_criteria', [
        'template_id' => $templateId,
        'criterion_id' => $criterion1->criterion_id,
        'weight' => 60,
        'sort_order' => 1,
    ]);

    $this->assertDatabaseHas('evaluation_template_criteria', [
        'template_id' => $templateId,
        'criterion_id' => $criterion2->criterion_id,
        'weight' => 40,
        'sort_order' => 2,
    ]);
});

it('rejects a template with an invalid job type', function () {
    $this->postJson('/api/evaluation-templates', [
        'job_type_id' => 999999,
        'name' => 'Invalid Template',
        'criteria' => [
            [
                'criterion_id' => 999999,
                'weight' => 100,
            ],
        ],
    ])
        ->assertStatus(422)
        ->assertJsonValidationErrors(['job_type_id']);
});

it('rejects duplicate criteria in one template', function () {
    $jobType = JobType::create([
        'name' => 'Hot Work',
    ]);

    $criterion = EvaluationCriterion::create([
        'name' => 'Kepatuhan APD',
        'evaluation_type' => 'HUMAN',
    ]);

    $this->postJson('/api/evaluation-templates', [
        'job_type_id' => $jobType->job_type_id,
        'name' => 'Rubrik Duplikat',
        'criteria' => [
            [
                'criterion_id' => $criterion->criterion_id,
                'weight' => 50,
            ],
            [
                'criterion_id' => $criterion->criterion_id,
                'weight' => 50,
            ],
        ],
    ])
        ->assertStatus(422)
        ->assertJsonValidationErrors([
            'criteria.0.criterion_id',
        ]);
});


it('can update a draft evaluation template', function () {
    $jobType = JobType::create([
        'name' => 'Hot Work',
    ]);

    $criterion = EvaluationCriterion::create([
        'name' => 'Kepatuhan APD',
        'evaluation_type' => 'HUMAN',
    ]);

    $created = $this->postJson('/api/evaluation-templates', [
        'job_type_id' => $jobType->job_type_id,
        'name' => 'Rubrik Awal',
        'criteria' => [
            [
                'criterion_id' => $criterion->criterion_id,
                'weight' => 100,
            ],
        ],
    ])->assertCreated();

    $id = $created->json('data.template_id');

    $this->patchJson("/api/evaluation-templates/{$id}", [
        'name' => 'Rubrik Hot Work Revisi',
    ])
        ->assertOk()
        ->assertJsonPath(
            'data.name',
            'Rubrik Hot Work Revisi'
        );
});

it('validates total weight before activation', function () {
    $jobType = JobType::create([
        'name' => 'Hot Work',
    ]);

    $criterion = EvaluationCriterion::create([
        'name' => 'Kepatuhan APD',
        'evaluation_type' => 'HUMAN',
    ]);

    $created = $this->postJson('/api/evaluation-templates', [
        'job_type_id' => $jobType->job_type_id,
        'name' => 'Rubrik Hot Work',
        'criteria' => [
            [
                'criterion_id' => $criterion->criterion_id,
                'weight' => 70,
            ],
        ],
    ])->assertCreated();

    $id = $created->json('data.template_id');

    // 70% should be rejected.
    $this->patchJson(
        "/api/evaluation-templates/{$id}/activate"
    )->assertStatus(422);

    // Correct the weight to 100%.
    $this->patchJson("/api/evaluation-templates/{$id}", [
        'criteria' => [
            [
                'criterion_id' => $criterion->criterion_id,
                'weight' => 100,
            ],
        ],
    ])->assertOk();

    // Activation should now succeed.
    $this->patchJson(
        "/api/evaluation-templates/{$id}/activate"
    )
        ->assertOk()
        ->assertJsonPath('data.is_active', true);

    // Active templates cannot be edited.
    $this->patchJson("/api/evaluation-templates/{$id}", [
        'name' => 'Edited Active Template',
    ])->assertStatus(409);

    // Deactivation should succeed.
    $this->patchJson(
        "/api/evaluation-templates/{$id}/deactivate"
    )
        ->assertOk()
        ->assertJsonPath('data.is_active', false);
});
