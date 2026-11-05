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
    $this->patchJson("/api/contractors/{$id}", ['address' => null])
        ->assertOk()->assertJsonPath('data.address', null)->assertJsonPath('data.company_name', 'PT Baru');
    $this->assertDatabaseHas('contractors', ['contractor_id' => $id, 'address' => null, 'npwp' => $payload['npwp']]);
    $this->deleteJson("/api/contractors/{$id}")->assertOk()->assertJsonPath('data', null);
    $this->assertDatabaseMissing('contractors', ['contractor_id' => $id]);
});

it('requires form fields on creation and rejects clearing them on update', function (string $field) {
    $this->actingAs(User::factory()->admin()->create());
    $category = DB::table('contractor_categories')->insertGetId(['name' => 'Konstruksi'], 'category_id');
    $payload = [
        'company_name' => 'PT A', 'category_id' => $category, 'npwp' => '00123',
        'pic_name' => 'Budi', 'email' => 'kontak@example.com', 'phone' => '08123',
    ];
    $missing = $payload;
    unset($missing[$field]);
    $this->postJson('/api/contractors', $missing)->assertUnprocessable()
        ->assertJsonPath('errors.0.field', $field);
    $this->assertDatabaseCount('contractors', 0);

    $id = $this->postJson('/api/contractors', $payload)->assertCreated()->json('data.contractor_id');
    foreach ([null, '', '   '] as $empty) {
        $this->postJson('/api/contractors', [...$payload, 'npwp' => '00999', $field => $empty])->assertUnprocessable()
            ->assertJsonPath('errors.0.field', $field);
        foreach (['PUT', 'PATCH'] as $method) {
            $this->json($method, "/api/contractors/{$id}", [$field => $empty])->assertUnprocessable()
                ->assertJsonPath('errors.0.field', $field);
        }
    }
    $this->patchJson("/api/contractors/{$id}", ['region' => 'Makassar'])->assertOk()
        ->assertJsonPath('data.pic_name', 'Budi')->assertJsonPath('data.email', 'kontak@example.com');
    $this->patchJson("/api/contractors/{$id}", ['pic_name' => 'Siti', 'email' => 'siti@example.com'])->assertOk()
        ->assertJsonPath('data.pic_name', 'Siti')->assertJsonPath('data.email', 'siti@example.com');
    $this->assertDatabaseHas('contractors', ['contractor_id' => $id, 'pic_name' => 'Siti', 'email' => 'siti@example.com']);
})->with(['company_name', 'category_id', 'npwp', 'pic_name', 'email', 'phone']);

it('keeps npwp immutable while accepting the unchanged value and partial updates', function () {
    $this->actingAs(User::factory()->admin()->create());
    $category = DB::table('contractor_categories')->insertGetId(['name' => 'Konstruksi'], 'category_id');
    $payload = [
        'company_name' => 'PT A', 'pic_name' => 'Budi', 'email' => 'kontak@example.com',
        'category_id' => $category, 'npwp' => '00123', 'phone' => '08123',
    ];
    $id = $this->postJson('/api/contractors', $payload)->assertCreated()
        ->assertJsonPath('data.npwp', '00123')->json('data.contractor_id');
    foreach (['PUT', 'PATCH'] as $method) {
        $this->json($method, "/api/contractors/{$id}", [...$payload, 'company_name' => 'PT Baru'])
            ->assertOk()->assertJsonPath('data.npwp', '00123')->assertJsonPath('data.company_name', 'PT Baru');
        $this->json($method, "/api/contractors/{$id}", ['npwp' => '00456', 'company_name' => 'Rejected'])
            ->assertUnprocessable()->assertJsonPath('errors.0.field', 'npwp');
        $this->json($method, "/api/contractors/{$id}", ['phone' => '08999', 'address' => null, 'region' => null])
            ->assertOk()->assertJsonPath('data.phone', '08999')->assertJsonPath('data.npwp', '00123');
    }
    $this->assertDatabaseHas('contractors', [
        'contractor_id' => $id, 'company_name' => 'PT Baru', 'category_id' => $category,
        'npwp' => '00123', 'phone' => '08999', 'address' => null, 'region' => null,
    ]);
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
    $this->postJson('/api/contractors', [
        'company_name' => 'PT C', 'pic_name' => 'Budi', 'email' => 'kontak@example.com', 'npwp' => '123',
        'category_id' => DB::table('contractor_categories')->insertGetId(['name' => 'Konstruksi'], 'category_id'),
        'phone' => '08123',
    ])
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
    ['PUT', '/api/contractors/999/status'],
]);

