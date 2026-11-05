<?php

use App\Models\Role;
use App\Models\User;
use App\Services\JwtTokenService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

uses(RefreshDatabase::class);

beforeEach(function () {
    config(['jwt.secret' => str_repeat('test-secret-', 4)]);
});

function jwtBearer(string $token): void
{
    // HTTP tests share the application; real HTTP requests get a fresh guard.
    app('auth')->forgetGuards();
    test()->withToken($token);
}

it('logs in with the frontend contract and returns a signed JWT', function (string $role, string $frontendRole) {
    $user = User::factory()->create([
        'role_id' => Role::where('name', $role)->value('id_role'),
    ]);

    $response = $this->postJson('/api/login', ['email' => strtoupper($user->email), 'password' => 'password'])
        ->assertOk()->assertJsonPath('success', true)
        ->assertJsonPath('data.user.id', $user->user_id)
        ->assertJsonPath('data.user.role', $frontendRole)
        ->assertJsonPath('data.token_type', 'Bearer')
        ->assertJsonPath('data.expires_in', 3600)
        ->assertJsonMissingPath('data.user.password_hash')
        ->assertJsonMissingPath('data.user.remember_token');

    $token = $response->json('data.token');
    [$header, $payload, $signature] = explode('.', $token);
    expect(json_decode(base64_decode(strtr($header, '-_', '+/')), true))
        ->toBe(['typ' => 'JWT', 'alg' => 'HS256']);
    $claims = json_decode(base64_decode(strtr($payload, '-_', '+/')), true);
    expect($claims['sub'])->toBe((string) $user->user_id)
        ->and($claims['exp'] - $claims['iat'])->toBe(3600)
        ->and($claims['iss'])->toBe(config('app.url'));
    $key = hash_hmac('sha256', 'csms-jwt-signing', config('jwt.secret'), true);
    expect($signature)->toBe(rtrim(strtr(base64_encode(hash_hmac('sha256', "$header.$payload", $key, true)), '+/', '-_'), '='));
    $this->assertDatabaseHas('api_tokens', ['token_hash' => hash('sha256', $token), 'user_id' => $user->user_id]);

    jwtBearer($token);
    $this->getJson('/api/user')->assertOk()->assertJsonPath('data.role', $frontendRole);
})->with([
    ['admin', 'admin'], ['auditor', 'hse'], ['contractor', 'kontraktor'],
]);

it('rejects invalid credentials and inactive accounts without issuing tokens', function (string $case) {
    $user = User::factory()->create(['is_active' => $case !== 'inactive']);
    $this->postJson('/api/login', [
        'email' => $case === 'unknown' ? 'unknown@example.com' : $user->email,
        'password' => $case === 'wrong-password' ? 'wrong' : 'password',
    ])->assertUnauthorized()->assertJsonPath('success', false);
    $this->assertDatabaseCount('api_tokens', 0);
})->with(['unknown', 'wrong-password', 'inactive']);

it('rejects an unsupported database role at login', function () {
    $role = Role::create(['name' => 'unsupported']);
    $user = User::factory()->create(['role_id' => $role->id_role]);
    $this->postJson('/api/login', ['email' => $user->email, 'password' => 'password'])->assertForbidden();
    $this->assertDatabaseCount('api_tokens', 0);
});

it('validates login fields', function () {
    $this->postJson('/api/login', ['email' => 'invalid'])
        ->assertUnprocessable()->assertJsonPath('success', false)
        ->assertJsonFragment(['field' => 'email'])->assertJsonFragment(['field' => 'password']);

    $this->postJson('/api/login', ['email' => ['invalid'], 'password' => ['invalid']])
        ->assertUnprocessable()->assertJsonFragment(['field' => 'email']);
});

it('throttles repeated login attempts', function () {
    for ($i = 0; $i < 5; $i++) {
        $this->postJson('/api/login', ['email' => 'unknown@example.com', 'password' => 'wrong'])->assertUnauthorized();
    }
    $this->postJson('/api/login', ['email' => 'unknown@example.com', 'password' => 'wrong'])->assertStatus(429);
});

