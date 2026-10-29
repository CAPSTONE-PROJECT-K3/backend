<?php

use App\Models\Contractor;
use App\Models\JobType;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

it('lets an admin create read update and delete a contractor', function () {
    $this->actingAs(User::factory()->admin()->create());
    $categoryId = DB::table('contractor_categories')->insertGetId(['name' => 'Konstruksi'], 'category_id');
    $payload = [
        'company_name' => 'PT Sejahtera', 'category_id' => $categoryId,
        'npwp' => '1234567890123456', 'pic_name' => 'Budi',
        'email' => 'kontak@example.com', 'phone' => '081234567890',
        'address' => 'Jl. Merdeka', 'region' => 'Makassar',
    ];
    $id = $this->postJson('/api/contractors', $payload)->assertCreated()
        ->assertJsonPath('success', true)->assertJsonPath('data.company_name', 'PT Sejahtera')
        ->json('data.contractor_id');
    $this->assertDatabaseHas('contractors', $payload);
    $this->getJson("/api/contractors/{$id}")->assertOk()->assertJsonPath('data.npwp', $payload['npwp']);
    $this->putJson("/api/contractors/{$id}", [...$payload, 'company_name' => 'PT Baru'])
        ->assertOk()->assertJsonPath('data.company_name', 'PT Baru');
    $this->patchJson("/api/contractors/{$id}", ['phone' => null])
        ->assertOk()->assertJsonPath('data.phone', null)->assertJsonPath('data.company_name', 'PT Baru');
    $this->assertDatabaseHas('contractors', ['contractor_id' => $id, 'phone' => null, 'npwp' => $payload['npwp']]);
    $this->deleteJson("/api/contractors/{$id}")->assertOk()->assertJsonPath('data', null);
    $this->assertDatabaseMissing('contractors', ['contractor_id' => $id]);
});

it('supports minimal creation and nullable optional fields', function () {
    $this->actingAs(User::factory()->admin()->create());
    foreach (['PT A', 'PT B'] as $name) {
        $this->postJson('/api/contractors', ['company_name' => $name, 'npwp' => null])->assertCreated();
    }
});

it('filters and paginates contractors', function () {
    $this->actingAs(User::factory()->admin()->create());
    $categoryId = DB::table('contractor_categories')->insertGetId(['name' => 'Konstruksi'], 'category_id');
    Contractor::create(['company_name' => 'PT A', 'npwp' => '123', 'pic_name' => 'Budi', 'category_id' => $categoryId]);
    Contractor::create(['company_name' => 'PT B', 'npwp' => '456', 'pic_name' => 'Budi']);
    foreach (['PT A', '123', 'Budi'] as $search) {
        $this->getJson('/api/contractors?'.http_build_query(['search' => $search, 'category_id' => $categoryId]))
            ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.company_name', 'PT A');
    }
    $this->getJson('/api/contractors?limit=1&page=2')->assertOk()
        ->assertJsonCount(1, 'data')->assertJsonPath('data.0.company_name', 'PT B')
        ->assertJsonPath('meta.page', 2)->assertJsonPath('meta.total', 2)->assertJsonPath('meta.total_pages', 2);
    $this->getJson('/api/contractors?search=missing')->assertOk()->assertJsonCount(0, 'data');
    $this->getJson('/api/contractors?limit=51&page=0')->assertUnprocessable();
});

it('validates contractor input and rejects duplicate npwp', function () {
    $this->actingAs(User::factory()->admin()->create());
    $response = $this->postJson('/api/contractors', [
        'company_name' => '', 'email' => 'invalid', 'category_id' => 999,
    ])->assertUnprocessable();
    expect(collect($response->json('errors'))->pluck('field')->all())
        ->toContain('company_name', 'email', 'category_id');
    $first = Contractor::create(['company_name' => 'PT A', 'npwp' => '123']);
    $second = Contractor::create(['company_name' => 'PT B', 'npwp' => '456']);
    $this->postJson('/api/contractors', ['company_name' => 'PT C', 'npwp' => '123'])
        ->assertUnprocessable()->assertJsonPath('errors.0.field', 'npwp');
    $this->patchJson("/api/contractors/{$second->contractor_id}", ['npwp' => '123'])
        ->assertUnprocessable()->assertJsonPath('errors.0.field', 'npwp');
    $this->patchJson("/api/contractors/{$first->contractor_id}", ['company_name' => null])->assertUnprocessable();
    $this->assertDatabaseHas('contractors', ['contractor_id' => $second->contractor_id, 'npwp' => '456']);
});

it('requires admin access for every contractor operation', function (string $method, string $uri) {
    $this->json($method, $uri)->assertUnauthorized()->assertJsonPath('success', false);
    foreach ([User::factory()->auditor()->create(), User::factory()->create()] as $user) {
        $this->actingAs($user)->json($method, $uri)->assertForbidden()->assertJsonPath('success', false);
    }
})->with([
    ['GET', '/api/contractors'], ['POST', '/api/contractors'],
    ['GET', '/api/contractors/999'], ['PUT', '/api/contractors/999'],
    ['PATCH', '/api/contractors/999'], ['DELETE', '/api/contractors/999'],
]);

it('returns not found for missing contractors', function (string $method) {
    $this->actingAs(User::factory()->admin()->create())
        ->json($method, '/api/contractors/999')->assertNotFound()->assertJsonPath('success', false);
})->with(['GET', 'PUT', 'PATCH', 'DELETE']);

it('preserves contractors referenced by users or submissions', function (string $relation) {
    $this->actingAs(User::factory()->admin()->create());
    $contractor = Contractor::create(['company_name' => 'PT A']);
    if ($relation === 'users') {
        User::factory()->create(['contractor_id' => $contractor->contractor_id]);
    } else {
        $jobType = JobType::create(['name' => 'Konstruksi', 'is_active' => true]);
        DB::table('submissions')->insert([
            'submission_no' => 'SUB-001', 'contractor_id' => $contractor->contractor_id,
            'job_type_id' => $jobType->job_type_id,
        ]);
    }
    $this->deleteJson("/api/contractors/{$contractor->contractor_id}")
        ->assertConflict()->assertJsonPath('success', false);
    $this->assertDatabaseHas('contractors', ['contractor_id' => $contractor->contractor_id]);
    $this->assertDatabaseHas($relation, ['contractor_id' => $contractor->contractor_id]);
})->with(['users', 'submissions']);
