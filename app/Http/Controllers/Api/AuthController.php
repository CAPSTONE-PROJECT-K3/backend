<?php

namespace App\Http\Controllers\Api;

use App\Models\Contractor;
use App\Models\User;
use App\Rules\BcryptPassword;
use App\Services\JwtTokenService;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use Illuminate\Validation\Rule;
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
            $user = User::with('role')->whereRaw('LOWER(email) = LOWER(?)', [$data['email']])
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
                new BcryptPassword,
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

    public function update(Request $request): JsonResponse
    {
        $user = $request->user();
        $data = $request->validate([
            'name' => 'required|string|max:255',
            'email' => ['required', 'email', 'max:255', Rule::unique('users', 'email')->ignore($user->getKey(), 'user_id')],
            'phone' => 'nullable|string|max:50',
            'company_name' => 'sometimes|required|string|max:255',
            'address' => 'sometimes|nullable|string',
        ]);
        DB::transaction(function () use ($user, $data): void {
            $user->update(collect($data)->only(['name', 'email', 'phone'])->all());
            if ($user->role?->name === 'contractor' && $user->contractor_id !== null) {
                $company = collect($data)->only(['company_name', 'address'])->all();
                if ($company !== []) {
                    Contractor::whereKey($user->contractor_id)->update($company);
                }
            }
        });

        return $this->success($this->userData($user->fresh()));
    }

    public function forgotPassword(Request $request): JsonResponse
    {
        $data = $request->validate(['email' => 'required|email']);
        ResetPassword::createUrlUsing(fn ($user, $token) => rtrim(config('app.frontend_url'), '/').'/reset-password?'.http_build_query(['token' => $token, 'email' => $user->email]));
        Password::sendResetLink($data);

        return $this->success(null, 'Jika email terdaftar, tautan reset telah dikirim.');
    }

    public function resetPassword(Request $request): JsonResponse
    {
        $data = $request->validate([
            'email' => 'required|email', 'token' => 'required|string',
            'password' => ['required', 'string', 'min:6', 'max:72', 'confirmed', new BcryptPassword],
        ]);
        $status = Password::reset($data, function (User $user, string $password): void {
            DB::transaction(function () use ($user, $password): void {
                $user = User::whereKey($user->getKey())->lockForUpdate()->firstOrFail();
                $user->update(['password_hash' => Hash::make($password)]);
                DB::table('api_tokens')->where('user_id', $user->getKey())->delete();
            });
        });
        if ($status !== Password::PASSWORD_RESET) {
            return $this->error('Tautan reset tidak valid atau sudah kedaluwarsa.', [], 422);
        }

        return $this->success(null, 'Password berhasil diperbarui.');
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
            'address' => $user->contractor_id === null ? null : Contractor::find($user->contractor_id)?->address,
            'company' => $user->contractor_id === null ? null : Contractor::find($user->contractor_id)?->company_name,
        ];
    }
}
