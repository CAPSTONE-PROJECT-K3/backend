<?php

namespace App\Http\Controllers\Api;

use App\Models\Contractor;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class ContractorController extends ApiController
{
    public function categories(Request $request): JsonResponse
    {
        if ($error = $this->authorizeAdmin($request)) {
            return $error;
        }

        return $this->success(DB::table('contractor_categories')
            ->orderBy('name')
            ->get(['category_id', 'name']));
    }

    public function index(Request $request): JsonResponse
    {
        if ($error = $this->authorizeAdmin($request)) {
            return $error;
        }

        $filters = $request->validate([
            'search' => 'sometimes|nullable|string|max:255',
            'category_id' => 'sometimes|integer|exists:contractor_categories,category_id',
            'page' => 'sometimes|integer|min:1',
            'limit' => 'sometimes|integer|min:1|max:50',
        ]);

        $query = Contractor::query();

        if (isset($filters['search']) && $filters['search'] !== '') {
            $search = $filters['search'];
            $query->where(function ($query) use ($search) {
                $query->where('company_name', 'like', "%{$search}%")
                    ->orWhere('npwp', 'like', "%{$search}%")
                    ->orWhere('pic_name', 'like', "%{$search}%");
            });
        }

        if (isset($filters['category_id'])) {
            $query->where('category_id', $filters['category_id']);
        }

        $paginator = $query->orderBy('contractor_id')->paginate(
            $filters['limit'] ?? 10,
            ['*'],
            'page',
            $filters['page'] ?? 1
        );

        return $this->success($paginator->getCollection(), meta: $this->paginationMeta($paginator));
    }

    public function store(Request $request): JsonResponse
    {
        if ($error = $this->authorizeAdmin($request)) {
            return $error;
        }

        $data = $request->validate($this->rules());
        $contractor = Contractor::create($data);

        return $this->success($contractor, 'Kontraktor berhasil ditambahkan', 201);
    }

    public function show(Request $request, int $id): JsonResponse
    {
        if ($error = $this->authorizeAdmin($request)) {
            return $error;
        }

        $contractor = Contractor::find($id);

        if ($contractor === null) {
            return $this->error('Kontraktor tidak ditemukan.', [], 404);
        }

        return $this->success($contractor);
    }

    public function update(Request $request, int $id): JsonResponse
    {
        if ($error = $this->authorizeAdmin($request)) {
            return $error;
        }

        $contractor = Contractor::find($id);

        if ($contractor === null) {
            return $this->error('Kontraktor tidak ditemukan.', [], 404);
        }

        $data = $request->validate($this->rules($contractor));
        $contractor->update($data);

        return $this->success($contractor->fresh(), 'Data kontraktor berhasil diperbarui');
    }

    public function destroy(Request $request, int $id): JsonResponse
    {
        if ($error = $this->authorizeAdmin($request)) {
            return $error;
        }

        $contractor = Contractor::find($id);

        if ($contractor === null) {
            return $this->error('Kontraktor tidak ditemukan.', [], 404);
        }

        if (User::where('contractor_id', $id)->exists()
            || DB::table('submissions')->where('contractor_id', $id)->exists()) {
            return $this->error('Kontraktor masih digunakan oleh data lain.', [], 409);
        }

        try {
            $contractor->delete();
        } catch (QueryException $exception) {
            // Relasi lain atau data yang ditambahkan bersamaan tetap dilindungi foreign key.
            if (! in_array($exception->getCode(), ['23000', '23503'], true)) {
                throw $exception;
            }

            return $this->error('Kontraktor masih digunakan oleh data lain.', [], 409);
        }

        return $this->success(null, 'Kontraktor berhasil dihapus');
    }

    private function authorizeAdmin(Request $request): ?JsonResponse
    {
        if ($request->user() === null) {
            return $this->error('Autentikasi diperlukan', [], 401);
        }

        if ($request->user()->role?->name !== 'admin') {
            return $this->error('Akses ditolak', [], 403);
        }

        return null;
    }

    private function rules(?Contractor $contractor = null): array
    {
        $uniqueNpwp = Rule::unique('contractors', 'npwp');

        if ($contractor !== null) {
            $uniqueNpwp->ignore($contractor);
        }

        return [
            'company_name' => $contractor === null
                ? 'required|string|max:255'
                : 'sometimes|required|string|max:255',
            'category_id' => 'sometimes|nullable|integer|exists:contractor_categories,category_id',
            'npwp' => ['sometimes', 'nullable', 'string', 'max:255', $uniqueNpwp],
            'pic_name' => 'sometimes|nullable|string|max:255',
            'email' => 'sometimes|nullable|email|max:255',
            'phone' => 'sometimes|nullable|string|max:255',
            'address' => 'sometimes|nullable|string',
            'region' => 'sometimes|nullable|string|max:255',
        ];
    }
}
