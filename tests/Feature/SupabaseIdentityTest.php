<?php

use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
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
