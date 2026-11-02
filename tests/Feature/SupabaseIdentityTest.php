<?php

use App\Models\Role;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;

uses(RefreshDatabase::class);

it('reads roles from the roles table and authenticates against the hidden password hash', function () {
    $role = Role::create(['name' => 'custom-role']);
    $user = User::factory()->create(['role_id' => $role->id_role, 'password_hash' => 'Passw0rd!']);

    expect($user->getKeyName())->toBe('user_id')
        ->and($user->getAuthIdentifier())->toBe($user->user_id)
        ->and($user->role->name)->toBe('custom-role')
        ->and($user->getAuthPasswordName())->toBe('password_hash')
        ->and(Hash::check('Passw0rd!', $user->getAuthPassword()))->toBeTrue()
        ->and($user->toArray())->not->toHaveKey('password_hash')
        ->and(Schema::hasColumn('users', 'role'))->toBeFalse()
        ->and(Schema::hasColumn('users', 'password'))->toBeFalse();
});

it('can adopt existing tables again without deleting users or changing their role ids', function () {
    $user = User::factory()->auditor()->create();

    foreach (glob(database_path('migrations/*.php')) as $file) {
        (require $file)->up();
    }

    $this->assertDatabaseHas('users', [
        'user_id' => $user->user_id,
        'role_id' => $user->role_id,
        'password_hash' => $user->password_hash,
    ]);
    expect(Role::where('name', 'auditor')->count())->toBe(1)
        ->and(User::findOrFail($user->user_id)->role->name)->toBe('auditor');
});

it('enforces case insensitive email uniqueness at the database boundary', function () {
    User::factory()->create(['email' => 'existing@example.com']);

    expect(fn () => DB::transaction(fn () => User::factory()->create([
        'email' => 'EXISTING@example.com',
    ])))->toThrow(UniqueConstraintViolationException::class);

    $this->assertDatabaseCount('users', 1);
});

it('stops the email index migration without changing conflicting legacy accounts', function () {
    $migration = require database_path('migrations/2026_11_02_003104_add_case_insensitive_unique_index_to_users_email.php');
    $migration->down();
    $first = User::factory()->create(['email' => 'legacy@example.com']);
    $second = User::factory()->create(['email' => 'LEGACY@example.com']);

    expect(fn () => $migration->up())->toThrow(RuntimeException::class, 'Ada email pengguna yang duplikat');

    foreach ([$first, $second] as $user) {
        $this->assertDatabaseHas('users', [
            'user_id' => $user->user_id,
            'email' => $user->email,
            'password_hash' => $user->password_hash,
        ]);
    }
    $this->assertDatabaseCount('users', 2);
});
