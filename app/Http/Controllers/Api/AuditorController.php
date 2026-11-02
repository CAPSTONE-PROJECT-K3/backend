<?php

namespace App\Http\Controllers\Api;

use App\Models\Role;
use App\Models\User;
use App\Rules\BcryptPassword;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rule;

class AuditorController extends ApiController
{
    public function index(Request $request)
    {
        $user = $request->user();

        if ($user === null) {
            return $this->error(
                'Autentikasi diperlukan',
                [],
                401
            );
        }

        if ($user->role?->name !== 'admin') {
            return $this->error(
                'Akses ditolak',
                [],
                403
            );
        }
        $filters = $request->validate([
            'search' => 'sometimes|nullable|string|max:150',
            'is_active' => [
                'sometimes',
                Rule::in(['true', 'false', '1', '0', true, false, 1, 0]),
            ],
            'page' => 'sometimes|integer|min:1',
            'limit' => 'sometimes|integer|min:1|max:50',
        ]);

        $query = User::query()
            ->whereHas('role', fn ($query) => $query->where('name', 'auditor'))
            ->with('role')
            ->withCount([
                'auditorAssignments as active_assignments' => fn ($query) => $query
                    ->whereIn('status', ['PENDING', 'IN_PROGRESS']),
            ]);

        if (! empty($filters['search'])) {
            $search = $filters['search'];

            $query->where(function ($builder) use ($search) {
                $builder->where('name', 'like', "%{$search}%")
                    ->orWhere('email', 'like', "%{$search}%");
            });
        }

        if (array_key_exists('is_active', $filters)) {
            $query->where('is_active', $request->boolean('is_active'));
        }

        $paginator = $query
            ->orderBy('user_id')
            ->paginate(
                $filters['limit'] ?? 10,
                ['*'],
                'page',
                $filters['page'] ?? 1
            );

        $data = $paginator->getCollection()
            ->map(fn (User $auditor) => $this->auditorListData($auditor))
            ->values();

        return $this->success(
            $data,
            meta: $this->paginationMeta($paginator)
        );
    }

    public function show(Request $request, int $id)
    {
        $user = $request->user();

        if ($user === null) {
            return $this->error(
                'Autentikasi diperlukan',
                [],
                401
            );
        }

        if ($user->role?->name !== 'admin') {
            return $this->error(
                'Akses ditolak',
                [],
                403
            );
        }

        $auditor = User::query()->find($id);

        if ($auditor === null || $auditor->role?->name !== 'auditor') {
            return $this->error('Ahli Lapangan tidak ditemukan.', [], 404);
        }

        $auditor->loadCount([
            'auditorAssignments as active_assignments' => fn ($query) => $query
                ->whereIn('status', ['PENDING', 'IN_PROGRESS']),
            'auditorAssignments as completed_assignments' => fn ($query) => $query
                ->where('status', 'COMPLETED'),
        ]);

        return $this->success($this->auditorDetailData($auditor));
    }

    public function store(Request $request)
    {
        $user = $request->user();

        if ($user === null) {
            return $this->error(
                'Autentikasi diperlukan',
                [],
                401
            );
        }

        if ($user->role?->name !== 'admin') {
            return $this->error(
                'Akses ditolak',
                [],
                403
            );
        }
        $data = $request->validate([
            'name' => 'required|string|max:255',
            'email' => 'required|email|max:255',
            'phone' => 'sometimes|nullable|string|max:20',
            'password' => ['bail', 'required', 'string', 'min:8', 'max:72', new BcryptPassword],
            'is_active' => 'prohibited',
        ]);

        $data['email'] = strtolower($data['email']);

        if (User::whereRaw('LOWER(email) = LOWER(?)', [$data['email']])->exists()) {
            return $this->error(
                'Email sudah terdaftar.',
                [['field' => 'email', 'message' => 'Email sudah terdaftar.']],
                409
            );
        }

        try {
            $auditor = DB::transaction(fn () => User::create([
                'name' => $data['name'],
                'email' => $data['email'],
                'phone' => $data['phone'] ?? null,
                'password_hash' => Hash::make($data['password']),
                'role_id' => Role::where('name', 'auditor')->firstOrFail()->id_role,
                'contractor_id' => null,
                'is_active' => true,
            ]));
        } catch (UniqueConstraintViolationException $exception) {
            return $this->error(
                'Email sudah terdaftar.',
                [['field' => 'email', 'message' => 'Email sudah terdaftar.']],
                409
            );
        }

        return $this->success(
            $this->auditorCreateData($auditor),
            'Ahli Lapangan berhasil ditambahkan',
            201
        );
    }

    public function update(Request $request, int $id)
    {
        $user = $request->user();

        if ($user === null) {
            return $this->error(
                'Autentikasi diperlukan',
                [],
                401
            );
        }

        if ($user->role?->name !== 'admin') {
            return $this->error(
                'Akses ditolak',
                [],
                403
            );
        }
        $auditor = User::query()->find($id);

        if ($auditor === null || $auditor->role?->name !== 'auditor') {
            return $this->error('Ahli Lapangan tidak ditemukan.', [], 404);
        }

        $data = $request->validate([
            'name' => 'required|string|max:255',
            'phone' => 'sometimes|nullable|string|max:20',
            'email' => 'prohibited',
            'is_active' => 'prohibited',
        ]);

        $auditor->update([
            'name' => $data['name'],
            'phone' => $data['phone'] ?? $auditor->phone,
        ]);

        return $this->success([
            'user_id' => $auditor->user_id,
            'name' => $auditor->name,
            'email' => $auditor->email,
            'phone' => $auditor->phone,
            'is_active' => (bool) $auditor->is_active,
            'updated_at' => $auditor->fresh()->updated_at?->utc()->toISOString(),
        ], 'Data Ahli Lapangan berhasil diperbarui');
    }

    private function auditorListData(User $auditor): array
    {
        return [
            'user_id' => $auditor->user_id,
            'name' => $auditor->name,
            'email' => $auditor->email,
            'phone' => $auditor->phone,
            'is_active' => (bool) $auditor->is_active,
            'active_assignments' => (int) $auditor->active_assignments,
        ];
    }

    private function auditorDetailData(User $auditor): array
    {
        return [
            ...$this->auditorListData($auditor),
            'created_at' => $auditor->created_at?->utc()->toISOString(),
            'completed_assignments' => (int) $auditor->completed_assignments,
        ];
    }

    private function auditorCreateData(User $auditor): array
    {
        return [
            'user_id' => $auditor->user_id,
            'name' => $auditor->name,
            'email' => $auditor->email,
            'phone' => $auditor->phone,
            'is_active' => (bool) $auditor->is_active,
            'role' => 'auditor',
            'created_at' => $auditor->created_at?->utc()->toISOString(),
        ];
    }
}
