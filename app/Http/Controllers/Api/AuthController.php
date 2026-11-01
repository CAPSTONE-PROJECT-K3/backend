<?php

namespace App\Http\Controllers\Api;

use App\Models\Contractor;
use App\Models\User;
use App\Services\JwtTokenService;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

class AuthController extends ApiController
{
    public function login(Request $request, JwtTokenService $tokens): JsonResponse
    {
        $data = $request->validate([
            'email' => 'required|email|max:255',
            'password' => 'required|string|max:255',
        ]);

        return DB::transaction(function () use ($data, $tokens): JsonResponse {
            $user = User::with('role')->whereRaw('LOWER(email) = ?', [strtolower($data['email'])])
                ->lockForUpdate()->first();

            if ($user === null || strlen($data['password']) > 72 || ! Hash::check($data['password'], $user->password_hash)
                || ! $user->is_active) {
                return $this->error('Email atau password salah, atau akun tidak aktif.', [], 401);
            }

            if (! in_array($user->role?->name, ['admin', 'auditor', 'contractor'], true)) {
                return $this->error('Akses ditolak.', [], 403);
            }

            return $this->success([
                ...$tokens->issue($user),
                'user' => $this->userData($user),
            ], 'Login berhasil.')->header('Cache-Control', 'no-store');
        });
    }

    public function show(Request $request): JsonResponse
    {
        return $this->success($this->userData($request->user()))->header('Cache-Control', 'no-store');
    }

    public function logout(Request $request): JsonResponse
    {
        DB::table('api_tokens')->where('token_hash', hash('sha256', $request->bearerToken()))->delete();

        return $this->success(null, 'Logout berhasil.');
    }

    public function password(Request $request): JsonResponse
    {
        $data = $request->validate([
            'current_password' => 'required|string|max:255',
            'password' => [
                'bail', 'required', 'string', 'min:6', 'max:72', 'confirmed', 'different:current_password',
                function (string $attribute, string $value, Closure $fail): void {
                    // Bcrypt truncates after 72 bytes and rejects null bytes.
                    if (strlen($value) > 72 || str_contains($value, "\0")) {
                        $fail('Password maksimal 72 byte dan tidak boleh mengandung karakter null.');
                    }
                },
            ],
            'password_confirmation' => 'required|string|max:255',
        ]);

        DB::transaction(function () use ($request, $data): void {
            $user = User::whereKey($request->user()->getKey())->lockForUpdate()->firstOrFail();

            if (! Hash::check($data['current_password'], $user->password_hash)) {
                throw ValidationException::withMessages([
                    'current_password' => ['Password lama tidak sesuai.'],
                ]);
            }

            $user->update(['password_hash' => Hash::make($data['password'])]);
            DB::table('api_tokens')->where('user_id', $user->getKey())->delete();
        });

        return $this->success(null, 'Password berhasil diperbarui. Silakan login kembali.');
    }

    private function userData(User $user): array
    {
        return [
            'id' => $user->getKey(),
            'name' => $user->name,
            'email' => $user->email,
            'role' => match ($user->role?->name) {
                'auditor' => 'hse',
                'contractor' => 'kontraktor',
                default => $user->role?->name,
            },
            'phone' => $user->phone,
            'contractor_id' => $user->contractor_id,
            'company' => $user->contractor_id === null ? null : Contractor::find($user->contractor_id)?->company_name,
        ];
    }
}
