<?php

use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->actingAs(User::factory()->admin()->create());
});

it('can create an auditor using the contract shape', function () {
    $response = $this->postJson('/api/auditors', [
        'name' => 'Siti Rahma',
        'email' => 'siti.rahma@example.com',
        'phone' => '081355500111',
        'password' => 'Passw0rd!',
    ]);

    $response->assertCreated()
        ->assertJsonPath('success', true)
        ->assertJsonPath('message', 'Ahli Lapangan berhasil ditambahkan')
        ->assertJsonPath('data.name', 'Siti Rahma')
        ->assertJsonPath('data.email', 'siti.rahma@example.com')
        ->assertJsonPath('data.role', 'auditor')
        ->assertJsonPath('data.is_active', true)
        ->assertJsonMissingPath('data.active_assignments')
        ->assertJsonMissingPath('data.password')
        ->assertJsonMissingPath('data.password_hash');

    $this->assertDatabaseHas('users', [
        'email' => 'siti.rahma@example.com',
        'role_id' => Role::where('name', 'auditor')->value('id_role'),
        'is_active' => true,
    ]);
});

it('lists only auditors with contract pagination metadata', function () {
    User::factory()->auditor()->create([
        'name' => 'Siti Rahma',
        'email' => 'siti@example.com',
        'is_active' => true,
    ]);

    User::factory()->create([
        'name' => 'Budi Contractor',
        'email' => 'budi@example.com',
    ]);

    $this->getJson('/api/auditors?search=Siti&page=1&limit=10')
        ->assertOk()
        ->assertJsonPath('success', true)
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.name', 'Siti Rahma')
        ->assertJsonPath('data.0.active_assignments', 0)
        ->assertJsonMissingPath('data.0.completed_assignments')
        ->assertJsonMissingPath('data.0.created_at')
        ->assertJsonPath('meta.page', 1)
        ->assertJsonPath('meta.limit', 10)
        ->assertJsonPath('meta.total', 1)
        ->assertJsonPath('meta.total_pages', 1);
});

it('returns 404 when the requested user is not an auditor', function () {
    $user = User::factory()->create();

    $this->getJson("/api/auditors/{$user->user_id}")
        ->assertNotFound()
        ->assertJsonPath('success', false);
});

it('updates auditor name and phone without allowing email changes', function () {
    $auditor = User::factory()->auditor()->create([
        'phone' => '081000000000',
    ]);

    $this->putJson("/api/auditors/{$auditor->user_id}", [
        'name' => 'Siti Updated',
        'phone' => '081111111111',
    ])
        ->assertOk()
        ->assertJsonPath('data.name', 'Siti Updated')
        ->assertJsonPath('data.phone', '081111111111')
        ->assertJsonPath('data.email', $auditor->email);
});

it('rejects duplicate auditor email with conflict', function () {
    User::factory()->auditor()->create([
        'email' => 'duplicate@example.com',
    ]);

    $this->postJson('/api/auditors', [
        'name' => 'Another Auditor',
        'email' => 'duplicate@example.com',
        'password' => 'Passw0rd!',
    ])
        ->assertStatus(409)
        ->assertJsonPath('success', false)
        ->assertJsonPath('errors.0.field', 'email');
});

it('rejects passwords that bcrypt cannot safely store', function (mixed $password) {
    $this->postJson('/api/auditors', [
        'name' => 'Invalid Password',
        'email' => 'invalid-password@example.com',
        'password' => $password,
    ])->assertUnprocessable()->assertJsonFragment(['field' => 'password']);

    $this->assertDatabaseMissing('users', ['email' => 'invalid-password@example.com']);
})->with([
    [str_repeat('a', 73)],
    [str_repeat('é', 37)],
    ["password\0invalid"],
    [['invalid']],
]);

it('allows a password of exactly 72 bytes and logs in with that password', function (string $password) {
    config(['jwt.secret' => str_repeat('test-secret-', 4)]);
    $response = $this->postJson('/api/auditors', [
        'name' => 'Valid Password',
        'email' => 'valid-password@example.com',
        'password' => $password,
    ])->assertCreated();

    app('auth')->forgetGuards();
    $this->postJson('/api/login', [
        'email' => 'valid-password@example.com',
        'password' => $password,
    ])->assertOk()->assertJsonPath('data.user.id', $response->json('data.user_id'));
})->with([str_repeat('a', 72), str_repeat('é', 36)]);

it('rejects case variants of an existing email across all roles', function (string $existingEmail, string $newEmail) {
    User::factory()->create(['email' => $existingEmail]);

    $this->postJson('/api/auditors', [
        'name' => 'Duplicate Email',
        'email' => $newEmail,
        'password' => 'Passw0rd!',
    ])->assertStatus(409)->assertJsonPath('errors.0.field', 'email');

    $this->assertDatabaseCount('users', 2);
})->with([
    ['existing@example.com', 'EXISTING@example.com'],
    ['LEGACY@example.com', 'legacy@example.com'],
]);

it('normalizes new auditor emails and accepts mixed case at login', function () {
    config(['jwt.secret' => str_repeat('test-secret-', 4)]);
    $response = $this->postJson('/api/auditors', [
        'name' => 'Normalized Email',
        'email' => 'New.Auditor@EXAMPLE.COM',
        'password' => 'Passw0rd!',
    ])->assertCreated()->assertJsonPath('data.email', 'new.auditor@example.com');

    $this->assertDatabaseHas('users', ['email' => 'new.auditor@example.com']);
    app('auth')->forgetGuards();
    $this->postJson('/api/login', [
        'email' => 'NEW.AUDITOR@example.com',
        'password' => 'Passw0rd!',
    ])->assertOk()->assertJsonPath('data.user.id', $response->json('data.user_id'));
});

it('returns a conflict if an email is taken after the availability check', function () {
    Event::listen('eloquent.creating: '.User::class, function (User $user): void {
        if ($user->email === 'race@example.com') {
            DB::table('users')->insert([
                ...$user->getAttributes(),
                'email' => 'RACE@example.com',
            ]);
        }
    });

    $this->postJson('/api/auditors', [
        'name' => 'Concurrent Email',
        'email' => 'race@example.com',
        'password' => 'Passw0rd!',
    ])->assertStatus(409)->assertJsonPath('errors.0.field', 'email');

    $this->assertDatabaseCount('users', 1);
});
