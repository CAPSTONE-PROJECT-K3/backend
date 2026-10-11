<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\SafetyPersonnel;
use Illuminate\Http\Request;

class SafetyPersonnelController extends Controller
{
    public function index(Request $request)
    {
        $filters = $request->validate([
            'search' => 'sometimes|nullable|string|max:150',
            'is_active' => 'sometimes|boolean',
            'certification' => 'sometimes|nullable|string|max:150',
            'certificate_status' => 'sometimes|in:ACTIVE,EXPIRING_SOON,EXPIRED',
            'per_page' => 'sometimes|integer|min:1|max:50',
        ]);

        $query = SafetyPersonnel::with('certifications');

        // Search by personnel name
        if (!empty($filters['search'])) {
            $query->where(
                'full_name',
                'like',
                '%' . $filters['search'] . '%'
            );
        }

        // Filter by personnel active status
        if (array_key_exists('is_active', $filters)) {
            $query->where(
                'is_active',
                $request->boolean('is_active')
            );
        }

        // Filter by certification name and/or expiry status
        if (
            !empty($filters['certification']) ||
            isset($filters['certificate_status'])
        ) {
            $today = today()->toDateString();
            $warningDate = today()->addDays(30)->toDateString();

            $query->whereHas(
                'certifications',
                function ($q) use ($filters, $today, $warningDate) {
                    if (!empty($filters['certification'])) {
                        $q->where(
                            'certificate_name',
                            'like',
                            '%' . $filters['certification'] . '%'
                        );
                    }

                    if (isset($filters['certificate_status'])) {
                        switch ($filters['certificate_status']) {
                            case 'ACTIVE':
                                $q->whereDate('expires_at', '>', $warningDate);
                                break;

                            case 'EXPIRING_SOON':
                                $q->whereDate('expires_at', '>=', $today)
                                ->whereDate('expires_at', '<=', $warningDate);
                                break;

                            case 'EXPIRED':
                                $q->whereDate('expires_at', '<', $today);
                                break;
                        }
                    }
                }
            );
        }

        $personnel = $query
            ->orderBy('personnel_id')
            ->paginate($filters['per_page'] ?? 10)
            ->withQueryString();

        return response()->json($personnel);
    }

    public function store(Request $request)
    {
        $data = $request->validate([
            'full_name' => 'required|string|max:150',
            'company_name' => 'nullable|string|max:150',
            'phone' => 'nullable|string|max:20',
            'is_active' => 'sometimes|boolean',
        ]);

        $personnel = SafetyPersonnel::create($data);

        return response()->json([
            'message' => 'Safety personnel created successfully',
            'data' => $personnel->load('certifications'),
        ], 201);
    }

    public function show(SafetyPersonnel $safetyPersonnel)
    {
        return response()->json([
            'data' => $safetyPersonnel->load('certifications'),
        ]);
    }

    public function update(
        Request $request,
        SafetyPersonnel $safetyPersonnel
    ) {
        $data = $request->validate([
            'full_name' => 'sometimes|required|string|max:150',
            'company_name' => 'sometimes|nullable|string|max:150',
            'phone' => 'sometimes|nullable|string|max:20',
        ]);

        $safetyPersonnel->update($data);

        return response()->json([
            'message' => 'Safety personnel updated successfully',
            'data' => $safetyPersonnel->refresh()
                ->load('certifications'),
        ]);
    }

    public function updateStatus(
        Request $request,
        SafetyPersonnel $safetyPersonnel
    ) {
        $data = $request->validate([
            'is_active' => 'required|boolean',
        ]);

        $safetyPersonnel->update($data);

        return response()->json([
            'message' => 'Safety personnel status updated successfully',
            'data' => $safetyPersonnel->refresh(),
        ]);
    }
}