<?php

use App\Models\Contractor;
use App\Models\User;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;

uses(RefreshDatabase::class);

it('updates only the authenticated profile without allowing privilege changes', function () {
    $user = User::factory()->create();
    $this->actingAs($user)->putJson('/api/user', [
        'name' => 'Nama Baru', 'email' => 'new@example.com', 'phone' => '08123', 'role_id' => 999, 'contractor_id' => 999,
    ])->assertOk()->assertJsonPath('data.name', 'Nama Baru');
    expect($user->fresh()->role_id)->toBe($user->role_id);
    expect($user->fresh()->contractor_id)->toBe($user->contractor_id);
    $other = User::factory()->create();
    $this->putJson('/api/user', ['name' => 'Nama', 'email' => $other->email])->assertUnprocessable();
});

it('sends a real reset notification and accepts a token only once', function () {
    Notification::fake();
    $user = User::factory()->create(['email' => 'reset@example.com']);
    $this->postJson('/api/forgot-password', ['email' => $user->email])->assertOk();
    $token = null;
    Notification::assertSentTo($user, ResetPassword::class, function ($notification) use (&$token) {
        $token = $notification->token;

        return true;
    });
    $payload = ['email' => $user->email, 'token' => $token, 'password' => 'new-password-123', 'password_confirmation' => 'new-password-123'];
    $this->postJson('/api/reset-password', [...$payload, 'token' => 'wrong'])->assertUnprocessable();
    $this->postJson('/api/reset-password', $payload)->assertOk();
    expect(Hash::check('new-password-123', $user->fresh()->password_hash))->toBeTrue();
    $this->postJson('/api/reset-password', $payload)->assertUnprocessable();
    $this->postJson('/api/forgot-password', ['email' => 'unknown@example.com'])->assertOk();
});

it('creates a contractor login account atomically through the admin form', function () {
    User::factory()->create(); // Ensure contractor role is present.
    $admin = User::factory()->admin()->create();
    $payload = ['company_name' => 'PT Login', 'npwp' => '123456789', 'pic_name' => 'PIC Login',
        'email' => 'pic@example.com', 'password' => 'secret-123', 'phone' => '08123456789',
        'category_id' => DB::table('contractor_categories')->insertGetId(['name' => 'Kategori'], 'category_id')];
    $id = $this->actingAs($admin)->postJson('/api/contractors', $payload)->assertCreated()->json('data.contractor_id');
    $account = User::where('email', 'pic@example.com')->firstOrFail();
    expect($account->contractor_id)->toBe($id)->and(Hash::check('secret-123', $account->password_hash))->toBeTrue();
    $this->postJson('/api/contractors', [...$payload, 'npwp' => '987654321'])->assertUnprocessable();
    expect(DB::table('contractors')->where('company_name', 'PT Login')->count())->toBe(1);
    $this->actingAs($account)->postJson('/api/contractors', $payload)->assertForbidden();
});

it('updates the contractor profile only for the linked company', function () {
    $company = Contractor::create(['company_name' => 'Before']);
    $other = Contractor::create(['company_name' => 'Other']);
    $user = User::factory()->create(['contractor_id' => $company->contractor_id]);
    $this->actingAs($user)->putJson('/api/user', [
        'name' => $user->name, 'email' => $user->email, 'company_name' => 'After',
        'address' => 'Alamat', 'contractor_id' => $other->contractor_id,
    ])->assertOk()->assertJsonPath('data.company', 'After')->assertJsonPath('data.address', 'Alamat');
    expect($other->fresh()->company_name)->toBe('Other');
});