it('lets only the status field change through the status endpoint', function () {
    $this->actingAs(User::factory()->admin()->create());
    $category = DB::table('contractor_categories')->insertGetId(['name' => 'Konstruksi'], 'category_id');
    $id = $this->postJson('/api/contractors', [
        'company_name' => 'PT A', 'pic_name' => 'Budi', 'email' => 'kontak@example.com',
        'category_id' => $category, 'npwp' => '00123', 'phone' => '08123',
    ])
        ->assertCreated()->assertJsonPath('data.is_active', true)->json('data.contractor_id');

    foreach ([false, true] as $active) {
        $this->putJson("/api/contractors/{$id}/status", ['is_active' => $active, 'company_name' => 'Changed'])
            ->assertOk()->assertJsonPath('data.is_active', $active)->assertJsonPath('data.company_name', 'PT A');
        $this->assertDatabaseHas('contractors', ['contractor_id' => $id, 'is_active' => $active]);
    }
    foreach ([[], ['is_active' => null], ['is_active' => 'invalid']] as $payload) {
        $this->putJson("/api/contractors/{$id}/status", $payload)->assertUnprocessable();
    }
    $this->putJson('/api/contractors/999/status', ['is_active' => false])->assertNotFound();
    $this->assertDatabaseHas('contractors', ['contractor_id' => $id, 'is_active' => true]);
});

it('returns category names and the current qualification from the latest decision', function () {
    $admin = User::factory()->admin()->create();
    $this->actingAs($admin);
    $category = DB::table('contractor_categories')->insertGetId(['name' => 'Konstruksi'], 'category_id');
    $contractor = Contractor::create(['company_name' => 'PT A', 'category_id' => $category]);
    $other = Contractor::create(['company_name' => 'PT B']);
    $job = JobType::create(['name' => 'Konstruksi']);
    $decisions = [];
    foreach (['old', 'latest'] as $index => $label) {
        $submission = DB::table('submissions')->insertGetId([
            'submission_no' => $label, 'contractor_id' => $contractor->contractor_id,
            'job_type_id' => $job->job_type_id,
        ], 'submission_id');
        $decisions[] = $decision = DB::table('decisions')->insertGetId([
            'submission_id' => $submission, 'decided_by' => $admin->user_id,
            'decision' => 'QUALIFIED', 'decided_at' => now()->subDays(2 - $index),
        ], 'decision_id');
        DB::table('contractor_qualifications')->insert([
            'decision_id' => $decision, 'level' => $index === 0 ? 'B' : 'A', 'score' => 90,
            'valid_from' => now()->subDay(), 'valid_until' => now()->addYear(),
        ]);
    }

    $this->getJson('/api/contractors')->assertOk()
        ->assertJsonPath('data.0.category_name', 'Konstruksi')
        ->assertJsonPath('data.0.current_qualification.level', 'A')
        ->assertJsonPath('data.1.category_name', null)
        ->assertJsonPath('data.1.current_qualification', null);
    $uri = "/api/contractors/{$contractor->contractor_id}";
    $this->getJson($uri)->assertOk()->assertJsonPath('data.current_qualification.level', 'A');
    $this->patchJson($uri, ['phone' => '08123'])->assertOk()
        ->assertJsonPath('data.category_name', 'Konstruksi')->assertJsonPath('data.current_qualification.level', 'A');
    $this->putJson("{$uri}/status", ['is_active' => false])->assertOk()
        ->assertJsonPath('data.current_qualification.level', 'A');

    foreach ([['valid_until' => now()->subHour()], ['valid_until' => now()->addYear(), 'valid_from' => now()->addDay()]] as $dates) {
        DB::table('contractor_qualifications')->where('decision_id', $decisions[1])->update($dates);
        $this->getJson($uri)->assertOk()->assertJsonPath('data.current_qualification', null);
    }
    DB::table('contractor_qualifications')->where('decision_id', $decisions[1])->update(['valid_from' => null, 'valid_until' => null]);
    $this->getJson($uri)->assertOk()->assertJsonPath('data.current_qualification.level', 'A');
    DB::table('decisions')->where('decision_id', $decisions[1])->update(['decision' => 'REJECTED']);
    $this->getJson($uri)->assertOk()->assertJsonPath('data.current_qualification', null);
    DB::table('contractor_qualifications')->where('decision_id', $decisions[1])->delete();
    $this->getJson($uri)->assertOk()->assertJsonPath('data.current_qualification', null);
    $this->getJson("/api/contractors/{$other->contractor_id}")->assertOk()->assertJsonPath('data.current_qualification', null);
});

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
