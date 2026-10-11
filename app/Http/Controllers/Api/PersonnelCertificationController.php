<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\SafetyPersonnel;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class PersonnelCertificationController extends Controller
{
    public function index(
        Request $request,
        SafetyPersonnel $safetyPersonnel
    ) {
        $filters = $request->validate([
            'search' => 'sometimes|nullable|string|max:150',
            'status' => 'sometimes|in:ACTIVE,EXPIRING_SOON,EXPIRED',
            'per_page' => 'sometimes|integer|min:1|max:50',
        ]);

        $query = $safetyPersonnel->certifications();

        if (!empty($filters['search'])) {
            $search = $filters['search'];

            $query->where(function ($q) use ($search) {
                $q->where('certificate_name', 'like', "%{$search}%")
                  ->orWhere('certificate_number', 'like', "%{$search}%");
            });
        }

        if (isset($filters['status'])) {
            $today = today()->toDateString();
            $warningDate = today()->addDays(30)->toDateString();

            switch ($filters['status']) {
                case 'ACTIVE':
                    $query->whereDate('expires_at', '>', $warningDate);
                    break;

                case 'EXPIRING_SOON':
                    $query->whereDate('expires_at', '>=', $today)
                          ->whereDate('expires_at', '<=', $warningDate);
                    break;

                case 'EXPIRED':
                    $query->whereDate('expires_at', '<', $today);
                    break;
            }
        }

        return response()->json(
            $query->orderBy('certification_id')
                ->paginate($filters['per_page'] ?? 10)
                ->withQueryString()
        );
    }

    public function store(
        Request $request,
        SafetyPersonnel $safetyPersonnel
    ) {
        $data = $request->validate([
            'certificate_name' => 'required|string|max:150',
            'certificate_number' => 'required|string|max:100',
            'issued_at' => 'nullable|date_format:Y-m-d',
            'expires_at' => 'required|date_format:Y-m-d',
        ]);

        if (
            !empty($data['issued_at']) &&
            $data['expires_at'] < $data['issued_at']
        ) {
            throw ValidationException::withMessages([
                'expires_at' => 'Expiry date cannot precede issue date.',
            ]);
        }

        $certification = $safetyPersonnel
            ->certifications()
            ->create($data);

        return response()->json([
            'message' => 'Certification created successfully',
            'data' => $certification,
        ], 201);
    }

    public function show(
        SafetyPersonnel $safetyPersonnel,
        string $certification
    ) {
        $record = $safetyPersonnel
            ->certifications()
            ->findOrFail($certification);

        return response()->json([
            'data' => $record,
        ]);
    }

    public function update(
        Request $request,
        SafetyPersonnel $safetyPersonnel,
        string $certification
    ) {
        $record = $safetyPersonnel
            ->certifications()
            ->findOrFail($certification);

        $data = $request->validate([
            'certificate_name' => 'sometimes|required|string|max:150',
            'certificate_number' => 'sometimes|required|string|max:100',
            'issued_at' => 'sometimes|nullable|date_format:Y-m-d',
            'expires_at' => 'sometimes|required|date_format:Y-m-d',
        ]);

        $issuedAt = array_key_exists('issued_at', $data)
            ? $data['issued_at']
            : $record->issued_at?->toDateString();

        $expiresAt = $data['expires_at']
            ?? $record->expires_at->toDateString();

        if ($issuedAt !== null && $expiresAt < $issuedAt) {
            throw ValidationException::withMessages([
                'expires_at' => 'Expiry date cannot precede issue date.',
            ]);
        }

        $record->update($data);

        return response()->json([
            'message' => 'Certification updated successfully',
            'data' => $record->refresh(),
        ]);
    }
}