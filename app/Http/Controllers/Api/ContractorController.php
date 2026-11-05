<?php

namespace App\Http\Controllers\Api;

use App\Models\Contractor;
use App\Models\User;
use App\Rules\BcryptPassword;
use Carbon\Carbon;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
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

        return $this->success($this->withContractorDetails($paginator->getCollection()), meta: $this->paginationMeta($paginator));
    }

    public function store(Request $request): JsonResponse
    {
        if ($error = $this->authorizeAdmin($request)) {
            return $error;
        }

        $data = $request->validate([
            ...$this->rules(),
            'password' => ['sometimes', 'required', 'string', 'min:6', 'max:72', new BcryptPassword],
        ]);
        if (isset($data['password'])) {
            $request->validate(['email' => ['required', 'email', Rule::unique('users', 'email')]]);
        }
        $contractor = DB::transaction(function () use ($data): Contractor {
            $password = $data['password'] ?? null;
            unset($data['password']);
            $contractor = Contractor::create($data);
            if ($password !== null) {
                User::create([
                    'name' => $data['pic_name'], 'email' => $data['email'], 'phone' => $data['phone'] ?? null,
                    'password_hash' => $password, 'contractor_id' => $contractor->contractor_id,
                    'role_id' => DB::table('roles')->where('name', 'contractor')->soleValue('id_role'), 'is_active' => true,
                ]);
            }

            return $contractor;
        });

        return $this->success($this->withContractorDetails(collect([$contractor->fresh()]))->first(), 'Kontraktor berhasil ditambahkan', 201);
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

        return $this->success($this->withContractorDetails(collect([$contractor]))->first());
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

        return $this->success($this->withContractorDetails(collect([$contractor->fresh()]))->first(), 'Data kontraktor berhasil diperbarui');
    }

    public function status(Request $request, int $id): JsonResponse
    {
        if ($error = $this->authorizeAdmin($request)) {
            return $error;
        }

        $contractor = Contractor::find($id);

        if ($contractor === null) {
            return $this->error('Kontraktor tidak ditemukan.', [], 404);
        }

        $contractor->update($request->validate(['is_active' => 'required|boolean']));

        return $this->success($this->withContractorDetails(collect([$contractor->fresh()]))->first(), 'Status kontraktor berhasil diperbarui');
    }

    private function withContractorDetails(Collection $contractors): Collection
    {
        if ($contractors->isEmpty()) {
            return $contractors;
        }

        $categories = DB::table('contractor_categories')
            ->whereIn('category_id', $contractors->pluck('category_id'))
            ->pluck('name', 'category_id');

        $qualifications = DB::table('decisions as d')
            ->join('submissions as s', 's.submission_id', '=', 'd.submission_id')
            ->leftJoin('contractor_qualifications as q', 'q.decision_id', '=', 'd.decision_id')
            ->whereIn('s.contractor_id', $contractors->pluck('contractor_id'))
            ->select('q.*', 's.contractor_id', 'd.decision')
            ->orderByDesc('d.decided_at')->orderByDesc('d.decision_id')
            ->get()->unique('contractor_id')->keyBy('contractor_id');

        $now = now();

        return $contractors->map(function (Contractor $contractor) use ($categories, $qualifications, $now): array {
            $qualification = $qualifications->get($contractor->contractor_id);
            $current = $qualification !== null && $qualification->qualification_id !== null
                && in_array($qualification->decision, ['QUALIFIED', 'CONDITIONAL'], true)
                && ($qualification->valid_from === null || Carbon::parse($qualification->valid_from)->lte($now))
                && ($qualification->valid_until === null || Carbon::parse($qualification->valid_until)->gte($now));

            $details = $current ? (array) $qualification : null;
            if ($details !== null) {
                unset($details['contractor_id'], $details['decision']);
            }

            return [...$contractor->toArray(),
                'category_name' => $categories->get($contractor->category_id),
                'current_qualification' => $details,
            ];
        });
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
            'category_id' => $contractor === null
                ? 'required|integer|exists:contractor_categories,category_id'
                : 'sometimes|required|integer|exists:contractor_categories,category_id',
            'npwp' => $contractor === null
                ? ['required', 'string', 'max:255', $uniqueNpwp]
                : ['sometimes', 'required', 'string', 'max:255', $uniqueNpwp, Rule::in([$contractor->npwp])],
            'pic_name' => $contractor === null
                ? 'required|string|max:255'
                : 'sometimes|required|string|max:255',
            'email' => $contractor === null
                ? 'required|email|max:255'
                : 'sometimes|required|email|max:255',
            'phone' => $contractor === null
                ? 'required|string|max:255'
                : 'sometimes|required|string|max:255',
            'address' => 'sometimes|nullable|string',
            'region' => 'sometimes|nullable|string|max:255',
        ];
    }
}