it('protects every API route except login and throttled password recovery', function () {
    foreach (app('router')->getRoutes() as $route) {
        if (str_starts_with($route->uri(), 'api/') && ! in_array($route->uri(), ['api/login', 'api/forgot-password', 'api/reset-password'], true)) {
            expect($route->gatherMiddleware())->toContain('auth:api');
        }
    }
});

it('allows frontend credentialed CORS preflight requests', function () {
    $origin = config('cors.allowed_origins')[0];
    $this->withHeaders([
        'Origin' => $origin,
        'Access-Control-Request-Method' => 'PUT',
        'Access-Control-Request-Headers' => 'authorization,content-type',
    ])->options('/api/user/password')->assertNoContent()
        ->assertHeader('Access-Control-Allow-Origin', $origin)
        ->assertHeader('Access-Control-Allow-Credentials', 'true');
});

it('does not allow an unconfigured frontend origin', function () {
    $this->withHeaders([
        'Origin' => 'https://untrusted.example',
        'Access-Control-Request-Method' => 'POST',
    ])->options('/api/login')->assertHeader('Access-Control-Allow-Origin', config('cors.allowed_origins')[0]);
});

it('requires a bearer token', function (string $method, string $uri) {
    $this->json($method, $uri)->assertUnauthorized()->assertJsonPath('success', false);
})->with([
    ['GET', '/api/user'], ['POST', '/api/logout'], ['PUT', '/api/user/password'],
    ['GET', '/api/contractors'], ['GET', '/api/assignments/me'],
]);

it('rejects malformed tampered expired or unregistered tokens', function (string $case) {
    $user = User::factory()->admin()->create();
    $token = app(JwtTokenService::class)->issue($user)['token'];
    [$header, $payload, $signature] = explode('.', $token);
    $token = match ($case) {
        'malformed' => 'dummy_token_admin',
        'algorithm' => rtrim(strtr(base64_encode('{"typ":"JWT","alg":"none"}'), '+/', '-_'), '=').".$payload.",
        'payload' => "$header.".rtrim(strtr(base64_encode('{"sub":"999"}'), '+/', '-_'), '=').".$signature",
        'signature' => "$header.$payload.".str_repeat('x', 43),
        default => $token,
    };
    if ($case === 'expired') {
        $this->travel(61)->minutes();
    }
    if ($case === 'unregistered') {
        DB::table('api_tokens')->delete();
    }
    if ($case === 'rotated-secret') {
        config(['jwt.secret' => str_repeat('different-secret-', 4)]);
    }

    jwtBearer($token);
    $this->getJson('/api/user')->assertUnauthorized();
})->with(['malformed', 'algorithm', 'payload', 'signature', 'expired', 'unregistered', 'rotated-secret']);

it('rejects existing tokens after account deactivation or deletion', function (bool $delete) {
    $user = User::factory()->create();
    $token = app(JwtTokenService::class)->issue($user)['token'];
    if ($delete) {
        $user->delete();
    } else {
        $user->update(['is_active' => false]);
    }
    jwtBearer($token);
    $this->getJson('/api/user')->assertUnauthorized();
})->with([true, false]);

it('enforces existing API role permissions using JWT authentication', function (string $role, int $adminStatus, int $auditorStatus) {
    $user = User::factory()->create(['role_id' => Role::where('name', $role)->value('id_role')]);
    $token = app(JwtTokenService::class)->issue($user)['token'];
    jwtBearer($token);
    $this->getJson('/api/contractors')->assertStatus($adminStatus);
    jwtBearer($token);
    $this->getJson('/api/assignments/me')->assertStatus($auditorStatus);
    jwtBearer($token);
    $this->getJson('/api/document-types')->assertOk();
})->with([
    ['admin', 200, 403], ['auditor', 403, 200], ['contractor', 403, 403],
]);

it('uses the current database role instead of stale token permissions', function () {
    $user = User::factory()->admin()->create();
    $token = app(JwtTokenService::class)->issue($user)['token'];
    $user->update(['role_id' => Role::where('name', 'contractor')->value('id_role')]);
    jwtBearer($token);
    $this->getJson('/api/contractors')->assertForbidden();
});

