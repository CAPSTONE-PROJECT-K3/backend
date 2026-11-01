<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use LogicException;

class JwtTokenService
{
    public function issue(User $user): array
    {
        $issuedAt = now();
        $expiresAt = $issuedAt->copy()->addMinutes(max(1, config('jwt.ttl')));
        $header = $this->encode(json_encode(['typ' => 'JWT', 'alg' => 'HS256'], JSON_THROW_ON_ERROR));
        $payload = $this->encode(json_encode([
            'iss' => config('app.url'),
            'sub' => (string) $user->getKey(),
            'iat' => $issuedAt->timestamp,
            'exp' => $expiresAt->timestamp,
            'jti' => bin2hex(random_bytes(32)),
        ], JSON_THROW_ON_ERROR));
        $signature = $this->encode(hash_hmac('sha256', "$header.$payload", $this->key(), true));
        $token = "$header.$payload.$signature";

        // shortcut: expired rows persist; add scheduled pruning when token volume grows.
        DB::table('api_tokens')->insert([
            'token_hash' => hash('sha256', $token),
            'user_id' => $user->getKey(),
            'expires_at' => $expiresAt,
        ]);

        return [
            'token' => $token,
            'token_type' => 'Bearer',
            'expires_in' => $expiresAt->timestamp - $issuedAt->timestamp,
        ];
    }

    public function user(?string $token): ?User
    {
        if ($token === null || strlen($token) > 4096) {
            return null;
        }

        $parts = explode('.', $token);
        $header = $this->encode(json_encode(['typ' => 'JWT', 'alg' => 'HS256'], JSON_THROW_ON_ERROR));

        if (count($parts) !== 3 || $parts[0] !== $header) {
            return null;
        }

        $signature = $this->encode(hash_hmac('sha256', "$parts[0].$parts[1]", $this->key(), true));

        if (! hash_equals($signature, $parts[2])) {
            return null;
        }

        // Exact issued-token hashes bind identity and expiry without trusting client claims.
        $userId = DB::table('api_tokens')
            ->where('token_hash', hash('sha256', $token))
            ->where('expires_at', '>', now())
            ->value('user_id');

        return $userId === null ? null : User::with('role')
            ->where('is_active', true)->find($userId);
    }

    private function key(): string
    {
        $secret = config('jwt.secret');

        if (! is_string($secret) || strlen($secret) < 32) {
            throw new LogicException('JWT_SECRET atau APP_KEY harus berisi minimal 32 karakter.');
        }

        return hash_hmac('sha256', 'csms-jwt-signing', $secret, true);
    }

    private function encode(string $value): string
    {
        return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    }
}
