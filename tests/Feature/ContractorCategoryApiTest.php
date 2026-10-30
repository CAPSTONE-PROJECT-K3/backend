<?php

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

it('returns all contractor categories ordered by name for an admin', function () {
    $this->actingAs(User::factory()->admin()->create());
    DB::table('contractor_categories')->insert([
        ['category_id' => 1, 'name' => 'Pemeliharaan'],
        ['category_id' => 2, 'name' => 'Konstruksi'],
    ]);

    $this->getJson('/api/contractor-categories')->assertOk()->assertExactJson([
        'success' => true,
        'data' => [
            ['category_id' => 2, 'name' => 'Konstruksi'],
            ['category_id' => 1, 'name' => 'Pemeliharaan'],
        ],
    ]);
});

it('returns an empty list when no contractor categories exist', function () {
    $this->actingAs(User::factory()->admin()->create());

    $this->getJson('/api/contractor-categories')->assertOk()
        ->assertExactJson(['success' => true, 'data' => []]);
});

it('requires authentication to list contractor categories', function () {
    $this->getJson('/api/contractor-categories')->assertUnauthorized()
        ->assertJsonPath('success', false);
});

it('rejects non-admin access to contractor categories', function (string $role) {
    $user = $role === 'auditor'
        ? User::factory()->auditor()->create()
        : User::factory()->create();
    $this->actingAs($user)->getJson('/api/contractor-categories')->assertForbidden()
        ->assertJsonPath('success', false);
})->with(['auditor', 'contractor']);