it('revokes only the current token on logout', function () {
    $user = User::factory()->create();
    $tokens = app(JwtTokenService::class);
    $first = $tokens->issue($user)['token'];
    $second = $tokens->issue($user)['token'];
    expect($first)->not->toBe($second);

    jwtBearer($first);
    $this->postJson('/api/logout')->assertOk();
    jwtBearer($first);
    $this->getJson('/api/user')->assertUnauthorized();
    jwtBearer($second);
    $this->getJson('/api/user')->assertOk();
});

it('changes the password and revokes all tokens then accepts only the new password', function () {
    $user = User::factory()->create();
    $tokens = app(JwtTokenService::class);
    $first = $tokens->issue($user)['token'];
    $second = $tokens->issue($user)['token'];
    jwtBearer($first);
    $this->putJson('/api/user/password', [
        'current_password' => 'password', 'password' => 'new123', 'password_confirmation' => 'new123',
    ])->assertOk()->assertJsonPath('success', true);
    expect(Hash::check('new123', $user->fresh()->password_hash))->toBeTrue();
    $this->assertDatabaseCount('api_tokens', 0);
    foreach ([$first, $second] as $token) {
        jwtBearer($token);
        $this->getJson('/api/user')->assertUnauthorized();
    }
    $this->postJson('/api/login', ['email' => $user->email, 'password' => 'password'])->assertUnauthorized();
    $this->postJson('/api/login', ['email' => $user->email, 'password' => 'new123'])->assertOk();
});

it('preserves the password and tokens on invalid password input', function (array $overrides, string $field) {
    $user = User::factory()->create();
    $token = app(JwtTokenService::class)->issue($user)['token'];
    jwtBearer($token);
    $this->putJson('/api/user/password', array_replace([
        'current_password' => 'password', 'password' => 'new123', 'password_confirmation' => 'new123',
    ], $overrides))->assertUnprocessable()->assertJsonFragment(['field' => $field]);
    expect(Hash::check('password', $user->fresh()->password_hash))->toBeTrue();
    $this->assertDatabaseCount('api_tokens', 1);
})->with([
    [['current_password' => 'wrong'], 'current_password'],
    [['password' => 'short', 'password_confirmation' => 'short'], 'password'],
    [['password_confirmation' => 'different'], 'password'],
    [['password_confirmation' => null], 'password_confirmation'],
    [['current_password' => null], 'current_password'],
    [['password' => 'password', 'password_confirmation' => 'password'], 'password'],
    [['password' => str_repeat('a', 73), 'password_confirmation' => str_repeat('a', 73)], 'password'],
    [['password' => str_repeat('é', 37), 'password_confirmation' => str_repeat('é', 37)], 'password'],
    [['password' => "new\0password", 'password_confirmation' => "new\0password"], 'password'],
    [['password' => ['invalid'], 'password_confirmation' => ['invalid']], 'password'],
]);

it('rejects long password suffixes rather than accepting a truncated bcrypt match', function () {
    $user = User::factory()->create(['password_hash' => str_repeat('a', 72)]);
    $this->postJson('/api/login', ['email' => $user->email, 'password' => str_repeat('a', 73)])
        ->assertUnauthorized();
});

it('rejects a token signed correctly but never issued by this backend', function () {
    $user = User::factory()->admin()->create();
    $token = app(JwtTokenService::class)->issue($user)['token'];
    [$header, $payload] = explode('.', $token);
    $payload = rtrim(strtr(base64_encode('{"sub":"999","exp":9999999999}'), '+/', '-_'), '=');
    $key = hash_hmac('sha256', 'csms-jwt-signing', config('jwt.secret'), true);
    $signature = rtrim(strtr(base64_encode(hash_hmac('sha256', "$header.$payload", $key, true)), '+/', '-_'), '=');
    jwtBearer("$header.$payload.$signature");
    $this->getJson('/api/user')->assertUnauthorized();
});
