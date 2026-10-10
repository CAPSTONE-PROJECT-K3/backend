<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\JobType;
use Illuminate\Http\Request;

class JobTypeController extends Controller
{
    public function index()
    {
        $jobTypes = JobType::orderBy('job_type_id')
            ->paginate(10);

        return response()->json($jobTypes);
    }

    public function store(Request $request)
    {
        $data = $request->validate([
            'name' => 'required|string|max:255',
            'description' => 'nullable|string',
            'is_active' => 'sometimes|boolean',
        ]);

        $jobType = JobType::create($data);

        return response()->json([
            'message' => 'Job type created successfully',
            'data' => $jobType,
        ], 201);
    }

    public function show(JobType $jobType)
    {
        return response()->json([
            'data' => $jobType,
        ]);
    }

    public function update(Request $request, JobType $jobType)
    {
        $data = $request->validate([
            'name' => 'sometimes|required|string|max:255',
            'description' => 'sometimes|nullable|string',
            'is_active' => 'sometimes|boolean',
        ]);

        $jobType->update($data);

        return response()->json([
            'message' => 'Job type updated successfully',
            'data' => $jobType,
        ]);
    }
}